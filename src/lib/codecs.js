import avifFactory from '@jsquash/avif/codec/enc/avif_enc.js';
import { defaultOptions as avifDefaults } from '@jsquash/avif/meta.js';
import mozjpegFactory from '@jsquash/jpeg/codec/enc/mozjpeg_enc.js';
import { defaultOptions as jpegDefaults } from '@jsquash/jpeg/meta.js';
import {
  initSync as initOxipng,
  optimise as oxipngOptimise,
} from '@jsquash/oxipng/codec/pkg/squoosh_oxipng.js';
import webpFactory from '@jsquash/webp/codec/enc/webp_enc.js';
import { defaultOptions as webpDefaults } from '@jsquash/webp/meta.js';

/**
 * The WebAssembly encoders, from jSquash (Apache-2.0; https://github.com/jamsinclair/jSquash), which
 * repackages Squoosh's libavif, libwebp, MozJPEG and OxiPNG builds. Only the single-thread builds ship: no
 * SharedArrayBuffer, no cross-origin isolation needed. The .wasm files are loaded from the plugin's own
 * dist folder and compiled here, so the encoders never fetch anything themselves.
 */

const modules = new Map();

/** A .wasm file from the plugin's dist folder, compiled. */
async function compile(url) {
  const response = await fetch(url, { credentials: 'same-origin' });
  if (!response.ok) throw Object.assign(new Error('wasm fetch'), { code: 'wasm_missing' });
  try {
    return await WebAssembly.compile(await response.arrayBuffer());
  } catch (error) {
    // A Content Security Policy without 'wasm-unsafe-eval' ends here.
    throw Object.assign(new Error(String(error && error.message)), { code: 'wasm_blocked' });
  }
}

/** A compiled-and-instantiated emscripten module, once per worker. */
function load(name, factory, url) {
  if (!modules.has(name)) {
    const ready = (async () => {
      const compiled = await compile(url);
      return factory({
        noInitialRun: true,
        instantiateWasm(imports, callback) {
          const instance = new WebAssembly.Instance(compiled, imports);
          callback(instance);
          return instance.exports;
        },
      });
    })();
    modules.set(name, ready);
    ready.catch(() => modules.delete(name));
  }
  return modules.get(name);
}

/**
 * RGBA pixels → AVIF (8-bit, 4:2:0).
 *
 * @param {ImageData} image Pixels.
 * @param {number} quality 0-100.
 * @param {string} wasmUrl URL of avif_enc.wasm.
 * @returns {Promise<ArrayBuffer>}
 */
export async function encodeAvif(image, quality, wasmUrl) {
  const module = await load('avif', avifFactory, wasmUrl);
  const options = { ...avifDefaults, quality, speed: 6 };
  const output = module.encode(
    new Uint8Array(image.data.buffer),
    image.width,
    image.height,
    options,
  );
  if (!output) throw Object.assign(new Error('avif'), { code: 'encode' });
  return output.buffer;
}

/**
 * RGBA pixels → WebP, for browsers whose canvas cannot write WebP (Safari).
 *
 * @param {ImageData} image Pixels.
 * @param {number} quality 0-100.
 * @param {string} wasmUrl URL of webp_enc.wasm.
 * @returns {Promise<ArrayBuffer>}
 */
export async function encodeWebp(image, quality, wasmUrl) {
  const module = await load('webp', webpFactory, wasmUrl);
  const output = module.encode(image.data, image.width, image.height, { ...webpDefaults, quality });
  if (!output) throw Object.assign(new Error('webp'), { code: 'encode' });
  return output.buffer;
}

/**
 * RGBA pixels → JPEG with MozJPEG (progressive, optimised Huffman tables, trellis quantisation, 4:2:0),
 * as Squoosh encodes it.
 *
 * @param {ImageData} image Pixels.
 * @param {number} quality 0-100.
 * @param {string} wasmUrl URL of mozjpeg_enc.wasm.
 * @param {boolean} gray Whether to write a grayscale JPEG (the original was one).
 * @returns {Promise<Uint8Array>}
 */
export async function encodeJpeg(image, quality, wasmUrl, gray = false) {
  const module = await load('jpeg', mozjpegFactory, wasmUrl);
  const output = module.encode(image.data, image.width, image.height, {
    ...jpegDefaults,
    quality,
    chroma_quality: quality,
    color_space: gray ? 1 : jpegDefaults.color_space,
  });
  if (!output) throw Object.assign(new Error('jpeg'), { code: 'encode' });
  return output;
}

let oxipng = null;

/**
 * A PNG file → the same pixels in fewer bytes (OxiPNG level 2: filters and zlib settings tried, the
 * colour type and bit depth reduced where nothing is lost). Ancillary chunks (colour profile, text) stay.
 *
 * @param {ArrayBuffer} png The file.
 * @param {string} wasmUrl URL of squoosh_oxipng_bg.wasm.
 * @returns {Promise<Uint8Array>}
 */
export async function optimisePng(png, wasmUrl) {
  if (!oxipng) {
    oxipng = compile(wasmUrl).then((compiled) => initOxipng(compiled));
    oxipng.catch(() => {
      oxipng = null;
    });
  }
  await oxipng;
  try {
    return oxipngOptimise(new Uint8Array(png), 2, false, false);
  } catch (error) {
    throw Object.assign(new Error(String(error && error.message)), { code: 'encode' });
  }
}
