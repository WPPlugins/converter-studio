/**
 * HEIC photos → pixels, with the browser's own decoders only. No HEVC decoder ships with the plugin.
 *
 * 1. createImageBitmap / ImageDecoder: Safari reads HEIC itself.
 * 2. Chrome and Edge on Mac and Windows: the HEIC container is parsed here and its HEVC tiles go to
 *    WebCodecs' VideoDecoder, which uses the operating system's decoder.
 *
 * Adapted from WordPress (Gutenberg) packages/upload-media: heic-parser.ts and canvas-utils.ts,
 * GPL-2.0-or-later, https://github.com/WordPress/gutenberg/tree/trunk/packages/upload-media
 * Changes: plain JavaScript, a size limit for the output, an error code instead of a message.
 */

/** Thrown when this browser has no way to decode the photo. */
export class HeicUnsupportedError extends Error {
  constructor() {
    super('heic_unsupported');
    this.code = 'heic_unsupported';
  }
}

class Reader {
  constructor(buffer, offset = 0) {
    this.buffer = buffer;
    this.view = new DataView(buffer);
    this.pos = offset;
  }
  u8() {
    const v = this.view.getUint8(this.pos);
    this.pos += 1;
    return v;
  }
  u16() {
    const v = this.view.getUint16(this.pos);
    this.pos += 2;
    return v;
  }
  u32() {
    const v = this.view.getUint32(this.pos);
    this.pos += 4;
    return v;
  }
  u64() {
    const hi = this.view.getUint32(this.pos);
    const lo = this.view.getUint32(this.pos + 4);
    this.pos += 8;
    return hi * 4294967296 + lo;
  }
  uN(size) {
    if (size === 0) return 0;
    if (size === 4) return this.u32();
    if (size === 8) return this.u64();
    throw new Error(`Unsupported uint size: ${size}`);
  }
  str(len) {
    let s = '';
    for (let i = 0; i < len; i++) s += String.fromCharCode(this.view.getUint8(this.pos + i));
    this.pos += len;
    return s;
  }
  bytes(len) {
    const b = new Uint8Array(this.buffer, this.pos, len);
    this.pos += len;
    return new Uint8Array(b);
  }
}

function readBox(r) {
  if (r.pos + 8 > r.view.byteLength) return null;
  const offset = r.pos;
  let size = r.u32();
  const type = r.str(4);
  let headerSize = 8;
  if (size === 1) {
    size = r.u64();
    headerSize = 16;
  } else if (size === 0) {
    size = r.view.byteLength - offset;
  }
  return { type, offset, size, headerSize };
}

function findBoxes(r, start, end) {
  const boxes = [];
  r.pos = start;
  while (r.pos < end) {
    const box = readBox(r);
    if (!box || box.size < 8) break;
    boxes.push(box);
    r.pos = box.offset + box.size;
  }
  return boxes;
}

function findBox(r, start, end, type) {
  r.pos = start;
  while (r.pos < end) {
    const box = readBox(r);
    if (!box || box.size < 8) break;
    if (box.type === type) return box;
    r.pos = box.offset + box.size;
  }
  return undefined;
}

function parsePitm(r, box) {
  r.pos = box.offset + box.headerSize;
  const version = r.u8();
  r.pos += 3;
  return version === 0 ? r.u16() : r.u32();
}

function parseIloc(r, box) {
  r.pos = box.offset + box.headerSize;
  const version = r.u8();
  r.pos += 3;
  const byte1 = r.u8();
  const offsetSize = (byte1 >> 4) & 15;
  const lengthSize = byte1 & 15;
  const byte2 = r.u8();
  const baseOffsetSize = (byte2 >> 4) & 15;
  const indexSize = version >= 1 ? byte2 & 15 : 0;
  const itemCount = version < 2 ? r.u16() : r.u32();
  const items = new Map();
  for (let i = 0; i < itemCount; i++) {
    const itemId = version < 2 ? r.u16() : r.u32();
    let constructionMethod = 0;
    if (version === 1 || version === 2) constructionMethod = r.u16() & 15;
    r.u16();
    const baseOffset = r.uN(baseOffsetSize);
    const extentCount = r.u16();
    const extents = [];
    for (let j = 0; j < extentCount; j++) {
      if (version >= 1) r.uN(indexSize);
      const extOffset = r.uN(offsetSize);
      const extLength = r.uN(lengthSize);
      extents.push({ offset: baseOffset + extOffset, length: extLength });
    }
    items.set(itemId, { constructionMethod, extents });
  }
  return items;
}

function parseIpma(r, box) {
  r.pos = box.offset + box.headerSize;
  const vf = r.u32();
  const version = vf >>> 24;
  const largeIndex = (vf & 1) !== 0;
  const entryCount = r.u32();
  const associations = new Map();
  for (let i = 0; i < entryCount; i++) {
    const itemId = version < 1 ? r.u16() : r.u32();
    const assocCount = r.u8();
    const indices = [];
    for (let j = 0; j < assocCount; j++) {
      indices.push(largeIndex ? r.u16() & 32767 : r.u8() & 127);
    }
    associations.set(itemId, indices);
  }
  return associations;
}

function parseIspe(r, box) {
  r.pos = box.offset + box.headerSize + 4;
  return { width: r.u32(), height: r.u32() };
}

function parseIrot(r, box) {
  r.pos = box.offset + box.headerSize;
  return (r.u8() & 3) * 90;
}

function parseIinf(r, box) {
  r.pos = box.offset + box.headerSize;
  const version = r.u8();
  r.pos += 3;
  const entryCount = version === 0 ? r.u16() : r.u32();
  const itemTypes = new Map();
  const infeBoxes = findBoxes(r, r.pos, box.offset + box.size);
  for (let i = 0; i < Math.min(entryCount, infeBoxes.length); i++) {
    const infe = infeBoxes[i];
    if (infe.type !== 'infe') continue;
    r.pos = infe.offset + infe.headerSize;
    const infeVersion = r.u8();
    r.pos += 3;
    if (infeVersion >= 2) {
      const itemId = infeVersion === 2 ? r.u16() : r.u32();
      r.u16();
      itemTypes.set(itemId, r.str(4));
    }
  }
  return itemTypes;
}

function parseIref(r, box, refType) {
  r.pos = box.offset + box.headerSize;
  const version = r.u8();
  r.pos += 3;
  const refs = new Map();
  const boxEnd = box.offset + box.size;
  while (r.pos < boxEnd) {
    const refBox = readBox(r);
    if (!refBox || refBox.size < 8) break;
    r.pos = refBox.offset + refBox.headerSize;
    const fromId = version === 0 ? r.u16() : r.u32();
    const refCount = r.u16();
    const toIds = [];
    for (let i = 0; i < refCount; i++) toIds.push(version === 0 ? r.u16() : r.u32());
    if (refBox.type === refType) refs.set(fromId, toIds);
    r.pos = refBox.offset + refBox.size;
  }
  return refs;
}

function reverseBits32(n) {
  n = ((n >>> 1) & 1431655765) | ((n & 1431655765) << 1);
  n = ((n >>> 2) & 858993459) | ((n & 858993459) << 2);
  n = ((n >>> 4) & 252645135) | ((n & 252645135) << 4);
  n = ((n >>> 8) & 16711935) | ((n & 16711935) << 8);
  n = (n >>> 16) | (n << 16);
  return n >>> 0;
}

/** The WebCodecs codec string (hvc1.…) from an HEVCDecoderConfigurationRecord. */
function buildCodecString(r, recordOffset) {
  r.pos = recordOffset;
  r.u8();
  const byte1 = r.u8();
  const profileSpace = (byte1 >> 6) & 3;
  const tierFlag = (byte1 >> 5) & 1;
  const profileIdc = byte1 & 31;
  const compatFlags = r.u32();
  const constraintBytes = r.bytes(6);
  const levelIdc = r.u8();
  const spacePrefix = profileSpace > 0 ? String.fromCharCode(64 + profileSpace) : '';
  const compatHex = reverseBits32(compatFlags).toString(16).toUpperCase();
  let lastNonZero = -1;
  for (let i = 5; i >= 0; i--) {
    if (constraintBytes[i] !== 0) {
      lastNonZero = i;
      break;
    }
  }
  let constraints = '';
  if (lastNonZero >= 0) {
    const parts = [];
    for (let i = 0; i <= lastNonZero; i++)
      parts.push(constraintBytes[i].toString(16).toUpperCase());
    constraints = '.' + parts.join('.');
  }
  return `hvc1.${spacePrefix}${profileIdc}.${compatHex}.${tierFlag ? 'H' : 'L'}${levelIdc}${constraints}`;
}

function readItemData(buffer, loc, idatOffset) {
  const base = loc.constructionMethod === 1 ? idatOffset : 0;
  for (const ext of loc.extents) {
    if (base + ext.offset + ext.length > buffer.byteLength) {
      throw new Error('HEIC item data extends past the end of the file');
    }
  }
  if (loc.extents.length === 1) {
    const start = base + loc.extents[0].offset;
    return new Uint8Array(buffer.slice(start, start + loc.extents[0].length));
  }
  const total = loc.extents.reduce((sum, ext) => sum + ext.length, 0);
  const data = new Uint8Array(total);
  let pos = 0;
  for (const ext of loc.extents) {
    const start = base + ext.offset;
    data.set(new Uint8Array(buffer.slice(start, start + ext.length)), pos);
    pos += ext.length;
  }
  return data;
}

function findHvcProperties(propIndices, properties) {
  let hvcCBox;
  let ispeBox;
  let irotBox;
  for (const idx of propIndices) {
    if (idx < 1 || idx > properties.length) continue;
    const prop = properties[idx - 1];
    if (prop.type === 'hvcC' && !hvcCBox) hvcCBox = prop;
    if (prop.type === 'ispe' && !ispeBox) ispeBox = prop;
    if (prop.type === 'irot' && !irotBox) irotBox = prop;
  }
  if (!hvcCBox) throw new Error('No HEVC configuration (hvcC) found');
  if (!ispeBox) throw new Error('No image dimensions (ispe) found');
  return { hvcCBox, ispeBox, irotBox };
}

function configOf(r, buffer, hvcCBox) {
  const start = hvcCBox.offset + hvcCBox.headerSize;
  return {
    description: new Uint8Array(buffer.slice(start, start + hvcCBox.size - hvcCBox.headerSize)),
    codecString: buildCodecString(r, start),
  };
}

/** The primary image of a HEIC file: codec, tiles and how to place and turn them. */
export function parseHeic(buffer) {
  const r = new Reader(buffer);
  const metaBox = findBox(r, 0, buffer.byteLength, 'meta');
  if (!metaBox) throw new Error('No meta box found in HEIC file');
  const children = findBoxes(
    r,
    metaBox.offset + metaBox.headerSize + 4,
    metaBox.offset + metaBox.size,
  );
  const box = (type) => children.find((b) => b.type === type);
  const pitmBox = box('pitm');
  const ilocBox = box('iloc');
  const iprpBox = box('iprp');
  const iinfBox = box('iinf');
  const irefBox = box('iref');
  const idatBox = box('idat');
  const idatOffset = idatBox ? idatBox.offset + idatBox.headerSize : 0;
  if (!pitmBox || !ilocBox || !iprpBox) throw new Error('Missing required boxes in HEIC');

  const primaryId = parsePitm(r, pitmBox);
  const locations = parseIloc(r, ilocBox);
  const iprpChildren = findBoxes(
    r,
    iprpBox.offset + iprpBox.headerSize,
    iprpBox.offset + iprpBox.size,
  );
  const ipcoBox = iprpChildren.find((b) => b.type === 'ipco');
  const ipmaBox = iprpChildren.find((b) => b.type === 'ipma');
  if (!ipcoBox || !ipmaBox) throw new Error('Missing ipco or ipma in HEIC properties');
  const allAssoc = parseIpma(r, ipmaBox);
  const properties = findBoxes(
    r,
    ipcoBox.offset + ipcoBox.headerSize,
    ipcoBox.offset + ipcoBox.size,
  );
  const primaryType = (iinfBox && parseIinf(r, iinfBox).get(primaryId)) || 'hvc1';

  if (primaryType === 'grid') {
    const gridLoc = locations.get(primaryId);
    if (!gridLoc || gridLoc.extents.length === 0) throw new Error('No location data for grid item');
    const grid = readItemData(buffer, gridLoc, idatOffset);
    const largeFields = grid.length > 1 && (grid[1] & 1) !== 0;
    if (grid.length < (largeFields ? 12 : 8)) throw new Error('Grid descriptor too short');
    const rows = grid[2] + 1;
    const columns = grid[3] + 1;
    const gv = new DataView(grid.buffer, grid.byteOffset);
    const outputWidth = largeFields ? gv.getUint32(4) : gv.getUint16(4);
    const outputHeight = largeFields ? gv.getUint32(8) : gv.getUint16(6);
    if (!irefBox) throw new Error('Grid image requires iref box');
    const tileIds = parseIref(r, irefBox, 'dimg').get(primaryId);
    if (!tileIds || tileIds.length < rows * columns) throw new Error('Missing grid tiles');
    const firstTileProps = allAssoc.get(tileIds[0]);
    if (!firstTileProps || firstTileProps.length === 0) throw new Error('No tile properties');
    const { hvcCBox, ispeBox } = findHvcProperties(firstTileProps, properties);
    let irotBox;
    for (const idx of allAssoc.get(primaryId) || []) {
      if (idx >= 1 && idx <= properties.length && properties[idx - 1].type === 'irot') {
        irotBox = properties[idx - 1];
        break;
      }
    }
    const { width: tileWidth, height: tileHeight } = parseIspe(r, ispeBox);
    const tiles = [];
    for (let row = 0; row < rows; row++) {
      for (let col = 0; col < columns; col++) {
        const loc = locations.get(tileIds[row * columns + col]);
        if (!loc || loc.extents.length === 0) throw new Error('No location data for a tile');
        tiles.push({
          data: readItemData(buffer, loc, idatOffset),
          x: col * tileWidth,
          y: row * tileHeight,
        });
      }
    }
    const rotation = irotBox ? parseIrot(r, irotBox) : 0;
    return {
      ...configOf(r, buffer, hvcCBox),
      tiles,
      tileWidth,
      tileHeight,
      outputWidth,
      outputHeight,
      rotation,
      exifOrientation: rotation === 0 ? unappliedExifOrientation(buffer) : 1,
    };
  }

  const loc = locations.get(primaryId);
  if (!loc || loc.extents.length === 0) throw new Error('No location data for the primary item');
  const props = allAssoc.get(primaryId);
  if (!props || props.length === 0)
    throw new Error('No property associations for the primary item');
  const { hvcCBox, ispeBox, irotBox } = findHvcProperties(props, properties);
  const { width, height } = parseIspe(r, ispeBox);
  const rotation = irotBox ? parseIrot(r, irotBox) : 0;
  return {
    ...configOf(r, buffer, hvcCBox),
    tiles: [{ data: readItemData(buffer, loc, idatOffset), x: 0, y: 0 }],
    tileWidth: width,
    tileHeight: height,
    outputWidth: width,
    outputHeight: height,
    rotation,
    exifOrientation: rotation === 0 ? unappliedExifOrientation(buffer) : 1,
  };
}

function readTiffOrientation(payload) {
  if (payload.length < 8) return 1;
  const view = new DataView(payload.buffer, payload.byteOffset, payload.byteLength);
  let tiffStart = 0;
  const firstWord = view.getUint16(0);
  if (firstWord !== 18761 && firstWord !== 19789) tiffStart = view.getUint32(0) + 4;
  if (tiffStart + 8 > payload.length) return 1;
  const byteOrder = view.getUint16(tiffStart);
  if (byteOrder !== 18761 && byteOrder !== 19789) return 1;
  const little = byteOrder === 18761;
  const ifd0 = tiffStart + view.getUint32(tiffStart + 4, little);
  if (ifd0 + 2 > payload.length) return 1;
  const entryCount = view.getUint16(ifd0, little);
  for (let i = 0; i < entryCount; i++) {
    const entry = ifd0 + 2 + i * 12;
    if (entry + 12 > payload.length) break;
    if (view.getUint16(entry, little) === 274) {
      const value = view.getUint16(entry + 8, little);
      return value >= 1 && value <= 8 ? value : 1;
    }
  }
  return 1;
}

/** EXIF orientation, when the file has no irot/imir box that already says how to turn it. */
function unappliedExifOrientation(buffer) {
  try {
    const r = new Reader(buffer);
    const metaBox = findBox(r, 0, buffer.byteLength, 'meta');
    if (!metaBox) return 1;
    const children = findBoxes(
      r,
      metaBox.offset + metaBox.headerSize + 4,
      metaBox.offset + metaBox.size,
    );
    const iprp = children.find((b) => b.type === 'iprp');
    if (iprp) {
      const ipco = findBox(r, iprp.offset + iprp.headerSize, iprp.offset + iprp.size, 'ipco');
      if (ipco) {
        const start = ipco.offset + ipco.headerSize;
        const end = ipco.offset + ipco.size;
        if (findBox(r, start, end, 'irot') || findBox(r, start, end, 'imir')) return 1;
      }
    }
    const iinf = children.find((b) => b.type === 'iinf');
    const iloc = children.find((b) => b.type === 'iloc');
    if (!iinf || !iloc) return 1;
    let exifId;
    for (const [id, type] of parseIinf(r, iinf)) {
      if (type === 'Exif') {
        exifId = id;
        break;
      }
    }
    if (exifId === undefined) return 1;
    const loc = parseIloc(r, iloc).get(exifId);
    if (!loc || loc.extents.length === 0) return 1;
    const idat = children.find((b) => b.type === 'idat');
    return readTiffOrientation(readItemData(buffer, loc, idat ? idat.offset + idat.headerSize : 0));
  } catch {
    return 1;
  }
}

function applyRotation(source, rotation) {
  if (rotation === 0) return source;
  const swap = rotation === 90 || rotation === 270;
  const w = swap ? source.height : source.width;
  const h = swap ? source.width : source.height;
  const out = new OffscreenCanvas(w, h);
  const ctx = out.getContext('2d');
  ctx.translate(w / 2, h / 2);
  ctx.rotate((-rotation * Math.PI) / 180);
  ctx.drawImage(source, -source.width / 2, -source.height / 2);
  return out;
}

function applyExifOrientation(source, orientation) {
  if (orientation <= 1 || orientation > 8) return source;
  const { width: sw, height: sh } = source;
  const swap = orientation >= 5;
  const out = new OffscreenCanvas(swap ? sh : sw, swap ? sw : sh);
  const ctx = out.getContext('2d');
  const transforms = {
    2: [-1, 0, 0, 1, sw, 0],
    3: [-1, 0, 0, -1, sw, sh],
    4: [1, 0, 0, -1, 0, sh],
    5: [0, 1, 1, 0, 0, 0],
    6: [0, 1, -1, 0, sh, 0],
    7: [0, -1, -1, 0, sh, sw],
    8: [0, -1, 1, 0, 0, sw],
  };
  ctx.transform(...transforms[orientation]);
  ctx.drawImage(source, 0, 0);
  return out;
}

/** A decoder that gives no frame within this time (or none at all) has failed. */
const FRAME_TIMEOUT = 20000;

function decodeHevcFrame(codec, description, width, height, data) {
  return new Promise((resolve, reject) => {
    let settled = false;
    const finish = (error, frame) => {
      if (settled) {
        if (frame) frame.close();
        return;
      }
      settled = true;
      clearTimeout(timer);
      if (decoder.state !== 'closed') decoder.close();
      if (error) reject(error);
      else resolve(frame);
    };
    const decoder = new VideoDecoder({
      output: (frame) => finish(null, frame),
      error: (e) => finish(e),
    });
    const timer = setTimeout(
      () => finish(Object.assign(new Error('decode'), { code: 'decode' })),
      FRAME_TIMEOUT,
    );
    try {
      decoder.configure({ codec, codedWidth: width, codedHeight: height, description });
      decoder.decode(new EncodedVideoChunk({ type: 'key', timestamp: 0, data }));
    } catch (e) {
      finish(e);
      return;
    }
    // A flush that completes without an output frame would otherwise leave this promise pending forever.
    decoder.flush().then(
      () => finish(Object.assign(new Error('decode'), { code: 'decode' })),
      (e) => finish(e),
    );
  });
}

/** Whether this browser's VideoDecoder takes HEVC (a stand-in for "can decode HEIC" before a file comes). */
export async function canDecodeHevc() {
  if (typeof VideoDecoder === 'undefined') return false;
  try {
    const support = await VideoDecoder.isConfigSupported({
      codec: 'hvc1.1.6.L93.B0',
      codedWidth: 1280,
      codedHeight: 720,
    });
    return support.supported === true;
  } catch {
    return false;
  }
}

/**
 * A HEIC file → a canvas with its pixels, turned the right way up.
 *
 * @param {Blob} blob HEIC file.
 * @returns {Promise<OffscreenCanvas|ImageBitmap>}
 */
export async function decodeHeic(blob) {
  try {
    return await createImageBitmap(blob);
  } catch {
    // Not Safari: try the other decoders.
  }
  if (typeof ImageDecoder !== 'undefined') {
    try {
      if (await ImageDecoder.isTypeSupported('image/heic')) {
        const decoder = new ImageDecoder({ type: 'image/heic', data: blob.stream() });
        try {
          const { image } = await decoder.decode();
          const canvas = new OffscreenCanvas(image.displayWidth, image.displayHeight);
          canvas.getContext('2d').drawImage(image, 0, 0);
          image.close();
          return canvas;
        } finally {
          decoder.close();
        }
      }
    } catch {
      // Fall through to WebCodecs.
    }
  }
  const heic = parseHeic(await blob.arrayBuffer());
  if (typeof VideoDecoder === 'undefined') throw new HeicUnsupportedError();
  const supported = await Promise.resolve()
    .then(() => VideoDecoder.isConfigSupported({ codec: heic.codecString }))
    .then(
      (support) => support.supported === true,
      () => false,
    );
  if (!supported) throw new HeicUnsupportedError();
  const canvas = new OffscreenCanvas(heic.outputWidth, heic.outputHeight);
  const ctx = canvas.getContext('2d');
  for (const tile of heic.tiles) {
    const frame = await decodeHevcFrame(
      heic.codecString,
      heic.description,
      heic.tileWidth,
      heic.tileHeight,
      tile.data,
    );
    try {
      ctx.drawImage(frame, tile.x, tile.y);
    } finally {
      frame.close();
    }
  }
  return heic.rotation !== 0
    ? applyRotation(canvas, heic.rotation)
    : applyExifOrientation(canvas, heic.exifOrientation);
}
