import { api, enqueue, scanBatch, unresize } from './api.js';
import { h, notice, render } from './dom.js';
import { onExtension, withScanSections } from './extensions.js';
import { messageFor } from './messages.js';

const { __, _n, sprintf } = wp.i18n;

/** Rows shown per finding; "Fix all" covers the rest too. */
const SHOWN = 100;

/**
 * This plugin's sections, in order. iPhone videos are listed for what they are, with no fix here; an
 * add-on may register sections of its own, or in place of one of these (extensions.js).
 */
const SECTIONS = () => [
  {
    type: 'heic',
    title: __('HEIC photos', 'converter-studio'),
    about: __(
      'iPhone photos most browsers cannot show. They become JPEGs; the HEIC stays as the original image.',
      'converter-studio',
    ),
    fix: __('Convert to JPEG', 'converter-studio'),
  },
  {
    type: 'video',
    title: __('iPhone videos (MOV, HEVC)', 'converter-studio'),
    about: __(
      'Chrome and Firefox often cannot play them. Converter Studio Pro turns each into an H.264 MP4 with a poster image that plays in every browser: in this browser, with the desktop app, on your server or on converter.studio.',
      'converter-studio',
    ),
    pro: true,
  },
  {
    type: 'oversized',
    title: __('Oversized images', 'converter-studio'),
    about: __(
      'Originals larger than the big image threshold. Shrinking makes a smaller file, as WordPress does for big uploads; the original is kept as it is.',
      'converter-studio',
    ),
    fix: __('Shrink', 'converter-studio'),
  },
  {
    type: 'resized',
    title: __('Shrunk originals', 'converter-studio'),
    about: __(
      'Images this plugin shrank. Their originals are kept and can be their files again.',
      'converter-studio',
    ),
  },
  {
    type: 'gif',
    title: __('Big GIFs', 'converter-studio'),
    about: __(
      'GIFs over 1 MB. Still GIFs get AVIF or WebP copies; animated GIFs are kept as they are in this version.',
      'converter-studio',
    ),
    fix: __('Make copies', 'converter-studio'),
  },
  {
    type: 'copies',
    title: __('Images without AVIF or WebP copies', 'converter-studio'),
    about: __(
      'Copies are made for the full size and every sub-size and served with <picture>; the originals are kept.',
      'converter-studio',
    ),
    fix: __('Make copies', 'converter-studio'),
  },
  {
    type: 'compress',
    title: __('Images that can be compressed', 'converter-studio'),
    about: __(
      'JPEG and PNG images, with all their sizes, without compressed versions yet. The original files are not changed; JPEGs already at or below the quality setting are left as they are.',
      'converter-studio',
    ),
    fix: __('Compress', 'converter-studio'),
  },
  {
    type: 'poster',
    title: __('Videos without a poster image', 'converter-studio'),
    about: __(
      'A frame at about one second becomes the video’s featured image, which the video block uses as its poster.',
      'converter-studio',
    ),
    fix: __('Make poster', 'converter-studio'),
  },
  {
    type: 'office',
    title: __('Office documents without a PDF', 'converter-studio'),
    about: __(
      'Word, Excel, PowerPoint and OpenDocument files. The desktop app makes a PDF of each as a new Media Library item, with LibreOffice; the document stays.',
      'converter-studio',
    ),
    fix: __('Make PDF with the desktop app', 'converter-studio'),
    desktopOnly: true,
  },
];

/** The health scan tab. */
export function scan(config, runner, desktop) {
  const button = document.getElementById('cvs-scan-start');
  const progress = document.getElementById('cvs-scan-progress');
  const results = document.getElementById('cvs-scan-results');
  let items = [];

  const run = async () => {
    button.disabled = true;
    items = [];
    let after = 0;
    let scanned = 0;
    try {
      do {
        const batch = await scanBatch(after);
        items.push(...batch.items);
        scanned += batch.scanned;
        after = batch.next;
        render(
          progress,
          h(
            'p',
            {},
            sprintf(
              /* translators: %d: number of files. */ __('Scanned %d files…', 'converter-studio'),
              scanned,
            ),
          ),
        );
      } while (after);
      render(
        progress,
        h(
          'p',
          {},
          sprintf(
            /* translators: 1: files scanned, 2: findings. */
            __('Scanned %1$d files. %2$d findings.', 'converter-studio'),
            scanned,
            items.length,
          ),
        ),
      );
      draw();
    } catch (error) {
      render(
        progress,
        h('p', { class: 'cvs-error' }, (error && error.message) || messageFor('other')),
      );
    } finally {
      button.disabled = false;
    }
  };

  /** Runs an action from a button; an error becomes a notice instead of an unhandled rejection. */
  const guard = (action) => (event) => {
    Promise.resolve(action(event)).catch((error) => {
      notice((error && error.message) || messageFor('other'), 'error', 'cvs-action-error');
      if (event && event.target) event.target.disabled = false;
    });
  };

  const queue = async (task, ids) => {
    let added = 0;
    for (let i = 0; i < ids.length; i += 500) {
      added += (await enqueue(task, { ids: ids.slice(i, i + 500) })).added;
    }
    for (const item of items) if (item.task === task && ids.includes(item.id)) item.queued = true;
    draw();
    runner.kick();
    return added;
  };

  const statusCell = (item) => {
    if (item.type === 'gif' && item.animated) {
      return h('span', { class: 'cvs-muted' }, __('Animated: kept as GIF', 'converter-studio'));
    }
    if (item.queued && item.task === 'office') {
      return h('span', { class: 'cvs-muted' }, messageFor('needs_desktop'));
    }
    if (item.queued && item.tooLong) {
      return h('span', { class: 'cvs-muted' }, messageFor('server_too_long'));
    }
    if (item.failed === 'desktop_limit') {
      return h(
        'span',
        { class: 'cvs-error' },
        messageFor(item.failed, config),
        ' ',
        h(
          'a',
          { href: config.pricingUrl, target: '_blank', rel: 'noopener' },
          __('See the plans', 'converter-studio'),
        ),
      );
    }
    if (item.queued) {
      if ((item.task === 'heic' && !runner.caps?.heic) || (item.hevc && !runner.caps?.hevc)) {
        return h(
          'span',
          { class: 'cvs-muted' },
          __(
            'Queued. If this browser cannot decode it, it waits for one that can.',
            'converter-studio',
          ),
        );
      }
      return h('span', { class: 'cvs-muted' }, __('Queued', 'converter-studio'));
    }
    if (item.failed) return h('span', { class: 'cvs-error' }, messageFor(item.failed, config));
    return '';
  };

  /** What an add-on's section gets for its rows' own buttons. */
  const helpers = {
    h,
    guard,
    notice,
    messageFor,
    api,
    apiFetch: (options) => wp.apiFetch(options),
    queue,
    /** Takes rows off the list: those of an attachment ID, or those a function picks (then draw()). */
    removeItem: (which) => {
      items = items.filter((item) =>
        typeof which === 'function' ? !which(item) : item.id !== Number(which),
      );
    },
    draw: () => draw(),
  };

  const actionCell = (item, section) => {
    if (typeof section.actions === 'function') {
      try {
        return section.actions(item, helpers) || '';
      } catch (error) {
        console.error('Converter Studio extension:', error);
        return '';
      }
    }
    if (item.type === 'resized') {
      return h(
        'button',
        {
          type: 'button',
          class: 'button button-small',
          onclick: async (event) => {
            event.target.disabled = true;
            try {
              await unresize(item.id);
              items = items.filter((i) => !(i.id === item.id && i.type === 'resized'));
              draw();
              notice(
                __(
                  'The original is the image’s file again. If you use a page cache, clear it.',
                  'converter-studio',
                ),
                'success',
              );
            } catch (error) {
              notice(error.message || messageFor('other'), 'error');
              event.target.disabled = false;
            }
          },
        },
        __('Put the original back', 'converter-studio'),
      );
    }
    if (!section.fix || (item.type === 'gif' && item.animated)) return '';
    // Queued work can still be handed to the desktop app.
    const withDesktop = desktop
      ? h(
          'button',
          {
            type: 'button',
            class: section.desktopOnly ? 'button button-small' : 'button-link cvs-desktop-row',
            onclick: guard((event) => {
              event.target.disabled = true;
              return desktop.open(() => (item.queued ? null : queue(item.task, [item.id])));
            }),
          },
          section.desktopOnly
            ? item.failed
              ? __('Retry with the desktop app', 'converter-studio')
              : section.fix
            : __('Desktop app', 'converter-studio'),
        )
      : null;
    if (section.desktopOnly) return item.queued && !desktop ? '' : withDesktop;
    return h(
      'span',
      { class: 'cvs-row-actions' },
      item.queued
        ? null
        : h(
            'button',
            {
              type: 'button',
              class: 'button button-small',
              onclick: guard((event) => {
                event.target.disabled = true;
                return queue(item.task, [item.id]);
              }),
            },
            item.failed ? __('Retry', 'converter-studio') : section.fix,
          ),
      withDesktop,
    );
  };

  const draw = () => {
    if (!items.length) {
      render(
        results,
        h('p', {}, __('Nothing to fix. Your Media Library is in good shape.', 'converter-studio')),
      );
      return;
    }
    const sections = withScanSections(SECTIONS())
      .map((section) => ({ section, rows: items.filter((item) => item.type === section.type) }))
      .filter(({ rows }) => rows.length);
    render(
      results,
      sections.map(({ section, rows }) => {
        const fixable = rows.filter(
          (item) => !item.queued && !(item.type === 'gif' && item.animated),
        );
        // What the desktop app can take: the rows to fix, and those already queued.
        const workable = rows.filter((item) => !(item.type === 'gif' && item.animated));
        return h(
          'div',
          { class: 'cvs-section', 'data-type': section.type },
          h('h3', {}, `${section.title} (${rows.length})`),
          h('p', { class: 'cvs-muted' }, section.about),
          section.pro && config.proUrl
            ? h(
                'p',
                { class: 'cvs-actions' },
                h(
                  'a',
                  {
                    class: 'button button-primary',
                    href: config.proUrl,
                    target: '_blank',
                    rel: 'noopener',
                  },
                  __('Get Converter Studio Pro', 'converter-studio'),
                ),
              )
            : null,
          section.fix && (fixable.length || (desktop && workable.length))
            ? h(
                'p',
                { class: 'cvs-actions' },
                section.desktopOnly || !fixable.length
                  ? null
                  : h(
                      'button',
                      {
                        type: 'button',
                        class: 'button',
                        onclick: guard(async (event) => {
                          event.target.disabled = true;
                          const added = await queue(
                            rows[0].task,
                            fixable.map((item) => item.id),
                          );
                          notice(
                            sprintf(
                              /* translators: %d: number of files. */ _n(
                                '%d file queued.',
                                '%d files queued.',
                                added,
                                'converter-studio',
                              ),
                              added,
                            ),
                            'info',
                            'cvs-fix-notice',
                          );
                        }),
                      },
                      sprintf(
                        /* translators: %d: number of files. */ __(
                          'Fix all (%d)',
                          'converter-studio',
                        ),
                        fixable.length,
                      ),
                    ),
                desktop && workable.length
                  ? h(
                      'button',
                      {
                        type: 'button',
                        class: section.desktopOnly ? 'button' : 'button cvs-desktop-all',
                        onclick: guard((event) => {
                          event.target.disabled = true;
                          return desktop.open(() =>
                            fixable.length
                              ? queue(
                                  rows[0].task,
                                  fixable.map((item) => item.id),
                                )
                              : null,
                          );
                        }),
                      },
                      sprintf(
                        /* translators: %d: number of files. */ __(
                          'Do it with the desktop app (%d)',
                          'converter-studio',
                        ),
                        workable.length,
                      ),
                    )
                  : null,
              )
            : null,
          h(
            'table',
            { class: 'widefat striped cvs-table' },
            h(
              'thead',
              {},
              h(
                'tr',
                {},
                h(
                  'th',
                  { class: 'cvs-col-thumb' },
                  h('span', { class: 'screen-reader-text' }, __('Preview', 'converter-studio')),
                ),
                h('th', {}, __('File', 'converter-studio')),
                h('th', {}, __('Details', 'converter-studio')),
                h('th', {}, __('Status', 'converter-studio')),
                h(
                  'th',
                  {},
                  h('span', { class: 'screen-reader-text' }, __('Actions', 'converter-studio')),
                ),
              ),
            ),
            h(
              'tbody',
              {},
              rows.slice(0, SHOWN).map((item) =>
                h(
                  'tr',
                  { 'data-id': item.id },
                  h(
                    'td',
                    { class: 'cvs-col-thumb' },
                    h('img', {
                      src: item.thumb,
                      alt: '',
                      width: 40,
                      height: 40,
                      loading: 'lazy',
                    }),
                  ),
                  h('td', {}, h('a', { href: item.edit }, item.title || `#${item.id}`)),
                  h('td', {}, item.detail),
                  h('td', {}, statusCell(item)),
                  h('td', {}, actionCell(item, section)),
                ),
              ),
            ),
          ),
          rows.length > SHOWN
            ? h(
                'p',
                { class: 'cvs-muted' },
                sprintf(
                  /* translators: %d: number of files. */ __('And %d more.', 'converter-studio'),
                  rows.length - SHOWN,
                ),
              )
            : null,
        );
      }),
    );
  };

  button?.addEventListener('click', run);
  // A section an add-on registers after the results were drawn.
  onExtension(() => {
    if (items.length) draw();
  });
  return { run };
}
