/**
 * The browser engine on the page's side: a pool of at most two image workers (replaced after 50 images
 * each, as WordPress core does with its own media worker), the media engine loaded on demand, and what
 * this browser can do.
 */

/** Images converted at the same time. */
export const CONCURRENCY = 2;
/** A worker is replaced after this many images. */
export const RECYCLE_AFTER = 50;

/** An error carrying one of the queue's reason codes. */
export class EngineError extends Error {
  constructor(code, message) {
    super(message || code);
    this.code = code;
  }
}

/** Problems with the page or browser rather than one file: the run stops and the page says why. */
export const BLOCKING_CODES = ['worker_blocked', 'wasm_blocked', 'wasm_missing', 'low_memory'];

/**
 * Starts a worker from the plugin's own URL, or through a blob: URL when that is on another origin. The
 * blob: URL is returned too, to be revoked with the worker.
 */
function startWorker(url) {
  try {
    if (new URL(url, location.href).origin === location.origin) {
      return { worker: new Worker(url), blobUrl: '' };
    }
  } catch {
    // Fall back to the blob: wrapper below.
  }
  const wrapper = new Blob([`importScripts(${JSON.stringify(url)});`], {
    type: 'text/javascript',
  });
  const blobUrl = URL.createObjectURL(wrapper);
  try {
    return { worker: new Worker(blobUrl), blobUrl };
  } catch (error) {
    URL.revokeObjectURL(blobUrl);
    throw error;
  }
}

class PooledWorker {
  constructor(url) {
    this.url = url;
    this.worker = null;
    this.blobUrl = '';
    this.used = 0;
    this.busy = false;
    this.calls = new Map();
    this.next = 1;
  }

  ensure() {
    if (this.worker && this.used < RECYCLE_AFTER) return;
    this.terminate();
    let worker;
    try {
      ({ worker, blobUrl: this.blobUrl } = startWorker(this.url));
    } catch (error) {
      throw new EngineError('worker_blocked', String(error && error.message));
    }
    worker.onmessage = (event) => {
      const call = this.calls.get(event.data.id);
      if (!call) return;
      this.calls.delete(event.data.id);
      if (event.data.ok) call.resolve(event.data);
      else call.reject(new EngineError(event.data.code || 'encode', event.data.message));
    };
    worker.onerror = (event) => {
      event.preventDefault();
      const error = new EngineError('worker_blocked', event.message || 'worker error');
      for (const call of this.calls.values()) call.reject(error);
      this.calls.clear();
      this.terminate();
    };
    this.worker = worker;
    this.used = 0;
  }

  call(message, transfer = []) {
    this.ensure();
    const id = this.next++;
    this.used += message.op === 'convert' ? 1 : 0;
    return new Promise((resolve, reject) => {
      this.calls.set(id, { resolve, reject });
      this.worker.postMessage({ ...message, id }, transfer);
    });
  }

  terminate() {
    if (this.worker) this.worker.terminate();
    this.worker = null;
    if (this.blobUrl) URL.revokeObjectURL(this.blobUrl);
    this.blobUrl = '';
    // Calls the worker will never answer now.
    for (const call of this.calls.values()) call.reject(new EngineError('timeout'));
    this.calls.clear();
  }
}

/** At most CONCURRENCY workers; calls wait for a free one. */
export class ImagePool {
  constructor(url, wasm) {
    this.wasm = wasm;
    this.workers = Array.from({ length: CONCURRENCY }, () => new PooledWorker(url));
    this.waiting = [];
    this.idleTimer = 0;
  }

  async acquire() {
    clearTimeout(this.idleTimer);
    const free = this.workers.find((w) => !w.busy);
    if (free) {
      free.busy = true;
      return free;
    }
    return new Promise((resolve) => this.waiting.push(resolve));
  }

  release(worker) {
    const next = this.waiting.shift();
    if (next) {
      next(worker);
      return;
    }
    worker.busy = false;
    // Idle workers are let go after a while so a page left open holds no memory.
    clearTimeout(this.idleTimer);
    this.idleTimer = setTimeout(() => {
      for (const w of this.workers) if (!w.busy) w.terminate();
    }, 30000);
  }

  /** Checks that a worker starts and answers (a CSP without worker-src for this site fails here). */
  async ping() {
    const worker = await this.acquire();
    try {
      await Promise.race([
        worker.call({ op: 'ping' }),
        new Promise((_, reject) =>
          setTimeout(() => reject(new EngineError('worker_blocked', 'timeout')), 15000),
        ),
      ]);
    } finally {
      this.release(worker);
    }
  }

  /**
   * Decodes, scales and encodes one image in a worker.
   *
   * @param {ArrayBuffer} buffer Source bytes (transferred).
   * @param {{mime: string, to: string, quality: number, maxSide?: number}} options
   */
  async convert(buffer, options) {
    const worker = await this.acquire();
    try {
      return await worker.call({ op: 'convert', buffer, maxSide: 0, wasm: this.wasm, ...options }, [
        buffer,
      ]);
    } finally {
      this.release(worker);
    }
  }

  /**
   * Makes a JPEG or PNG smaller in its own format, in a worker.
   *
   * @param {ArrayBuffer} buffer Source bytes (transferred).
   * @param {{mime: string, quality: number, strip: boolean, profile: string, gray: boolean}} options
   */
  async compress(buffer, options) {
    const worker = await this.acquire();
    try {
      return await worker.call({ op: 'compress', buffer, wasm: this.wasm, ...options }, [buffer]);
    } finally {
      this.release(worker);
    }
  }

  terminate() {
    for (const w of this.workers) w.terminate();
  }
}

let mediaEngine = null;

/** Loads dist/media.js (Mediabunny and the HEIC decoder) the first time it is needed. */
export function loadMedia(url) {
  if (window.converterStudioMedia) return Promise.resolve(window.converterStudioMedia);
  if (!mediaEngine) {
    mediaEngine = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = url;
      script.async = true;
      script.onload = () =>
        window.converterStudioMedia
          ? resolve(window.converterStudioMedia)
          : reject(new EngineError('worker_blocked'));
      script.onerror = () => {
        mediaEngine = null;
        reject(new EngineError('worker_blocked', 'media.js did not load'));
      };
      document.head.appendChild(script);
    });
  }
  return mediaEngine;
}

/** Browser family and platform, for honest "use this browser instead" messages. */
export function browser() {
  const ua = navigator.userAgent || '';
  const brands = (navigator.userAgentData && navigator.userAgentData.brands) || [];
  const platform = (navigator.userAgentData && navigator.userAgentData.platform) || ua;
  let family = 'other';
  if (brands.some((b) => /Chromium/i.test(b.brand)) || /Chrome|Chromium|Edg|OPR/i.test(ua)) {
    family = 'chromium';
  } else if (/Firefox|FxiOS/i.test(ua)) {
    family = 'firefox';
  } else if (/Safari/i.test(ua)) {
    family = 'safari';
  }
  let os = 'other';
  if (/iPhone|iPad|iPod/i.test(platform)) os = 'ios';
  else if (/Mac/i.test(platform)) os = 'mac';
  else if (/Win/i.test(platform)) os = 'windows';
  else if (/Android|CrOS/i.test(platform)) os = 'other';
  else if (/Linux|X11/i.test(platform)) os = 'linux';
  return { family, os };
}

/** What this browser can do, checked once per page. */
export async function capabilities() {
  const caps = {
    lowMemory: typeof navigator.deviceMemory === 'number' && navigator.deviceMemory <= 2,
    offscreen: typeof OffscreenCanvas !== 'undefined' && typeof createImageBitmap === 'function',
    wasm: typeof WebAssembly === 'object',
    worker: typeof Worker === 'function',
    hevc: false,
    videoDecode: typeof VideoDecoder === 'function',
  };
  if (typeof VideoDecoder === 'function') {
    try {
      caps.hevc =
        (
          await VideoDecoder.isConfigSupported({
            codec: 'hvc1.1.6.L93.B0',
            codedWidth: 1280,
            codedHeight: 720,
          })
        ).supported === true;
    } catch {
      caps.hevc = false;
    }
  }
  const { family } = browser();
  // Safari decodes HEIC itself; Chromium does it through its HEVC decoder.
  caps.heic = family === 'safari' || caps.hevc;
  return caps;
}
