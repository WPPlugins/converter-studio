/**
 * What an add-on adds to this plugin's pages in the browser: task types the page's queue runner can do
 * (with their labels and failure texts), converters that change a file before it uploads, sections of
 * the health scan, and failure texts. Such a plugin pushes a function onto
 * `window.converterStudioExtensions`, before or after admin.js loads; it is called with the API below.
 * This plugin itself registers nothing here.
 *
 *   (window.converterStudioExtensions = window.converterStudioExtensions || []).push((api) => {
 *     api.registerTask('example', { label: 'Examples', available: () => true, run: async (job, ctx) => {} });
 *     api.registerUploadConverter({ test: (file) => /\.example$/i.test(file.name), convert: async () => {} });
 *     api.registerScanSection({ type: 'example', title: 'Examples', about: '…', fix: 'Fix' });
 *     api.registerMessages({ example_failed: 'The example failed.' });
 *   });
 */

const tasks = new Map();
const converters = [];
const sections = [];
const messages = new Map();
const listeners = new Set();

const changed = () => {
  for (const listener of listeners) listener();
};

/**
 * Failure texts for reason codes this plugin does not know: code → a sentence, or a function of the
 * context ({ maxUpload }) that returns one.
 */
function registerMessages(map) {
  if (!map || typeof map !== 'object') return;
  for (const [code, text] of Object.entries(map)) {
    if (typeof text === 'string' || typeof text === 'function') messages.set(code, text);
  }
}

/**
 * A task type for the queue runner: `run(job, ctx)` resolves when the server has the result (ctx as the
 * built-in tasks get it, plus `ctx.api`), `available(caps)` says whether this browser can do it,
 * `timeLimit(job)` (optional) how long it may take in milliseconds, `label` (optional) what the Overview
 * calls the queued tasks of this type, `messages` (optional) failure texts as for registerMessages().
 */
function registerTask(name, handler) {
  if (typeof name !== 'string' || !handler || typeof handler.run !== 'function') return;
  tasks.set(name, handler);
  if (handler.messages) registerMessages(handler.messages);
  changed();
}

/**
 * A converter for uploads: `test(file)` picks the files it takes, `enabled(config)` whether it runs now,
 * `label(name)` the line the status panel shows, `convert(file, { maxBytes, onProgress })` resolves
 * with the new File.
 */
function registerUploadConverter(converter) {
  if (!converter || typeof converter.test !== 'function' || typeof converter.convert !== 'function')
    return;
  converters.push(converter);
}

/**
 * A section of the health scan, for findings of its `type` (the server's converter_studio_scan_findings):
 * `title`, `about`, and optionally `fix` (the button that queues the row's task), `desktopOnly`, `pro`
 * (a link to the add-on instead of a fix) and `actions(item, helpers)`, which returns the row's own
 * buttons (helpers: h, guard, notice, removeItem, draw, api). It replaces this plugin's section of the
 * same type, or goes `after` the section of that type (at the end when none).
 */
function registerScanSection(section) {
  if (!section || typeof section.type !== 'string' || typeof section.title !== 'string') return;
  const index = sections.findIndex((known) => known.type === section.type);
  if (index >= 0) sections.splice(index, 1, section);
  else sections.push(section);
  changed();
}

/** Task types other plugins registered. */
export const extraTasks = () => tasks;

/** The Overview's label of a task type another plugin registered ('' when none). */
export function taskLabel(name) {
  const handler = tasks.get(name);
  return handler && typeof handler.label === 'string' ? handler.label : '';
}

/** A registered failure text for a reason code ('' when none). */
export function extraMessage(code, context) {
  const text = messages.get(code);
  if (typeof text === 'function') {
    try {
      return String(text(context || {}) || '');
    } catch {
      return '';
    }
  }
  return text || '';
}

/**
 * This plugin's scan sections with those other plugins registered: a registered section takes the place
 * of the built-in one of its type, or goes after the one its `after` names (else at the end).
 */
export function withScanSections(builtIn) {
  const out = builtIn.slice();
  for (const section of sections) {
    const same = out.findIndex((known) => known.type === section.type);
    if (same >= 0) {
      out.splice(same, 1, section);
      continue;
    }
    const after = section.after ? out.findIndex((known) => known.type === section.after) : -1;
    if (after >= 0) out.splice(after + 1, 0, section);
    else out.push(section);
  }
  return out;
}

/** The converter another plugin registered for a file (undefined when none). */
export function converterFor(file) {
  return converters.find((converter) => {
    try {
      return converter.test(file);
    } catch {
      return false;
    }
  });
}

/** Calls `listener` whenever something is registered (the runner looks for work again, pages redraw). */
export function onExtension(listener) {
  listeners.add(listener);
}

/** Takes the registrations queued before this script ran, and those made later. */
export function installExtensions(api) {
  const full = {
    ...api,
    registerTask,
    registerUploadConverter,
    registerScanSection,
    registerMessages,
  };
  const queued = Array.isArray(window.converterStudioExtensions)
    ? window.converterStudioExtensions
    : [];
  const run = (extension) => {
    try {
      if (typeof extension === 'function') extension(full);
    } catch (error) {
      // An add-on's mistake must not stop this plugin.
      console.error('Converter Studio extension:', error);
    }
  };
  window.converterStudioExtensions = { push: run };
  queued.forEach(run);
}
