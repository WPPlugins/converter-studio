import { canDecodeHevc, decodeHeic } from './lib/heic.js';
import { posterFrom } from './lib/video.js';

/**
 * The media engine (dist/media.js): HEIC photos and videos, on the page's main thread because WebCodecs'
 * decoders and encoders live there. admin.js loads it the first time a HEIC photo or a video comes.
 */

/**
 * A HEIC photo → JPEG, scaled down to fit `max` pixels (0: full size).
 *
 * @param {Blob} blob HEIC file.
 * @param {{max?: number, quality?: number}} options
 * @returns {Promise<{blob: Blob, width: number, height: number, scaled: boolean}>}
 */
async function heicToJpeg(blob, { max = 0, quality = 0.9 } = {}) {
  const source = await decodeHeic(blob);
  try {
    let { width, height } = source;
    let scaled = false;
    if (max > 0 && (width > max || height > max)) {
      const ratio = Math.min(max / width, max / height);
      width = Math.max(1, Math.round(width * ratio));
      height = Math.max(1, Math.round(height * ratio));
      scaled = true;
    }
    const canvas = new OffscreenCanvas(width, height);
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingQuality = 'high';
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, width, height);
    ctx.drawImage(source, 0, 0, width, height);
    const jpeg = await canvas.convertToBlob({ type: 'image/jpeg', quality });
    if (jpeg.type !== 'image/jpeg') throw Object.assign(new Error('encode'), { code: 'encode' });
    return { blob: jpeg, width, height, scaled };
  } finally {
    if ('close' in source) source.close();
  }
}

window.converterStudioMedia = { heicToJpeg, posterFrom, canDecodeHevc };
