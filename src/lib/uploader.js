import { completeJob } from './api.js';
import { capabilities, loadMedia } from './engine.js';
import { converterFor } from './extensions.js';
import { messageFor } from './messages.js';

/**
 * Converts HEIC photos in the browser before they upload, in every uploader that WordPress builds on
 * plupload: the Media Library grid, the media modal (block editor, widgets, Customizer) and Media → Add
 * New. The converted JPEG goes back into the same uploader, so the original never reaches the server.
 * When this browser cannot convert a file, the original uploads as it is and the server's queue takes it
 * from there. Other plugins can convert more kinds of file here (extensions.js). A MOV video that no such
 * converter takes uploads as it is, and the panel says once what Converter Studio Pro would do.
 *
 * Videos also get their poster image here, from the local file, once the upload has its attachment ID.
 *
 * The block editor's own upload path (drag and drop onto a block, the block's Upload button) does not go
 * through plupload and has no hook for this; files from there are queued after they upload.
 */

const HEIC = /\.(heic|heif)$/i;
const MOV = /\.(mov|qt)$/i;
const VIDEO = /\.(mp4|m4v|mov|qt|webm)$/i;
/** plupload runs higher priorities first; WordPress 7.2's own media pipeline binds at 100. */
const PRIORITY = 200;

const { __, sprintf } = wp.i18n;

/** Files this script handed back to plupload (they must not be taken again), by name and size. */
const passThrough = new Set();
const keyOf = (file) => `${file.name}:${file.size}`;
/** Poster JPEGs waiting for their video's attachment ID, by upload file name. */
const posters = new Map();
/** An upload that never finishes does not keep its poster in memory for longer than this. */
const POSTER_KEEP = 30 * 60 * 1000;

function keepPoster(name, pending) {
  const entry = { pending, timer: setTimeout(() => dropPoster(name, entry), POSTER_KEEP) };
  dropPoster(name);
  posters.set(name, entry);
}

function dropPoster(name, only) {
  const entry = posters.get(name);
  if (!entry || (only && entry !== only)) return;
  clearTimeout(entry.timer);
  posters.delete(name);
}

let capsPromise = null;
const caps = () => (capsPromise ||= capabilities());

/**
 * @param {object} config window.converterStudioConfig
 * @param {{ add: Function, update: Function, done: Function }} status The floating status panel.
 * @param {() => void} onUploaded Called after an upload finishes (the queue may have new work).
 */
export function hookUploaders(config, status, onUploaded) {
  const bind = (up) => {
    if (!up || up.__converterStudioBound) return;
    up.__converterStudioBound = true;
    up.bind(
      'FilesAdded',
      (uploader, files) => onFilesAdded(uploader, files, config, status),
      null,
      PRIORITY,
    );
    // A file a converter makes fit the upload limit may be larger than the limit itself, so plupload
    // rejects it before FilesAdded: when a registered converter takes it, it gets it here instead.
    up.bind(
      'Error',
      (uploader, error) => {
        if (!error || error.code !== window.plupload?.FILE_SIZE_ERROR || !error.file)
          return undefined;
        const native = nativeOf(error.file);
        const converter = native && converterFor(native);
        if (!converter || !enabled(converter, config) || passThrough.has(keyOf(native)))
          return undefined;
        convertThenAdd(uploader, native, converter, config, status);
        return false; // WordPress' "exceeds the maximum upload size" message is not shown.
      },
      null,
      PRIORITY,
    );
    up.bind('FileUploaded', (uploader, file, response) => {
      onFileUploaded(file, response);
      onUploaded();
    });
    // Uploads that failed or were cancelled: their posters are not needed any more.
    up.bind('UploadComplete', (uploader, files) => {
      for (const file of files || []) dropPoster(file.name);
    });
  };

  // Media Library grid and media modals: every wp.Uploader instance calls init() once it is ready.
  if (window.wp && wp.Uploader && !wp.Uploader.prototype.__converterStudioWrapped) {
    const original = wp.Uploader.prototype.init;
    wp.Uploader.prototype.init = function (...args) {
      original.apply(this, args);
      bind(this.uploader);
    };
    wp.Uploader.prototype.__converterStudioWrapped = true;
  }

  // Media → Add New: plupload-handlers builds its uploader from window.wpUploaderInit on DOM ready.
  if (typeof window.wpUploaderInit === 'object' && window.wpUploaderInit) {
    const settings = window.wpUploaderInit;
    const init = settings.init;
    if (typeof init === 'function') {
      settings.init = function (up) {
        init(up);
        bind(up);
      };
    } else {
      const postInit = init && init.PostInit;
      settings.init = Object.assign({}, init, {
        PostInit(up, ...args) {
          if (typeof postInit === 'function') postInit.call(this, up, ...args);
          bind(up);
        },
      });
    }
  }
}

/** The browser's File behind a plupload or mOxie file. */
function nativeOf(file) {
  if (typeof file.getNative === 'function') return file.getNative();
  if (typeof file.getSource === 'function') {
    const source = file.getSource();
    return source instanceof Blob ? source : null;
  }
  return file instanceof Blob ? file : null;
}

/**
 * WordPress 7.2+ converts HEIC in the browser itself on screens it isolates (Chromium, secure sites),
 * with the same decoders; there it keeps the HEIC photos, and this script takes only what an add-on's
 * converter takes (and makes the posters of videos).
 */
function coreTakesHeic() {
  return (
    window.crossOriginIsolated === true && typeof window._wpMediaUploadPipelineSettings === 'object'
  );
}

/**
 * Where the uploader lists its files, a row for a file being converted before it uploads, so the page does
 * not look as if nothing was picked: on Media → Add New a row in WordPress' own list (its markup and
 * progress bar), in the Media Library grid and the media modal a placeholder in the attachments being
 * uploaded (WordPress' own uploading tile). The converted file's own upload row takes its place.
 *
 * @returns {{ update: (percent: number) => void, remove: () => void }}
 */
function listRow(native, kind, text = '') {
  const list = document.getElementById('media-items');
  if (list) {
    const row = document.createElement('div');
    row.className = 'media-item cvs-converting';
    const progress = document.createElement('div');
    progress.className = 'progress';
    const percent = document.createElement('div');
    percent.className = 'percent';
    percent.textContent = kind === 'heic' ? '…' : '0%';
    const bar = document.createElement('div');
    bar.className = 'bar';
    bar.style.width = '0';
    progress.append(percent, bar);
    const name = document.createElement('div');
    name.className = 'filename original';
    const note = document.createElement('span');
    note.className = 'cvs-converting-note';
    note.textContent =
      kind === 'heic'
        ? __('Converting to JPEG in this browser before it uploads', 'converter-studio')
        : text || __('Converting in this browser before it uploads', 'converter-studio');
    name.append(`${native.name} `, note);
    // The order of WordPress' own rows: the name, then the progress bar.
    row.append(name, progress);
    list.append(row);
    return {
      update(value) {
        percent.textContent = `${value}%`;
        // WordPress' own rows draw the bar 200 pixels wide at 100%.
        bar.style.width = `${value * 2}px`;
      },
      remove: () => row.remove(),
    };
  }
  const model = window.wp && wp.media && wp.media.model;
  if (model && model.Attachment && wp.Uploader && wp.Uploader.queue) {
    // The tile shows the file's own kind (WordPress' icon for it).
    const [type, subtype = ''] =
      kind === 'heic' ? ['image', 'heic'] : (native.type || 'application/octet-stream').split('/');
    const placeholder = model.Attachment.create({
      uploading: true,
      date: new Date(),
      filename: native.name,
      menuOrder: 0,
      uploadedTo: (model.settings && model.settings.post && model.settings.post.id) || 0,
      type,
      subtype,
      percent: 0,
      loaded: 0,
      size: native.size,
    });
    wp.Uploader.queue.add(placeholder);
    return {
      update: (value) => placeholder.set({ percent: value }),
      // A model never saved: destroy() only takes it out of the uploads and the library.
      remove: () => placeholder.destroy(),
    };
  }
  return { update() {}, remove() {} };
}

/** Whether a converter another plugin registered runs now (its own settings). */
function enabled(converter, config) {
  try {
    return typeof converter.enabled !== 'function' || Boolean(converter.enabled(config));
  } catch {
    return false;
  }
}

/** Said once per page: an iPhone video uploads as it is; Converter Studio Pro would convert it. */
let toldAboutPro = false;

function onFilesAdded(up, files, config, status) {
  const settings = config.settings;
  for (const file of [...files]) {
    const native = nativeOf(file);
    if (!native || passThrough.has(keyOf(native))) continue;
    const heic =
      (HEIC.test(file.name) || /image\/hei[cf]/.test(file.type || '')) && !coreTakesHeic();
    const mov = MOV.test(file.name) || file.type === 'video/quicktime';
    const converter = !heic && converterFor(native);
    if ((heic && settings.autoHeic) || (converter && enabled(converter, config))) {
      files.splice(files.indexOf(file), 1);
      up.removeFile(file);
      convertThenAdd(up, native, heic ? 'heic' : converter, config, status);
    } else {
      if (mov && !converter && !toldAboutPro) {
        toldAboutPro = true;
        status.note(
          sprintf(
            /* translators: %s: file name. */
            __(
              '%s uploads as it is. Converter Studio Pro turns iPhone videos into MP4s that play in every browser, before they upload.',
              'converter-studio',
            ),
            native.name,
          ),
          config.proUrl,
          __('Get Converter Studio Pro', 'converter-studio'),
        );
      }
      if (VIDEO.test(file.name) && settings.autoPoster) preparePoster(native, file.name, config);
    }
  }
  // Undefined: the remaining files go on to WordPress' own handlers.
}

/**
 * Converts a file before it uploads: a HEIC photo here ('heic'), anything else with the converter another
 * plugin registered. The result goes back into the same uploader; on failure the original does.
 */
async function convertThenAdd(up, native, how, config, status) {
  const label = native.name;
  const heic = how === 'heic';
  const kind = heic ? 'heic' : how.kind || 'file';
  const item = status.add(
    heic
      ? sprintf(
          /* translators: %s: file name. */ __('Converting %s to JPEG…', 'converter-studio'),
          label,
        )
      : typeof how.label === 'function'
        ? how.label(label)
        : sprintf(
            /* translators: %s: file name. */ __('Converting %s…', 'converter-studio'),
            label,
          ),
  );
  const row = listRow(native, kind, heic ? '' : how.note);
  try {
    const media = await loadMedia(config.dist + 'media.js');
    const stem = native.name.replace(/\.[^.]+$/, '');
    let converted;
    if (heic) {
      const available = await caps();
      if (!available.heic) throw Object.assign(new Error(), { code: 'heic_unsupported' });
      const jpeg = await media.heicToJpeg(native, { max: 0, quality: 0.9 });
      converted = new File([jpeg.blob], `${stem}.jpg`, {
        type: 'image/jpeg',
        lastModified: native.lastModified,
      });
    } else {
      converted = await how.convert(native, {
        maxBytes: config.maxUpload,
        capabilities: caps,
        onProgress: (fraction) => {
          status.update(item, Math.round(fraction * 100));
          row.update(Math.round(fraction * 100));
        },
      });
      if (/^video\//.test(converted.type) && config.settings.autoPoster) {
        keepPoster(
          converted.name,
          media.posterFrom(converted).catch(() => null),
        );
      }
    }
    passThrough.add(keyOf(converted));
    row.remove();
    status.done(
      item,
      sprintf(
        /* translators: 1: original file name, 2: new file name. */ __(
          '%1$s → %2$s, uploading.',
          'converter-studio',
        ),
        label,
        converted.name,
      ),
    );
    up.addFile(converted);
  } catch (error) {
    // The original uploads as it is; the queue converts it later where a browser can.
    status.done(
      item,
      sprintf(
        /* translators: 1: file name, 2: reason. */
        __('%1$s uploads unconverted. %2$s', 'converter-studio'),
        label,
        messageFor(error.code, { maxUpload: config.maxUpload }),
      ),
      true,
    );
    passThrough.add(keyOf(native));
    row.remove();
    up.addFile(native);
  }
}

function preparePoster(native, name, config) {
  keepPoster(
    name,
    loadMedia(config.dist + 'media.js')
      .then((media) => media.posterFrom(native))
      .catch(() => null),
  );
}

/** Attachment ID from the upload response: JSON from the media modal, a bare ID from Add New. */
function attachmentId(response) {
  const text = (response && response.response) || '';
  try {
    const json = JSON.parse(text);
    if (json && json.data && json.data.id) return Number(json.data.id);
  } catch {
    // Not JSON.
  }
  const id = parseInt(text, 10);
  return Number.isFinite(id) && id > 0 ? id : 0;
}

async function onFileUploaded(file, response) {
  const entry = posters.get(file.name);
  if (!entry) return;
  dropPoster(file.name);
  const id = attachmentId(response);
  const jpeg = await entry.pending;
  if (!id || !jpeg) return;
  const stem = file.name.replace(/\.[^.]+$/, '');
  try {
    await completeJob(id, 'poster', { poster: [jpeg, `${stem}-poster.jpg`] });
  } catch {
    // The queue makes the poster later.
  }
}
