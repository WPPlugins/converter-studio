import { browser } from './engine.js';
import { extraMessage } from './extensions.js';

const { __ } = wp.i18n;

/** "Use this browser instead" advice for HEIC photos and HEVC video. */
export function hevcAdvice() {
  const { family, os } = browser();
  if (os === 'linux') {
    return __(
      'Linux browsers cannot decode it. Use Chrome, Edge or Safari on Windows or Mac.',
      'converter-studio',
    );
  }
  if (family === 'firefox') {
    return __('Firefox cannot decode it. Use Chrome, Edge or Safari.', 'converter-studio');
  }
  if (os === 'windows') {
    return __(
      'Windows needs the HEVC Video Extensions from the Microsoft Store for Chrome and Edge to decode it.',
      'converter-studio',
    );
  }
  return __('Use Chrome, Edge or Safari on Windows or Mac.', 'converter-studio');
}

/**
 * A sentence for a reason code from the queue or the engine.
 *
 * @param {string} code Reason code.
 * @param {{maxUpload?: number}} context
 * @returns {string}
 */
export function messageFor(code, context = {}) {
  switch (code) {
    case 'fetch':
      return __(
        'The file could not be downloaded from your site. Files kept on another domain (a CDN or cloud storage) cannot be converted in the browser.',
        'converter-studio',
      );
    case 'decode':
      return __('This browser could not read the image.', 'converter-studio');
    case 'encode':
      return __('The encoder failed on this file.', 'converter-studio');
    case 'heic_unsupported':
      return `${__('This browser can’t decode HEIC photos.', 'converter-studio')} ${hevcAdvice()}`;
    case 'hevc_unsupported':
      return `${__('This browser can’t decode HEVC video.', 'converter-studio')} ${hevcAdvice()}`;
    case 'video_decode':
      return __('This browser could not decode the video.', 'converter-studio');
    case 'no_video':
      return __('The file has no video track.', 'converter-studio');
    case 'upload':
      return __('The result could not be saved on your site.', 'converter-studio');
    case 'memory':
      return __(
        'The converter ran out of memory on this file. Retry with another engine (the desktop app has the most room).',
        'converter-studio',
      );
    case 'missing':
      return __('The file is missing from the uploads folder.', 'converter-studio');
    case 'timeout':
      return __(
        'The conversion took too long and stopped. Retry, or use a faster engine for this file (the desktop app).',
        'converter-studio',
      );
    case 'desktop_limit':
      return __(
        'This file is larger than the desktop app converts for free (500 MB per file, plus a few larger files each month). A converter.studio plan removes the limit.',
        'converter-studio',
      );
    case 'office_missing':
      return __(
        'The desktop app needs LibreOffice to make PDFs. Install it from the app (it offers to), then click Retry.',
        'converter-studio',
      );
    case 'office_convert':
      return __('LibreOffice could not convert this document.', 'converter-studio');
    case 'server_too_long':
      return __(
        'Too long to convert on this server within one request. The browser or the desktop app converts it.',
        'converter-studio',
      );
    case 'needs_desktop':
      return __(
        'Needs the desktop app: browsers and web servers cannot make PDFs from Office documents.',
        'converter-studio',
      );
    case 'attempts':
      return __(
        'Tried three times without a result: each time the page was closed or the browser stopped. Retry with this page open.',
        'converter-studio',
      );
    case 'worker_blocked':
      return __(
        "This page could not start the converter. Your site’s Content Security Policy may block web workers: allow worker-src 'self' blob: in wp-admin.",
        'converter-studio',
      );
    case 'wasm_blocked':
      return __(
        "Your site’s Content Security Policy blocks WebAssembly, which the AVIF and WebP encoders need: add 'wasm-unsafe-eval' to script-src in wp-admin.",
        'converter-studio',
      );
    case 'wasm_missing':
      return __(
        'The encoder files could not be loaded from the plugin folder. Reinstall the plugin.',
        'converter-studio',
      );
    case 'low_memory':
      return __(
        'This device has too little memory to convert images in the browser. Use a computer with more memory.',
        'converter-studio',
      );
    case 'unsupported_browser':
      return __(
        'This browser is too old to convert images. Use a current version of Chrome, Edge, Firefox or Safari.',
        'converter-studio',
      );
    default:
      // Reasons an add-on's tasks report, with the texts it registered.
      return extraMessage(code, context) || __('Something went wrong.', 'converter-studio');
  }
}

/** Bytes in KB, MB or GB, the way WordPress' size_format() writes them. */
export function formatBytes(bytes) {
  const units = ['B', 'KB', 'MB', 'GB', 'TB'];
  let value = Math.max(0, bytes);
  let unit = 0;
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024;
    unit += 1;
  }
  const digits = unit === 0 || value >= 100 ? 0 : 1;
  return `${value.toFixed(digits)} ${units[unit]}`;
}
