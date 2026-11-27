import { isAnimated } from './animated.js';
import { completeJob } from './api.js';
import { EngineError, loadMedia } from './engine.js';

/**
 * The browser side of each queued task: download the original from the site, convert it here, upload the
 * result. Each function resolves when the server has stored the result, or throws an EngineError. When
 * the runner gives up on a task (ctx.signal), nothing more is uploaded for it.
 */

const JPEG_QUALITY = 82; // WordPress' own default for JPEG.

async function download(url, signal) {
  let response;
  try {
    response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal });
  } catch {
    throw new EngineError(signal && signal.aborted ? 'timeout' : 'fetch');
  }
  if (!response.ok) throw new EngineError(response.status === 404 ? 'missing' : 'fetch');
  return response;
}

/** Sends a result with this page's claim token (the server keeps only the result of the current take). */
async function upload(job, parts, signal) {
  if (signal && signal.aborted) throw new EngineError('timeout');
  try {
    return await completeJob(job.id, job.task, { ...parts, claim: job.claim || '' });
  } catch (error) {
    throw new EngineError('upload', error && error.message);
  }
}

const baseName = (title, fallback) =>
  (title || fallback || 'file').replace(/[\\/:*?"<>|]+/g, '-').slice(0, 80);

/**
 * How many copies go in one request. PHP drops every file past max_file_uploads (20 by default) without
 * an error, so batches stay under it.
 */
const batchSize = (config) => Math.max(1, Math.min(10, (config.maxFiles || 20) - 1));

/** AVIF or WebP copies of every file of an image that has none yet. */
async function modern(job, ctx) {
  const extension = job.format === 'image/webp' ? 'webp' : 'avif';
  // An animated original keeps its animation: no still copies.
  if (['image/gif', 'image/png', 'image/webp'].includes(job.mime)) {
    const full = await (await download(job.url, ctx.signal)).arrayBuffer();
    if (isAnimated(full)) {
      await upload(job, { manifest: JSON.stringify({ animated: true }) }, ctx.signal);
      return { animated: true };
    }
  }
  const made = []; // [key, blob]
  const skipped = {};
  let saved = 0;
  await Promise.all(
    job.files.map(async (file) => {
      const response = await download(file.url, ctx.signal);
      const mime = response.headers.get('content-type') || job.mime;
      const buffer = await response.arrayBuffer();
      const original = buffer.byteLength;
      let result;
      try {
        result = await ctx.pool.convert(buffer, { mime, to: job.format, quality: job.quality });
      } catch (error) {
        if (error.code === 'decode' || error.code === 'encode') {
          skipped[file.key] = error.code;
          return;
        }
        throw error;
      }
      ctx.onImage?.();
      if (result.buffer.byteLength >= original) {
        skipped[file.key] = 'larger';
        return;
      }
      made.push([file.key, new Blob([result.buffer], { type: job.format })]);
      saved += original - result.buffer.byteLength;
    }),
  );
  // Every file failing points at the browser or the image, not at single sizes: report it as a failure.
  const errors = Object.values(skipped).filter((reason) => reason !== 'larger');
  if (!made.length && errors.length === job.files.length) {
    throw new EngineError(errors[0]);
  }
  // Batches under max_file_uploads; the last one (with the skipped sizes) ends the task.
  const size = batchSize(ctx.config);
  const batches = [];
  for (let i = 0; i < made.length; i += size) batches.push(made.slice(i, i + size));
  if (!batches.length) batches.push([]);
  for (const [index, batch] of batches.entries()) {
    const last = index === batches.length - 1;
    const parts = {};
    const files = {};
    batch.forEach(([key, blob], n) => {
      files[key] = `f${n}`;
      parts[`f${n}`] = [blob, `${key}.${extension}`];
    });
    await upload(
      job,
      {
        ...parts,
        manifest: JSON.stringify({ format: job.format, files, skipped: last ? skipped : {} }),
        partial: last ? '0' : '1',
      },
      ctx.signal,
    );
  }
  return { saved };
}

/**
 * The image's JPEG and PNG files made smaller in their own format: JPEGs with MozJPEG at the job's
 * quality, PNGs with OxiPNG (no loss). What is not at least 5% smaller is left as it is (the server checks
 * that again); JPEGs with a colour profile this browser cannot keep are left alone too.
 */
async function compress(job, ctx) {
  const made = []; // [key, blob, mime]
  const skipped = {};
  let saved = 0;
  await Promise.all(
    job.files.map(async (file) => {
      const buffer = await (await download(file.url, ctx.signal)).arrayBuffer();
      const original = buffer.byteLength;
      let result;
      try {
        result = await ctx.pool.compress(buffer, {
          mime: file.mime,
          quality: job.quality,
          strip: Boolean(job.strip),
          profile: file.profile || 'none',
          gray: Boolean(file.gray),
        });
      } catch (error) {
        if (['decode', 'encode', 'profile'].includes(error.code)) {
          skipped[file.key] = error.code;
          return;
        }
        throw error;
      }
      ctx.onImage?.();
      if (result.buffer.byteLength > Math.floor(original * 0.95)) {
        skipped[file.key] = 'larger';
        return;
      }
      made.push([file.key, new Blob([result.buffer], { type: file.mime })]);
      saved += original - result.buffer.byteLength;
    }),
  );
  const errors = Object.values(skipped).filter(
    (reason) => reason === 'decode' || reason === 'encode',
  );
  if (!made.length && errors.length === job.files.length) {
    throw new EngineError(errors[0]);
  }
  const size = batchSize(ctx.config);
  const batches = [];
  for (let i = 0; i < made.length; i += size) batches.push(made.slice(i, i + size));
  if (!batches.length) batches.push([]);
  for (const [index, batch] of batches.entries()) {
    const last = index === batches.length - 1;
    const parts = {};
    const files = {};
    batch.forEach(([key, blob], n) => {
      files[key] = `f${n}`;
      parts[`f${n}`] = [blob, key];
    });
    await upload(
      job,
      {
        ...parts,
        manifest: JSON.stringify({ files, skipped: last ? skipped : {} }),
        partial: last ? '0' : '1',
      },
      ctx.signal,
    );
  }
  return { saved };
}

/** HEIC → JPEG, scaled to the big-image threshold like WordPress does. */
async function heic(job, ctx) {
  const media = await loadMedia(ctx.config.dist + 'media.js');
  const blob = await (await download(job.url, ctx.signal)).blob();
  let jpeg;
  try {
    jpeg = await media.heicToJpeg(blob, { max: job.max || 0, quality: 0.9 });
  } catch (error) {
    throw new EngineError(error.code || 'decode', error.message);
  }
  ctx.onImage?.();
  await upload(
    job,
    { image: [jpeg.blob, `${baseName(job.title, 'photo')}.jpg`], scaled: jpeg.scaled ? '1' : '0' },
    ctx.signal,
  );
  return {};
}

/** An oversized original → the same format at the big-image threshold (animated ones are left alone). */
async function resize(job, ctx) {
  const buffer = await (await download(job.url, ctx.signal)).arrayBuffer();
  if (isAnimated(buffer)) {
    await upload(job, { animated: '1' }, ctx.signal);
    return {};
  }
  const result = await ctx.pool.convert(buffer, {
    mime: job.mime,
    to: job.mime,
    quality: job.mime === 'image/png' ? 100 : JPEG_QUALITY,
    maxSide: job.max,
  });
  ctx.onImage?.();
  const extension = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' }[job.mime];
  await upload(
    job,
    { image: [new Blob([result.buffer], { type: job.mime }), `resized.${extension}`] },
    ctx.signal,
  );
  return {};
}

/** A poster frame for a video that has none. */
async function poster(job, ctx) {
  const media = await loadMedia(ctx.config.dist + 'media.js');
  const blob = await (await download(job.url, ctx.signal)).blob();
  let jpeg;
  try {
    jpeg = await media.posterFrom(blob);
  } catch (error) {
    throw new EngineError(error.code || 'video_decode', error.message);
  }
  return upload(job, { poster: [jpeg, `${baseName(job.title, 'video')}-poster.jpg`] }, ctx.signal);
}

export const TASKS = { modern, heic, resize, compress, poster };

/** What tasks other plugins add get to work with (ctx.api): the same download, upload and engines. */
export const taskApi = { download, upload, baseName, loadMedia, EngineError };
