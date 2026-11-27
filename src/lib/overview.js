import { compressAll, enqueue, getStatus, restore, stopQueue } from './api.js';
import { h, notice, render } from './dom.js';
import { onExtension, taskLabel } from './extensions.js';
import { formatBytes, messageFor } from './messages.js';
import { sumQueue } from './runner.js';

const { __, _n, sprintf } = wp.i18n;

const TASK_LABELS = () => ({
  heic: __('HEIC photos to JPEG', 'converter-studio'),
  resize: __('Oversized originals to shrink', 'converter-studio'),
  modern: __('Images to get AVIF/WebP copies', 'converter-studio'),
  compress: __('Images to compress', 'converter-studio'),
  poster: __('Videos needing a poster image', 'converter-studio'),
  office: __('Office documents to PDF (desktop app)', 'converter-studio'),
});

/** The Overview tab: the queue and this page's runner, the savings, the whole-library buttons. */
export function overview(config, runner, desktop) {
  const queueBox = document.getElementById('cvs-queue');
  const savingsBox = document.getElementById('cvs-savings');
  const compressBox = document.getElementById('cvs-compress-totals');
  let status = null;
  let checkedSample = false;

  const refresh = async () => {
    try {
      status = await getStatus();
    } catch {
      return;
    }
    runner.queued = sumQueue(status.queue);
    if (desktop) desktop.update(status);
    draw();
    checkSample(status.sample);
  };

  const draw = () => {
    if (!status) return;
    drawQueue();
    drawSavings();
    drawCompress();
  };

  const drawCompress = () => {
    const t = status.compress;
    if (!compressBox || !t) return;
    if (!t.images) {
      render(compressBox, h('p', {}, __('No compressed versions yet.', 'converter-studio')));
      return;
    }
    const percent = t.before ? Math.round((t.saved / t.before) * 100) : 0;
    render(
      compressBox,
      h(
        'p',
        { class: 'cvs-big' },
        sprintf(
          /* translators: 1: bytes saved, 2: percent. */
          __('%1$s saved (%2$d%%)', 'converter-studio'),
          formatBytes(t.saved),
          percent,
        ),
      ),
      h(
        'p',
        {},
        sprintf(
          /* translators: 1: number of images, 2: size before, 3: size after. */
          _n(
            '%1$d image: %2$s before, %3$s now.',
            '%1$d images: %2$s before, %3$s now.',
            t.images,
            'converter-studio',
          ),
          t.images,
          formatBytes(t.before),
          formatBytes(t.after),
        ),
      ),
      h(
        'p',
        { class: 'cvs-muted' },
        __(
          'Visitors get the compressed versions; your original files are kept as they are.',
          'converter-studio',
        ),
      ),
    );
  };

  const drawQueue = () => {
    const labels = TASK_LABELS();
    const queued = status.queue.queued;
    const total = sumQueue(status.queue);
    // In the queue's order; an add-on's task types with the label it registered.
    const rows = Object.keys(queued)
      .filter((task) => queued[task] > 0)
      .map((task) => h('li', {}, `${labels[task] || taskLabel(task) || task}: ${queued[task]}`));
    let state;
    const engine = runner.leftToDesktop()
      ? 'desktop'
      : runner.serverBusy && !runner.current
        ? 'server'
        : '';
    switch (engine || runner.state) {
      case 'desktop':
        state = h(
          'p',
          {},
          __(
            'The desktop app does the work on this page: “Do it with the desktop app” starts it, and its progress shows below.',
            'converter-studio',
          ),
        );
        break;
      case 'server':
        state = h(
          'p',
          {},
          runner.serverWorking() || __('Converting on your server…', 'converter-studio'),
        );
        break;
      case 'blocked':
        state = h('p', { class: 'cvs-error' }, messageFor(runner.blockedCode));
        break;
      case 'paused':
        state = h('p', {}, __('Paused on this page.', 'converter-studio'));
        break;
      case 'running':
        state = runner.current
          ? h(
              'p',
              {},
              sprintf(
                /* translators: %s: file title. */
                __('Converting “%s”…', 'converter-studio'),
                runner.current.job.title,
              ),
              runner.current.progress ? ` ${Math.round(runner.current.progress * 100)}%` : '',
            )
          : h('p', {}, __('Looking for work…', 'converter-studio'));
        break;
      case 'starting':
        state = h('p', {}, __('Checking this browser…', 'converter-studio'));
        break;
      default:
        state = h(
          'p',
          {},
          total
            ? __(
                'Waiting. The queued files need a browser that can decode them, or another engine (see the health scan).',
                'converter-studio',
              )
            : __(
                'Nothing to convert. New uploads are picked up automatically.',
                'converter-studio',
              ),
        );
    }
    const session =
      runner.done || runner.failed
        ? h(
            'p',
            { class: 'cvs-muted' },
            sprintf(
              /* translators: 1: files converted, 2: files that failed. */
              __('On this page: %1$d done, %2$d failed.', 'converter-studio'),
              runner.done,
              runner.failed,
            ),
            runner.lastError && runner.lastError.code
              ? ` ${messageFor(runner.lastError.code, config)}`
              : '',
          )
        : null;
    const buttons = h(
      'p',
      { class: 'cvs-actions' },
      runner.state === 'paused'
        ? h(
            'button',
            { type: 'button', class: 'button', onclick: () => runner.resume() },
            __('Resume', 'converter-studio'),
          )
        : runner.state !== 'blocked'
          ? h(
              'button',
              { type: 'button', class: 'button', onclick: () => runner.pause() },
              __('Pause', 'converter-studio'),
            )
          : null,
      config.canManage && total
        ? h(
            'button',
            {
              type: 'button',
              class: 'button-link cvs-link-danger',
              onclick: () => {
                if (
                  !window.confirm(
                    __('Empty the queue? Work already done is kept.', 'converter-studio'),
                  )
                )
                  return;
                runner.pause();
                stopQueue()
                  .then(refresh)
                  .catch((error) =>
                    notice(
                      (error && error.message) || messageFor('other'),
                      'error',
                      'cvs-action-error',
                    ),
                  )
                  .finally(() => runner.resume());
              },
            },
            __('Empty the queue', 'converter-studio'),
          )
        : null,
    );
    render(
      queueBox,
      h(
        'p',
        { class: 'cvs-big' },
        sprintf(
          /* translators: %d: number of queued tasks. */
          _n('%d file queued', '%d files queued', total, 'converter-studio'),
          total,
        ),
      ),
      rows.length ? h('ul', { class: 'cvs-list' }, rows) : null,
      state,
      status.queue.failed
        ? h(
            'p',
            {},
            sprintf(
              /* translators: %d: number of files. */
              _n(
                '%d file could not be converted.',
                '%d files could not be converted.',
                status.queue.failed,
                'converter-studio',
              ),
              status.queue.failed,
            ),
            ' ',
            h(
              'a',
              { href: `${config.mediaUrl}?page=converter-studio&tab=scan` },
              __('See the health scan', 'converter-studio'),
            ),
          )
        : null,
      session,
      buttons,
    );
  };

  const drawSavings = () => {
    const t = status.totals;
    if (!t.images) {
      render(savingsBox, h('p', {}, __('No copies yet.', 'converter-studio')));
      return;
    }
    const percent = t.original ? Math.round((t.saved / t.original) * 100) : 0;
    render(
      savingsBox,
      h(
        'p',
        { class: 'cvs-big' },
        sprintf(
          /* translators: 1: bytes saved, 2: percent. */ __(
            '%1$s saved (%2$d%%)',
            'converter-studio',
          ),
          formatBytes(t.saved),
          percent,
        ),
      ),
      h(
        'p',
        {},
        sprintf(
          /* translators: 1: number of images, 2: size of the originals, 3: size of the copies. */
          _n(
            '%1$d image: originals %2$s, copies %3$s. Visitors whose browsers show AVIF or WebP download the copies.',
            '%1$d images: originals %2$s, copies %3$s. Visitors whose browsers show AVIF or WebP download the copies.',
            t.images,
            'converter-studio',
          ),
          t.images,
          formatBytes(t.original),
          formatBytes(t.copies),
        ),
      ),
    );
  };

  /** Some web servers send .avif files with a generic type; browsers then refuse them in <picture>. */
  const checkSample = async (url) => {
    if (!url || checkedSample) return;
    checkedSample = true;
    try {
      const response = await fetch(url, { method: 'HEAD', cache: 'no-store' });
      const type = response.headers.get('content-type') || '';
      if (response.ok && !/^image\/(avif|webp)/.test(type)) {
        notice(
          sprintf(
            /* translators: %s: the content type the server sent. */
            __(
              'Your web server sends the copies as “%s” instead of image/avif or image/webp. Add the types to its configuration: for Apache, “AddType image/avif .avif” and “AddType image/webp .webp” in .htaccess; for nginx, “image/avif avif;” and “image/webp webp;” in mime.types.',
              'converter-studio',
            ),
            type || '?',
          ),
          'warning',
          'cvs-mime-notice',
        );
      }
    } catch {
      // Not decisive; skip.
    }
  };

  const showError = (error) =>
    notice((error && error.message) || messageFor('other'), 'error', 'cvs-action-error');

  /** Queues a task for every image that needs it, in batches; resolves with how many were added. */
  const enqueueAll = async (task) => {
    let after = 0;
    let added = 0;
    do {
      const result = await enqueue(task, { all: true, after });
      added += result.added;
      after = result.next;
      render(
        queueBox,
        h(
          'p',
          {},
          sprintf(
            /* translators: %d: number of images. */ __(
              'Queuing images… %d so far',
              'converter-studio',
            ),
            added,
          ),
        ),
      );
    } while (after);
    return added;
  };

  const queuedNotice = (added) =>
    notice(
      sprintf(
        /* translators: %d: number of images. */
        _n(
          '%d image queued. Keep this page open while it converts.',
          '%d images queued. Keep this page open while they convert.',
          added,
          'converter-studio',
        ),
        added,
      ),
      'info',
      'cvs-bulk-notice',
    );

  const bulkStart = document.getElementById('cvs-bulk-start');
  const startBulk = async () => {
    bulkStart.disabled = true;
    let added;
    try {
      added = await enqueueAll('modern');
      if (config.settings && config.settings.resize) await enqueueAll('resize');
      if (config.settings && config.settings.compress) await enqueueAll('compress');
    } finally {
      bulkStart.disabled = false;
    }
    queuedNotice(added);
    await refresh();
    runner.kick();
  };
  bulkStart?.addEventListener('click', () => startBulk().catch(showError));

  const compressStart = document.getElementById('cvs-compress-start');
  compressStart?.addEventListener('click', () => {
    compressStart.disabled = true;
    enqueueAll('compress')
      .then(async (added) => {
        queuedNotice(added);
        await refresh();
        runner.kick();
      })
      .catch(showError)
      .finally(() => {
        compressStart.disabled = false;
      });
  });

  /** Serves the originals of every compressed image again, in batches (their versions are deleted). */
  const compressRestore = document.getElementById('cvs-compress-restore');
  compressRestore?.addEventListener('click', () =>
    (async () => {
      if (
        !window.confirm(
          __(
            'Use the originals of every compressed image again? Their compressed versions are deleted, and the images are not compressed again unless you ask for it.',
            'converter-studio',
          ),
        )
      ) {
        return;
      }
      compressRestore.disabled = true;
      runner.pause();
      let after = 0;
      let done = 0;
      try {
        do {
          const result = await compressAll('restore', after);
          done += result.done;
          after = result.next;
        } while (after);
      } finally {
        compressRestore.disabled = false;
        runner.resume();
      }
      notice(
        sprintf(
          /* translators: %d: number of images. */
          _n(
            'The originals of %d image are served again. If you use a page cache or a CDN, clear it.',
            'The originals of %d images are served again. If you use a page cache or a CDN, clear it.',
            done,
            'converter-studio',
          ),
          done,
        ),
        'success',
        'cvs-compress-notice',
      );
      await refresh();
    })().catch(showError),
  );

  // What the welcome screen asked for: queued once, as the buttons above do.
  if (config.start && config.start.length) {
    (async () => {
      let added = 0;
      for (const task of config.start) added += await enqueueAll(task);
      queuedNotice(added);
      await refresh();
      runner.kick();
    })().catch(showError);
  }

  const restoreAll = document.getElementById('cvs-restore-all');
  const removeAll = async () => {
    if (
      !window.confirm(
        __(
          'Delete all AVIF and WebP copies made by Converter Studio? Your originals are not touched. Pages that a page cache or CDN saved earlier will show broken images until you clear that cache.',
          'converter-studio',
        ),
      )
    )
      return;
    restoreAll.disabled = true;
    runner.pause();
    let after = 0;
    let deleted = 0;
    try {
      do {
        const result = await restore({ all: true, after });
        deleted += result.deleted;
        after = result.next;
      } while (after);
    } finally {
      restoreAll.disabled = false;
      runner.resume();
    }
    notice(
      sprintf(
        /* translators: %d: number of files. */ _n(
          '%d copy deleted.',
          '%d copies deleted.',
          deleted,
          'converter-studio',
        ),
        deleted,
      ),
      'success',
      'cvs-restore-notice',
    );
    notice(
      __(
        'Clear your page cache and CDN now: pages they saved earlier still point at the deleted copies.',
        'converter-studio',
      ),
      'warning',
      'cvs-cache-notice',
    );
    await refresh();
  };
  restoreAll?.addEventListener('click', () => removeAll().catch(showError));

  let timer = 0;
  const onRunnerChange = () => {
    draw();
    if (!timer) {
      timer = setTimeout(
        () => {
          timer = 0;
          refresh();
        },
        runner.state === 'running' || runner.serverBusy ? 3000 : 500,
      );
    }
  };
  refresh();
  // An add-on's task labels, registered after this page drew.
  onExtension(draw);
  /** Status the desktop panel read: the same drawing. */
  const show = (next) => {
    status = next;
    runner.queued = sumQueue(status.queue);
    draw();
  };
  return { onRunnerChange, refresh, show };
}
