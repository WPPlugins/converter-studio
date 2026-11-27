import { claim, failJob, releaseJob, renewJob, serverWork } from './api.js';
import { BLOCKING_CODES, EngineError, ImagePool, capabilities } from './engine.js';
import { extraTasks } from './extensions.js';
import { TASKS, taskApi } from './tasks.js';

const MINUTE = 60 * 1000;

/** How long the page leaves the queue to the desktop app after "Do it with the desktop app". */
const DESKTOP_WAIT = 3 * MINUTE;

/** How long a task may take before the page gives up on it ('timeout'). */
function timeLimit(job) {
  const extra = extraTasks().get(job.task);
  if (extra && typeof extra.timeLimit === 'function') return extra.timeLimit(job);
  return job.task === 'modern' || job.task === 'compress' ? 10 * MINUTE : 5 * MINUTE;
}

/**
 * Works through the server's queue while the page is open, with the engine picked for the page:
 * - browser: takes one task this browser can do, runs it (renewing its lease meanwhile, within a time
 *   limit), reports the result or the failure, and asks again;
 * - server: asks the web server to work for a while (one request of about 20 seconds at a time), and
 *   again while it says there is more;
 * - auto: both at once, the server on what it can do and this browser on the rest;
 * - desktop: neither; the desktop app does the work while it runs.
 * While a desktop app is working through the queue (or was just asked to), the page takes nothing.
 * When the queue is empty it sleeps until the heartbeat (or an upload on this page) says there is new
 * work; without the heartbeat (some plugins turn it off) it looks once a minute.
 */
export class Runner {
  constructor(config, { onChange } = {}) {
    this.config = config;
    this.onChange = onChange || (() => {});
    this.state = 'starting'; // starting, running, idle, paused, blocked (this browser's state)
    this.engine = config.engine || 'auto';
    this.server = config.server || { tasks: [] };
    // Engines other plugins add: driven like the server.
    this.engines = config.engines || {};
    this.blockedCode = '';
    this.current = null; // { job, progress }
    this.serverBusy = false;
    this.desktopActive = false;
    this.desktopAsked = 0;
    this.done = 0;
    this.failed = 0;
    this.images = 0;
    this.queued = 0;
    this.lastError = null;
    this.caps = null;
    this.pool = null;
    this.poolReady = false;
    this.loop = null;
    this.serverLoop = null;
  }

  /**
   * Checks the browser, then starts working. The server works whatever this browser can do. No worker
   * starts until a task that needs one is taken: a page with nothing to convert loads none.
   */
  async start() {
    this.caps = await capabilities();
    if (!this.caps.offscreen || !this.caps.wasm || !this.caps.worker) {
      this.block('unsupported_browser');
      return;
    }
    if (this.caps.lowMemory) {
      this.block('low_memory');
      return;
    }
    const dist = this.config.dist;
    this.pool = new ImagePool(dist + 'image-worker.js', {
      avif: dist + 'avif_enc.wasm',
      webp: dist + 'webp_enc.wasm',
      jpeg: dist + 'mozjpeg_enc.wasm',
      oxipng: dist + 'squoosh_oxipng_bg.wasm',
    });
    this.setState('idle');
    // A page that closes in the middle of a task gives it back at once, so the next page (or engine)
    // does not wait for its lease to run out.
    window.addEventListener('pagehide', () => this.leave());
    this.kick();
  }

  /** Releases the task this page holds (the page is going away). */
  leave() {
    const job = this.current && this.current.job;
    const nonce = wp.apiFetch && wp.apiFetch.nonceMiddleware && wp.apiFetch.nonceMiddleware.nonce;
    if (!job || !job.claim || !nonce || !this.config.restRoot || !navigator.sendBeacon) return;
    const root = this.config.restRoot;
    const url = new URL(root.includes('rest_route=') ? root : `${root}/`, location.href);
    if (root.includes('rest_route=')) {
      url.searchParams.set(
        'rest_route',
        `${url.searchParams.get('rest_route')}/jobs/${job.id}/${job.task}/release`,
      );
    } else {
      url.pathname = `${url.pathname}jobs/${job.id}/${job.task}/release`;
    }
    url.searchParams.set('_wpnonce', nonce);
    const body = new FormData();
    body.append('claim', job.claim);
    navigator.sendBeacon(url.toString(), body);
  }

  /**
   * The first image task checks that a worker starts and answers (a CSP without worker-src for this site
   * fails here). When it does not, the task goes back to the queue and the page says why.
   */
  async ready(job) {
    if (this.poolReady || !['modern', 'resize', 'compress'].includes(job.task)) return true;
    try {
      await this.pool.ping();
      this.poolReady = true;
      return true;
    } catch (error) {
      await releaseJob(job).catch(() => {});
      this.block(error.code || 'worker_blocked');
      return false;
    }
  }

  /** Whether the desktop app has the queue now: it reported a running run, or was just asked to. */
  leftToDesktop() {
    return (
      this.engine === 'desktop' ||
      this.desktopActive ||
      Date.now() - this.desktopAsked < DESKTOP_WAIT
    );
  }

  /** The tasks the server takes on this page (or an engine another plugin added, through the server). */
  serverTasks() {
    if (this.leftToDesktop()) return [];
    if (this.engines[this.engine]) return this.engines[this.engine].tasks || [];
    if (!['auto', 'server'].includes(this.engine)) return [];
    return this.server.tasks || [];
  }

  /** What the page says while the server works: this server, or an added engine's own words. */
  serverWorking() {
    const extra = this.engines[this.engine];
    return extra && extra.working ? extra.working : '';
  }

  /**
   * The tasks this browser takes. HEIC and HEVC wait in the queue for a browser that can; Office
   * documents for the desktop app.
   */
  tasks() {
    if (!this.caps || !['auto', 'browser'].includes(this.engine) || this.leftToDesktop()) return [];
    const tasks = ['resize', 'modern', 'compress'];
    if (this.caps.heic) tasks.unshift('heic');
    if (this.caps.videoDecode) tasks.push('poster');
    // Task types another plugin added.
    for (const [name, handler] of extraTasks()) {
      if (typeof handler.available !== 'function' || handler.available(this.caps)) tasks.push(name);
    }
    return tasks;
  }

  /** With Automatic, what the server does is left to it, unless it gave up on a task (a long one). */
  leftover() {
    const server = this.engine === 'auto' ? this.server.tasks || [] : [];
    return this.tasks().filter((task) => server.includes(task));
  }

  /** The page's engine (its picker): auto, browser, server, desktop or one another plugin added. */
  setEngine(engine) {
    this.engine = engine;
    this.onChange(this);
    this.kick();
  }

  /** "Do it with the desktop app": the page leaves the queue alone for a while. */
  askDesktop() {
    this.desktopAsked = Date.now();
    this.onChange(this);
  }

  /** The page works again (the app did not open, or it finished). */
  cancelDesktop() {
    this.desktopAsked = 0;
    this.onChange(this);
    this.kick();
  }

  /** From the site: whether a desktop app is working through the queue now. */
  setDesktopActive(active) {
    if (active === this.desktopActive) return;
    this.desktopActive = active;
    // The app has the work now; once it is done, the page goes back to its own engine.
    if (!active) this.desktopAsked = 0;
    this.onChange(this);
    if (!active) this.kick();
  }

  block(code) {
    this.blockedCode = code;
    this.setState('blocked');
    // The server's engine does not depend on this browser.
    this.kick();
  }

  setState(state) {
    this.state = state;
    this.onChange(this);
  }

  pause() {
    if (this.state === 'blocked') return;
    this.setState('paused');
  }

  resume() {
    if (this.state !== 'paused') return;
    this.setState('idle');
    this.kick();
  }

  /** Looks for work now (after an upload, a "Convert" click, or a heartbeat). */
  kick() {
    if (this.state === 'paused' || this.state === 'starting') return;
    if (!this.serverLoop && this.serverTasks().length) {
      this.serverLoop = this.workOnServer().finally(() => {
        this.serverLoop = null;
      });
    }
    if (this.loop || !['idle', 'running'].includes(this.state) || !this.tasks().length) return;
    this.loop = this.work().finally(() => {
      this.loop = null;
    });
  }

  /** The web server works in steps of about 20 seconds, one task at a time, while the page is open. */
  async workOnServer() {
    this.serverBusy = true;
    this.onChange(this);
    let errors = 0;
    try {
      for (;;) {
        if (this.state === 'paused' || !this.serverTasks().length) return;
        let step;
        try {
          step = await serverWork(
            this.engines[this.engine] ? this.engine : this.engine === 'auto' ? 'auto' : 'server',
          );
          errors = 0;
        } catch (error) {
          // A request the host cut off (out of memory or time): the server records the task's failure
          // itself, and the next step goes on with the rest. Three in a row: wait for the next kick.
          this.lastError = { code: 'other', message: error && error.message };
          errors += 1;
          if (errors >= 3) return;
          await new Promise((resolve) => setTimeout(resolve, 3000));
          continue;
        }
        if (step.busy) {
          // Two server steps already run on this site (another page): ask again in a moment.
          await new Promise((resolve) => setTimeout(resolve, 5000));
          continue;
        }
        this.done += step.done;
        this.failed += step.failed;
        this.queued = step.left;
        for (const item of step.items || []) {
          if (!['done', 'partial', 'released'].includes(item.outcome)) {
            this.lastError = { job: item, code: item.outcome };
          }
        }
        this.onChange(this);
        if (!step.more) return;
      }
    } finally {
      this.serverBusy = false;
      this.onChange(this);
    }
  }

  async work() {
    this.setState('running');
    for (;;) {
      if (this.state !== 'running') return;
      const tasks = this.tasks();
      if (!tasks.length) break;
      let response;
      try {
        // One at a time: a task is taken only when the page is ready to start it.
        response = await claim(tasks, 1, this.caps.hevc, this.leftover());
      } catch (error) {
        this.lastError = error;
        break;
      }
      this.queued = sumQueue(response.queue);
      if (!response.jobs.length) break;
      for (const job of response.jobs) {
        if (!(await this.ready(job))) return;
        await this.run(job);
      }
    }
    if (this.state === 'running') this.setState('idle');
  }

  async run(job) {
    this.current = { job, progress: 0 };
    this.onChange(this);
    const abort = new AbortController();
    const renew = setInterval(() => {
      renewJob(job).catch(() => {});
    }, 2 * MINUTE);
    let timer = 0;
    const timeout = new Promise((_, reject) => {
      timer = setTimeout(() => {
        abort.abort();
        reject(new EngineError('timeout'));
      }, timeLimit(job));
    });
    try {
      await Promise.race([
        (TASKS[job.task] || extraTasks().get(job.task).run)(job, {
          api: taskApi,
          config: this.config,
          pool: this.pool,
          signal: abort.signal,
          onImage: () => {
            this.images += 1;
          },
          onProgress: (fraction) => {
            this.current.progress = fraction;
            this.onChange(this);
          },
        }),
        timeout,
      ]);
      this.done += 1;
    } catch (error) {
      const code = error instanceof EngineError ? error.code : 'other';
      if (code === 'timeout') {
        // A hung encoder may still hold a worker: start fresh ones.
        this.pool.terminate();
      }
      if (BLOCKING_CODES.includes(code)) {
        // Not this file's fault: the task goes back for another page or engine.
        await releaseJob(job).catch(() => {});
        this.block(code);
      } else {
        this.failed += 1;
        this.lastError = { job, code };
        try {
          await failJob(job, code);
        } catch {
          // The lease runs out and another page retries it (at most three times in all).
        }
      }
    } finally {
      clearInterval(renew);
      clearTimeout(timer);
      this.current = null;
      this.onChange(this);
    }
  }
}

export function sumQueue(queue) {
  if (!queue || !queue.queued) return 0;
  return Object.values(queue.queued).reduce((sum, n) => sum + n, 0);
}

/**
 * Wakes the runner when the heartbeat reports queued work, and tells it when a desktop app is working.
 * The heartbeat is optional: when a plugin has turned it off, the runner looks for work once a minute
 * instead.
 */
export function watchHeartbeat(runner) {
  if (window.jQuery) {
    const $ = window.jQuery;
    $(document).on('heartbeat-send', (_event, data) => {
      data.converter_studio_queue = 1;
    });
    $(document).on('heartbeat-tick', (_event, data) => {
      if (typeof data.converter_studio_desktop === 'boolean') {
        runner.setDesktopActive(data.converter_studio_desktop);
      }
      if (typeof data.converter_studio_queue === 'number') {
        runner.queued = data.converter_studio_queue;
        if (data.converter_studio_queue > 0) runner.kick();
        runner.onChange(runner);
      }
    });
  }
  // The heartbeat script may load after this one; whether it is there is known once the page has loaded.
  const fallback = () => {
    if (!(window.wp && window.wp.heartbeat)) setInterval(() => runner.kick(), MINUTE);
  };
  if (document.readyState === 'complete') fallback();
  else window.addEventListener('load', fallback, { once: true });
}
