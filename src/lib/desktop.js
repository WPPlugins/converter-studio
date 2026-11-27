import { desktopCode, getStatus } from './api.js';
import { h, notice, render } from './dom.js';
import { browser } from './engine.js';
import { messageFor } from './messages.js';
import { sumQueue } from './runner.js';

const { __, _n, sprintf } = wp.i18n;

/**
 * Opens a converter-studio:// link. Firefox shows an error page for a scheme it cannot open, so there
 * the link goes through a hidden frame and the admin page stays.
 */
function launch(link) {
  if (browser().family === 'firefox') {
    const frame = h('iframe', { src: link, hidden: true, title: '' });
    document.body.append(frame);
    setTimeout(() => frame.remove(), 10000);
    return;
  }
  window.location.href = link;
}

const ago = (seconds) =>
  seconds < 60
    ? sprintf(
        /* translators: %d: seconds. */ _n(
          '%d second ago',
          '%d seconds ago',
          seconds,
          'converter-studio',
        ),
        seconds,
      )
    : sprintf(
        /* translators: %d: minutes. */ _n(
          '%d minute ago',
          '%d minutes ago',
          Math.round(seconds / 60),
          'converter-studio',
        ),
        Math.round(seconds / 60),
      );

/**
 * "Do it with the desktop app" and the app's progress, read from the site: the computer's name, when the
 * app last reported, and how many tasks are left. While the app works, this page takes no tasks.
 */
export function desktopPanel(config, runner, { onStatus } = {}) {
  const box = document.getElementById('cvs-desktop-status');
  let runs = [];
  let left = 0;
  let hint = false;
  let timer = 0;

  const draw = () => {
    if (!box) return;
    const waiting = runner.desktopAsked && !runs.some((run) => run.active);
    render(
      box,
      runs.map((run) =>
        h(
          'p',
          { class: 'cvs-desktop-run', 'data-state': run.state },
          h('strong', {}, run.name),
          ' ',
          run.state === 'running' && run.active
            ? __('is converting your media.', 'converter-studio')
            : run.state === 'paused' && run.active
              ? __('is paused.', 'converter-studio')
              : run.state === 'finished'
                ? __('finished.', 'converter-studio')
                : __('stopped.', 'converter-studio'),
          ' ',
          sprintf(
            /* translators: 1: files converted, 2: files that failed. */
            __('%1$d done, %2$d failed.', 'converter-studio'),
            run.done,
            run.failed,
          ),
          ' ',
          run.active
            ? sprintf(
                /* translators: %d: tasks still queued. */
                _n('%d task left.', '%d tasks left.', left, 'converter-studio'),
                left,
              )
            : '',
          ' ',
          h(
            'span',
            { class: 'cvs-muted' },
            sprintf(
              /* translators: %s: "5 seconds ago". */ __('Last seen %s.', 'converter-studio'),
              ago(run.seen),
            ),
          ),
        ),
      ),
      waiting
        ? h(
            'p',
            { class: 'cvs-muted' },
            __(
              'Waiting for the desktop app. It asks on your computer before it starts; this page leaves the work to it.',
              'converter-studio',
            ),
          )
        : null,
      waiting && hint
        ? h(
            'p',
            { class: 'cvs-desktop-hint' },
            __('Didn’t open?', 'converter-studio'),
            ' ',
            h(
              'a',
              { href: config.download, target: '_blank', rel: 'noopener' },
              __('Download Converter Studio', 'converter-studio'),
            ),
            ' ',
            __(
              '(free, for Windows, macOS and Linux), then click the button again.',
              'converter-studio',
            ),
            ' ',
            h(
              'button',
              {
                type: 'button',
                class: 'button-link',
                onclick: () => {
                  hint = false;
                  runner.cancelDesktop();
                  draw();
                },
              },
              __('Convert on this page instead', 'converter-studio'),
            ),
          )
        : null,
    );
  };

  const poll = async () => {
    let status;
    try {
      status = await getStatus();
    } catch {
      return;
    }
    runs = status.desktop || [];
    left = sumQueue(status.queue);
    runner.setDesktopActive(runs.some((run) => run.active && run.state === 'running'));
    draw();
    if (onStatus) onStatus(status);
  };

  /** Polls every 5 seconds while the app is asked for or working. */
  const watch = () => {
    clearTimeout(timer);
    const busy = runner.desktopAsked || runs.some((run) => run.active);
    if (!busy) return;
    timer = setTimeout(() => poll().finally(watch), 5000);
  };

  /**
   * Opens the app for this site. `prepare` queues the work first (a "Fix all" or one row). The page
   * stops taking tasks at once, so the app gets them.
   */
  const open = async (prepare) => {
    runner.askDesktop();
    hint = false;
    draw();
    try {
      if (prepare) await prepare();
      const { link } = await desktopCode();
      launch(link);
    } catch (error) {
      runner.cancelDesktop();
      draw();
      notice((error && error.message) || messageFor('other'), 'error', 'cvs-desktop-error');
      return;
    }
    setTimeout(() => {
      if (
        document.visibilityState === 'visible' &&
        document.hasFocus() &&
        !runs.some((run) => run.active)
      ) {
        hint = true;
        draw();
      }
    }, 3000);
    watch();
  };

  document.getElementById('cvs-desktop-start')?.addEventListener('click', (event) => {
    event.target.disabled = true;
    open().finally(() => {
      event.target.disabled = false;
    });
  });

  /** Status read elsewhere (the overview's refresh) updates the runs too. */
  const update = (status) => {
    runs = status.desktop || [];
    left = sumQueue(status.queue);
    runner.setDesktopActive(runs.some((run) => run.active && run.state === 'running'));
    draw();
    watch();
  };

  poll().finally(watch);
  return { open, update };
}
