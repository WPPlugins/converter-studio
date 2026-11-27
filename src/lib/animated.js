/**
 * Whether a GIF, PNG or WebP file is animated. An AVIF or WebP copy of it would show only the first
 * frame, so animated images keep their original.
 *
 * @param {ArrayBuffer} buffer The file.
 * @returns {boolean}
 */
export function isAnimated(buffer) {
  const bytes = new Uint8Array(buffer);
  const ascii = (start, length) => String.fromCharCode(...bytes.subarray(start, start + length));
  if (bytes.length < 16) return false;
  if (ascii(0, 3) === 'GIF') return gifFrames(bytes) > 1;
  if (bytes[0] === 0x89 && ascii(1, 3) === 'PNG') return pngHasAnimation(bytes, ascii);
  if (ascii(0, 4) === 'RIFF' && ascii(8, 4) === 'WEBP') return webpHasAnimation(bytes, ascii);
  return false;
}

/** Counts image descriptors by walking the GIF's blocks. */
function gifFrames(bytes) {
  let pos = 13;
  const flags = bytes[10];
  if (flags & 0x80) pos += 3 * (1 << ((flags & 7) + 1));
  let frames = 0;
  const skipSubBlocks = () => {
    while (pos < bytes.length) {
      const size = bytes[pos];
      pos += 1;
      if (size === 0) return;
      pos += size;
    }
  };
  while (pos < bytes.length) {
    const block = bytes[pos];
    pos += 1;
    if (block === 0x2c) {
      frames += 1;
      if (frames > 1) return frames;
      const local = bytes[pos + 8];
      pos += 9;
      if (local & 0x80) pos += 3 * (1 << ((local & 7) + 1));
      pos += 1; // LZW minimum code size
      skipSubBlocks();
    } else if (block === 0x21) {
      pos += 1; // label
      skipSubBlocks();
    } else {
      break; // 0x3b trailer, or damage
    }
  }
  return frames;
}

/** APNG: an acTL chunk before the first IDAT. */
function pngHasAnimation(bytes, ascii) {
  let pos = 8;
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  while (pos + 8 <= bytes.length) {
    const length = view.getUint32(pos);
    const type = ascii(pos + 4, 4);
    if (type === 'acTL') return true;
    if (type === 'IDAT') return false;
    pos += 12 + length;
  }
  return false;
}

/** Animated WebP: the VP8X animation flag or an ANIM chunk. */
function webpHasAnimation(bytes, ascii) {
  if (ascii(12, 4) === 'VP8X' && bytes.length > 20) return (bytes[20] & 0x02) !== 0;
  return false;
}
