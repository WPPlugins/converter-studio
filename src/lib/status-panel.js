import { h, render } from './dom.js';
import { messageFor } from './messages.js';

const { __, _n, sprintf } = wp.i18n;

/**
 * A small panel in the corner of the media screens and the editor: conversions before upload, and the
 * queue running on this page. It appears only while there is something to say.
 */
export function createStatusPanel(config) {
  let panel = null;
  const items = new Set();
  let runnerLine = null;

  const ensure = () => {
    if (panel) return panel;
    panel = h('div', {
      class: 'cvs-panel',
      role: 'status',
      'aria-live': 'polite',
    });
    document.body.append(panel);
    return panel;
  };

  const redraw = () => {
    if (!items.size && !runnerLine) {
      panel?.remove();
      panel = null;
      return;
    }
    const working = [...items].some((item) => !item.finished) || Boolean(runnerLine);
    render(
      ensure(),
      h(
        'strong',
        { class: 'cvs-panel-title' },
        working ? h('span', { class: 'spinner is-active cvs-panel-spinner' }) : null,
        __('Converter Studio', 'converter-studio'),
      ),
      runnerLine,
      [...items].map((item) => item.element),
    );
  };

  return {
    add(text) {
      const item = { element: h('p', {}, text), text, finished: false };
      items.add(item);
      redraw();
      return item;
    },
    update(item, percent) {
      render(
        item.element,
        `${item.text} ${percent}%`,
        h(
          'span',
          { class: 'cvs-panel-bar' },
          h('span', { style: `width: ${Math.max(0, Math.min(100, percent))}%` }),
        ),
      );
    },
    done(item, text, warning = false) {
      item.finished = true;
      render(item.element, text);
      item.element.className = warning ? 'cvs-panel-warning' : '';
      redraw();
      setTimeout(
        () => {
          items.delete(item);
          redraw();
        },
        warning ? 20000 : 6000,
      );
    },
    /** A message with a link (what an add-on would do here), shown for half a minute. */
    note(text, url, linkText) {
      const item = {
        element: h(
          'p',
          { class: 'cvs-panel-note' },
          text,
          url ? ' ' : null,
          url ? h('a', { href: url, target: '_blank', rel: 'noopener' }, linkText) : null,
        ),
        text,
        finished: true,
      };
      items.add(item);
      redraw();
      setTimeout(() => {
        items.delete(item);
        redraw();
      }, 30000);
    },
    /** One line for the queue runner on this page. */
    runner(runner) {
      if (runner.state === 'blocked') {
        runnerLine = h('p', { class: 'cvs-panel-warning' }, messageFor(runner.blockedCode));
      } else if (runner.state === 'running' && runner.current) {
        const { job, progress } = runner.current;
        runnerLine = h(
          'p',
          {},
          sprintf(
            /* translators: 1: file title, 2: files still queued. */
            _n(
              'Converting “%1$s” in this browser. %2$d more queued. Keep this page open.',
              'Converting “%1$s” in this browser. %2$d more queued. Keep this page open.',
              runner.queued,
              'converter-studio',
            ),
            job.title,
            Math.max(0, runner.queued - 1),
          ) + (progress ? ` ${Math.round(progress * 100)}%` : ''),
          ' ',
          h(
            'a',
            { href: `${config.mediaUrl}?page=converter-studio` },
            __('Details', 'converter-studio'),
          ),
        );
      } else if (runner.serverBusy) {
        runnerLine = h(
          'p',
          {},
          __('Converting on your server. Keep this page open.', 'converter-studio'),
          ' ',
          h(
            'a',
            { href: `${config.mediaUrl}?page=converter-studio` },
            __('Details', 'converter-studio'),
          ),
        );
      } else {
        runnerLine = null;
      }
      redraw();
    },
  };
}
