import { encodeAvif, encodeJpeg, encodeWebp, optimisePng } from './lib/codecs.js';
import { withMetadata, withoutPngText } from './lib/metadata.js';

/**
 * The image worker (dist/image-worker.js): decode, scale and encode one image per message, off the
 * page's main thread. admin.js runs at most two of these and replaces each after 50 images so memory
 * stays flat over a long bulk run.
 *
 * Message: { id, op: 'convert', buffer, mime, to, quality, maxSide, wasm: { avif, webp } }
 * Reply:   { id, ok: true, buffer, width, height, scaled, type } or { id, ok: false, code, message }
 *
 * Message: { id, op: 'compress', buffer, mime, quality, strip, profile, gray, wasm: { jpeg, oxipng } }
 * Reply:   { id, ok: true, buffer, type } or { id, ok: false, code, message }
 */

const fail = (code, message) => Object.assign(new Error(message || code), { code });

async function decode(buffer, mime) {
  const blob = new Blob([buffer], { type: mime || '' });
  try {
    return await createImageBitmap(blob, {
      imageOrientation: 'from-image',
      premultiplyAlpha: 'none',
    });
  } catch {
    try {
      // Older engines reject the options; their default already applies EXIF orientation.
      return await createImageBitmap(blob);
    } catch (error) {
      throw fail('decode', String(error && error.message));
    }
  }
}

/** Pixels of a bitmap, through a canvas the bitmap's size (or a small one, to compare two decodes). */
function pixels(bitmap, width = bitmap.width, height = bitmap.height) {
  const canvas = new OffscreenCanvas(width, height);
  const ctx = canvas.getContext('2d');
  if (!ctx) throw fail('memory');
  ctx.drawImage(bitmap, 0, 0, width, height);
  return ctx.getImageData(0, 0, width, height);
}

/**
 * The pixels of a JPEG with a colour profile other than sRGB, as they are in the file (not converted to
 * sRGB), so the original's profile can go back on them. A browser that converts anyway would have the
 * colours shifted twice: when the two decodes come out the same, the file is left alone ('profile').
 */
async function rawPixels(blob) {
  let raw;
  let converted;
  try {
    raw = await createImageBitmap(blob, {
      imageOrientation: 'from-image',
      premultiplyAlpha: 'none',
      colorSpaceConversion: 'none',
    });
    converted = await createImageBitmap(blob, {
      imageOrientation: 'from-image',
      premultiplyAlpha: 'none',
    });
  } catch (error) {
    raw?.close();
    throw fail('decode', String(error && error.message));
  }
  try {
    const a = pixels(raw, 64, 64).data;
    const b = pixels(converted, 64, 64).data;
    let differs = false;
    for (let i = 0; i < a.length && !differs; i += 1) differs = Math.abs(a[i] - b[i]) > 2;
    if (!differs) throw fail('profile');
    return pixels(raw);
  } finally {
    raw.close();
    converted.close();
  }
}

/** A JPEG or PNG made smaller in its own format (see the message format above). */
async function compress({ buffer, mime, quality, strip, profile, gray, wasm }) {
  if (mime === 'image/png') {
    const out = await optimisePng(buffer, wasm.oxipng);
    const png = strip ? withoutPngText(out) : out;
    return { buffer: png.slice().buffer, type: mime };
  }
  if (profile === 'cmyk') throw fail('profile');
  const original = new Uint8Array(buffer);
  const blob = new Blob([original], { type: 'image/jpeg' });
  let image;
  if (profile === 'other') {
    image = await rawPixels(blob);
  } else {
    const bitmap = await decode(original.buffer, 'image/jpeg');
    try {
      image = pixels(bitmap);
    } finally {
      bitmap.close();
    }
  }
  const encoded = await encodeJpeg(image, quality, wasm.jpeg, gray);
  const out = withMetadata(encoded, original, { icc: profile !== 'none', camera: !strip });
  return { buffer: out.slice().buffer, type: mime };
}

async function canvasBlob(canvas, type, quality) {
  const blob = await canvas.convertToBlob({ type, quality });
  // Browsers that cannot write a format return PNG instead; that must not pass as the format.
  return blob.type === type ? blob.arrayBuffer() : null;
}

async function convert({ buffer, mime, to, quality, maxSide, wasm }) {
  const bitmap = await decode(buffer, mime);
  try {
    let { width, height } = bitmap;
    let scaled = false;
    if (maxSide > 0 && (width > maxSide || height > maxSide)) {
      const ratio = Math.min(maxSide / width, maxSide / height);
      width = Math.max(1, Math.round(width * ratio));
      height = Math.max(1, Math.round(height * ratio));
      scaled = true;
    }
    const canvas = new OffscreenCanvas(width, height);
    const ctx = canvas.getContext('2d');
    if (!ctx) throw fail('memory');
    if (to === 'image/jpeg') {
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, width, height);
    }
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(bitmap, 0, 0, width, height);
    bitmap.close();

    let out = null;
    if (to === 'image/avif') {
      out = await encodeAvif(ctx.getImageData(0, 0, width, height), quality, wasm.avif);
    } else if (to === 'image/webp') {
      out = await canvasBlob(canvas, to, quality / 100);
      if (!out) out = await encodeWebp(ctx.getImageData(0, 0, width, height), quality, wasm.webp);
    } else {
      out = await canvasBlob(canvas, to, quality / 100);
    }
    if (!out) throw fail('encode');
    canvas.width = 1;
    canvas.height = 1;
    return { buffer: out, width, height, scaled, type: to };
  } finally {
    bitmap.close();
  }
}

self.onmessage = async (event) => {
  const { id, op } = event.data;
  try {
    if (op === 'ping') {
      self.postMessage({ id, ok: true });
      return;
    }
    if (op === 'convert') {
      const result = await convert(event.data);
      self.postMessage({ id, ok: true, ...result }, [result.buffer]);
      return;
    }
    if (op === 'compress') {
      const result = await compress(event.data);
      self.postMessage({ id, ok: true, ...result }, [result.buffer]);
      return;
    }
    throw fail('other', `unknown op ${op}`);
  } catch (error) {
    const code =
      error && error.code ? error.code : error instanceof RangeError ? 'memory' : 'encode';
    self.postMessage({ id, ok: false, code, message: String((error && error.message) || error) });
  }
};
