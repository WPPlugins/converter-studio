/**
 * The metadata of JPEG and PNG files, for compressing them in the browser: a JPEG encoded again gets
 * back the colour profile of its original (and, unless camera data is removed, its EXIF, XMP, IPTC and
 * comments, the EXIF orientation set to upright since the pixels already are); a PNG loses its text and
 * EXIF chunks when camera data is removed.
 */

const SOI = [0xff, 0xd8];

/** A JPEG's segments before its image data: { marker, start, end } (start at the 0xFF). */
export function jpegSegments(bytes) {
  const out = [];
  if (bytes[0] !== SOI[0] || bytes[1] !== SOI[1]) return out;
  let pos = 2;
  while (pos + 4 <= bytes.length) {
    if (bytes[pos] !== 0xff) break;
    const marker = bytes[pos + 1];
    if (marker === 0xff) {
      pos += 1;
      continue;
    }
    if (marker === 0xda || marker === 0xd9) break;
    if (marker === 0x01 || (marker >= 0xd0 && marker <= 0xd8)) {
      pos += 2;
      continue;
    }
    const length = (bytes[pos + 2] << 8) | bytes[pos + 3];
    if (length < 2 || pos + 2 + length > bytes.length) break;
    out.push({ marker, start: pos, end: pos + 2 + length });
    pos += 2 + length;
  }
  return out;
}

function startsWith(bytes, at, text) {
  for (let i = 0; i < text.length; i += 1) {
    if (bytes[at + i] !== text.charCodeAt(i)) return false;
  }
  return true;
}

/** What a segment holds: jfif, exif, xmp, icc, iptc, comment or other. */
export function segmentKind(bytes, segment) {
  const data = segment.start + 4;
  switch (segment.marker) {
    case 0xe0:
      return startsWith(bytes, data, 'JFIF\0') ? 'jfif' : 'other';
    case 0xe1:
      if (startsWith(bytes, data, 'Exif\0\0')) return 'exif';
      return startsWith(bytes, data, 'http://ns.adobe.com/') ? 'xmp' : 'other';
    case 0xe2:
      return startsWith(bytes, data, 'ICC_PROFILE\0') ? 'icc' : 'other';
    case 0xed:
      return 'iptc';
    case 0xfe:
      return 'comment';
    default:
      return 'other';
  }
}

/** An EXIF segment (a copy) whose orientation tag says upright. */
export function uprightExif(segment) {
  const out = segment.slice();
  const tiff = 4 + 6;
  if (out.length < tiff + 8) return out;
  const little = out[tiff] === 0x49 && out[tiff + 1] === 0x49;
  const view = new DataView(out.buffer, out.byteOffset, out.byteLength);
  const ifd = tiff + view.getUint32(tiff + 4, little);
  if (ifd + 2 > out.length) return out;
  const count = view.getUint16(ifd, little);
  for (let i = 0; i < count; i += 1) {
    const entry = ifd + 2 + 12 * i;
    if (entry + 12 > out.length) break;
    if (view.getUint16(entry, little) === 0x0112) {
      view.setUint16(entry + 8, 1, little);
      break;
    }
  }
  return out;
}

/**
 * The encoder's JPEG with the original's segments put back: the colour profile when `icc`, the camera
 * data (EXIF, XMP, IPTC, comments) when `camera`. They go right after the encoder's JFIF header.
 *
 * @param {Uint8Array} encoded The new JPEG.
 * @param {Uint8Array} original The original JPEG.
 * @param {{icc: boolean, camera: boolean}} keep
 * @returns {Uint8Array}
 */
export function withMetadata(encoded, original, keep) {
  const kept = [];
  for (const segment of jpegSegments(original)) {
    const kind = segmentKind(original, segment);
    const bytes = original.subarray(segment.start, segment.end);
    if (kind === 'icc' && keep.icc) kept.push(bytes);
    else if (kind === 'exif' && keep.camera) kept.push(uprightExif(bytes));
    else if (['xmp', 'iptc', 'comment'].includes(kind) && keep.camera) kept.push(bytes);
  }
  if (!kept.length) return encoded;
  const own = jpegSegments(encoded);
  const at = own.length && segmentKind(encoded, own[0]) === 'jfif' ? own[0].end : 2;
  const size = kept.reduce((sum, bytes) => sum + bytes.length, 0);
  const out = new Uint8Array(encoded.length + size);
  out.set(encoded.subarray(0, at), 0);
  let pos = at;
  for (const bytes of kept) {
    out.set(bytes, pos);
    pos += bytes.length;
  }
  out.set(encoded.subarray(at), pos);
  return out;
}

/** PNG chunks that carry camera data or text, dropped when camera data is removed. */
const CAMERA_CHUNKS = new Set(['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME']);

/**
 * A PNG without its text and EXIF chunks (the pixels, palette and colour profile stay).
 *
 * @param {Uint8Array} png
 * @returns {Uint8Array}
 */
export function withoutPngText(png) {
  if (png.length < 8) return png;
  const view = new DataView(png.buffer, png.byteOffset, png.byteLength);
  const parts = [png.subarray(0, 8)];
  let dropped = false;
  let pos = 8;
  while (pos + 12 <= png.length) {
    const length = view.getUint32(pos);
    const end = pos + 12 + length;
    if (end > png.length) return png;
    const type = String.fromCharCode(png[pos + 4], png[pos + 5], png[pos + 6], png[pos + 7]);
    if (CAMERA_CHUNKS.has(type)) dropped = true;
    else parts.push(png.subarray(pos, end));
    pos = end;
    if (type === 'IEND') break;
  }
  if (!dropped) return png;
  const out = new Uint8Array(parts.reduce((sum, part) => sum + part.length, 0));
  let at = 0;
  for (const part of parts) {
    out.set(part, at);
    at += part.length;
  }
  return out;
}
