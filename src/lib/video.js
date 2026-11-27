import { ALL_FORMATS, BlobSource, CanvasSink, Input } from 'mediabunny';

/**
 * Poster frames of videos, with WebCodecs through Mediabunny (MPL-2.0). Decoding is the browser's own;
 * nothing is bundled for HEVC. (Converting videos is Converter Studio Pro's.)
 */

/** A conversion failure with one of the queue's reason codes. */
export class VideoError extends Error {
  constructor(code) {
    super(code);
    this.code = code;
  }
}

const even = (n) => Math.max(2, Math.round(n / 2) * 2);

/** Opens a video and checks this browser can decode it. The caller disposes of the input. */
async function open(blob) {
  const input = new Input({ source: new BlobSource(blob), formats: ALL_FORMATS });
  try {
    let video;
    try {
      video = await input.getPrimaryVideoTrack();
    } catch {
      throw new VideoError('video_decode');
    }
    if (!video) throw new VideoError('no_video');
    if (!(await video.canDecode())) {
      throw new VideoError(video.codec === 'hevc' ? 'hevc_unsupported' : 'video_decode');
    }
    return { input, video };
  } catch (error) {
    input.dispose();
    throw error;
  }
}

/**
 * A JPEG of the frame at about one second (or the middle of a shorter video), at most 1280 wide.
 *
 * @param {Blob} blob The video.
 * @returns {Promise<Blob>}
 */
export async function posterFrom(blob) {
  const { input, video } = await open(blob);
  try {
    const duration = await input.computeDuration();
    const start = await video.getFirstTimestamp();
    const width = Math.min(1280, video.displayWidth);
    const height = even((video.displayHeight * width) / video.displayWidth);
    const sink = new CanvasSink(video, { width: even(width), height, fit: 'fill' });
    const wrapped =
      (await sink.getCanvas(start + Math.min(1, duration / 2))) || (await sink.getCanvas(start));
    if (!wrapped) throw new VideoError('video_decode');
    const { canvas } = wrapped;
    const jpeg =
      'convertToBlob' in canvas
        ? await canvas.convertToBlob({ type: 'image/jpeg', quality: 0.85 })
        : await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));
    if (!jpeg || jpeg.type !== 'image/jpeg') throw new VideoError('encode');
    return jpeg;
  } finally {
    input.dispose();
  }
}
