import * as dicomParser from 'dicom-parser';
import { Decoder as LosslessDecoder } from 'jpeg-lossless-decoder-js';

/**
 * DICOM images for the viewer (pages/dicom-viewer-page.ts), decoded in the
 * browser with plain JavaScript (the app's CSP allows no WebAssembly).
 *
 * Read: uncompressed (implicit / explicit little endian), RLE, JPEG baseline
 * (8-bit, decoded by the browser) and JPEG lossless (process 14, the usual
 * lossless X-ray export). Not yet: JPEG 2000 and JPEG-LS — those need
 * WebAssembly codecs; the viewer says so and offers the file to download.
 * Pixels: 8/16-bit grey (signed or not, MONOCHROME1/2) and RGB / YBR_FULL.
 */

/** One decoded frame: grey images as modality values (after rescale), colour as RGBA. */
export interface Frame {
  grey?: Float32Array;
  rgba?: Uint8ClampedArray;
  min: number;
  max: number;
}

export interface DicomImage {
  rows: number;
  columns: number;
  frames: number;
  /** MONOCHROME1: low values are white. */
  invert: boolean;
  colour: boolean;
  /** The image's own default window, if it has one. */
  window: { center: number; width: number } | null;
  /** mm per pixel [row, column], for measuring; null if unknown. */
  spacing: [number, number] | null;
  modality: string;
  bodyPart: string;
  description: string;
  date: string;
  instance: number | null;
  seriesUid: string;
  /** Why it can't be shown (an unsupported compression), or null. */
  unsupported: string | null;
  frame(index: number): Promise<Frame>;
}

const UNCOMPRESSED = ['1.2.840.10008.1.2', '1.2.840.10008.1.2.1'];
const JPEG_BASELINE = ['1.2.840.10008.1.2.4.50', '1.2.840.10008.1.2.4.51'];
const JPEG_LOSSLESS = ['1.2.840.10008.1.2.4.57', '1.2.840.10008.1.2.4.70'];
const RLE = '1.2.840.10008.1.2.5';
/** Compressions recognised but not decoded here, by name. */
const NOT_YET: Record<string, string> = {
  '1.2.840.10008.1.2.4.80': 'JPEG-LS', '1.2.840.10008.1.2.4.81': 'JPEG-LS',
  '1.2.840.10008.1.2.4.90': 'JPEG 2000', '1.2.840.10008.1.2.4.91': 'JPEG 2000',
  '1.2.840.10008.1.2.2': 'big endian', '1.2.840.10008.1.2.1.99': 'deflate',
  '1.2.840.10008.1.2.4.100': 'MPEG-2', '1.2.840.10008.1.2.4.102': 'MPEG-4', '1.2.840.10008.1.2.4.103': 'MPEG-4',
  '1.2.840.10008.1.2.4.201': 'HTJ2K', '1.2.840.10008.1.2.4.202': 'HTJ2K', '1.2.840.10008.1.2.4.203': 'HTJ2K',
};

/** Parse a DICOM file; throws if it isn't one. */
export function parseDicom(buffer: ArrayBuffer): DicomImage {
  const bytes = new Uint8Array(buffer);
  const ds = dicomParser.parseDicom(bytes);
  const str = (tag: string) => (ds.string(tag) ?? '').trim();
  const num = (tag: string, i = 0) => {
    const v = ds.floatString(tag, i);
    return v === undefined || Number.isNaN(v) ? null : v;
  };
  const syntax = str('x00020010');
  const pixel = ds.elements['x7fe00010'];
  const rows = ds.uint16('x00280010') ?? 0;
  const columns = ds.uint16('x00280011') ?? 0;
  const samples = ds.uint16('x00280002') ?? 1;
  const bits = ds.uint16('x00280100') ?? 16;
  const signed = (ds.uint16('x00280103') ?? 0) === 1;
  const photometric = str('x00280004').toUpperCase() || 'MONOCHROME2';
  const planar = (ds.uint16('x00280006') ?? 0) === 1;
  const slope = num('x00281053') ?? 1;
  const intercept = num('x00281052') ?? 0;
  const frames = Math.max(1, parseInt(str('x00280008') || '1', 10) || 1);
  const center = num('x00281050');
  const width = num('x00281051');
  const spacingRow = num('x00280030') ?? num('x00181164');
  const spacingCol = num('x00280030', 1) ?? num('x00181164', 1);

  let unsupported: string | null = null;
  if (!pixel || !rows || !columns) unsupported = 'no image';
  else if (NOT_YET[syntax]) unsupported = NOT_YET[syntax];
  else if (![...UNCOMPRESSED, ...JPEG_BASELINE, ...JPEG_LOSSLESS, RLE, ''].includes(syntax)) unsupported = syntax;
  else if (photometric.startsWith('PALETTE')) unsupported = 'palette colour';
  else if (bits !== 8 && bits !== 16) unsupported = `${bits}-bit`;

  const colour = samples === 3;
  const pixelsPerFrame = rows * columns;

  /** The frame's compressed bytes (encapsulated pixel data). */
  const fragmentsOf = (index: number): Uint8Array => {
    const el = pixel!;
    if (el.basicOffsetTable?.length) {
      return dicomParser.readEncapsulatedImageFrame(ds, el, index) as Uint8Array;
    }
    const fragments = el.fragments ?? [];
    if (frames === 1) return dicomParser.readEncapsulatedPixelDataFromFragments(ds, el, 0, fragments.length) as Uint8Array;
    if (fragments.length === frames) return dicomParser.readEncapsulatedPixelDataFromFragments(ds, el, index, 1) as Uint8Array;
    const table = dicomParser.createJPEGBasicOffsetTable(ds, el);
    return dicomParser.readEncapsulatedImageFrame(ds, el, index, table) as Uint8Array;
  };

  /** Raw samples of a frame, as stored (before rescale). */
  const samplesOf = async (index: number): Promise<{ values: ArrayLike<number>; rgba?: Uint8ClampedArray }> => {
    if (UNCOMPRESSED.includes(syntax) || syntax === '') {
      const bytesPer = bits / 8;
      const length = pixelsPerFrame * samples;
      const offset = pixel!.dataOffset + index * length * bytesPer;
      const raw = bytes.buffer.slice(bytes.byteOffset + offset, bytes.byteOffset + offset + length * bytesPer);
      return { values: typed(raw, bits, signed) };
    }
    const data = fragmentsOf(index);
    if (RLE === syntax) return { values: rle(data, pixelsPerFrame, samples, bits, signed) };
    if (JPEG_LOSSLESS.includes(syntax)) {
      const copy = new Uint8Array(data).buffer; // its own buffer, as the decoder reads from offset 0
      const out = new LosslessDecoder().decompress(copy, 0, copy.byteLength) as ArrayBuffer;
      return { values: typed(out, bits, signed) };
    }
    // JPEG baseline: the browser decodes it (to RGB, YBR converted).
    const bitmap = await createImageBitmap(new Blob([data.slice()], { type: 'image/jpeg' }));
    const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
    const ctx = canvas.getContext('2d')!;
    ctx.drawImage(bitmap, 0, 0);
    const rgba = ctx.getImageData(0, 0, bitmap.width, bitmap.height).data;
    if (colour) return { values: [], rgba };
    const grey = new Uint8Array(pixelsPerFrame);
    for (let i = 0; i < pixelsPerFrame; i++) grey[i] = rgba[i * 4];
    return { values: grey };
  };

  return {
    rows, columns, frames, colour,
    invert: photometric === 'MONOCHROME1',
    window: center !== null && width !== null && width > 0 ? { center, width } : null,
    spacing: spacingRow && spacingCol ? [spacingRow, spacingCol] : null,
    modality: str('x00080060'), bodyPart: str('x00180015'),
    description: str('x00081030') || str('x0008103e'),
    date: formatDate(str('x00080020')),
    instance: num('x00200013'),
    seriesUid: str('x0020000e'),
    unsupported,
    async frame(index: number): Promise<Frame> {
      const { values, rgba } = await samplesOf(Math.min(Math.max(0, index), frames - 1));
      if (colour) {
        return { rgba: rgba ?? toRgba(values, pixelsPerFrame, planar, photometric.startsWith('YBR')), min: 0, max: 255 };
      }
      const grey = new Float32Array(pixelsPerFrame);
      let min = Infinity;
      let max = -Infinity;
      for (let i = 0; i < pixelsPerFrame; i++) {
        const v = (values[i] ?? 0) * slope + intercept;
        grey[i] = v;
        if (v < min) min = v;
        if (v > max) max = v;
      }
      return { grey, min, max };
    },
  };
}

/** Render a frame into RGBA pixels with a window (center/width), optionally inverted. */
export function renderFrame(frame: Frame, out: Uint8ClampedArray, center: number, width: number, invert: boolean): void {
  if (frame.rgba) {
    out.set(frame.rgba);
    if (invert) for (let i = 0; i < out.length; i += 4) { out[i] = 255 - out[i]; out[i + 1] = 255 - out[i + 1]; out[i + 2] = 255 - out[i + 2]; }
    return;
  }
  const grey = frame.grey!;
  const low = center - width / 2;
  const scale = 255 / Math.max(1, width);
  for (let i = 0, j = 0; i < grey.length; i++, j += 4) {
    let v = (grey[i] - low) * scale;
    v = v < 0 ? 0 : v > 255 ? 255 : v;
    if (invert) v = 255 - v;
    out[j] = out[j + 1] = out[j + 2] = v;
    out[j + 3] = 255;
  }
}

function typed(buffer: ArrayBuffer, bits: number, signed: boolean): ArrayLike<number> {
  if (bits === 8) return signed ? new Int8Array(buffer) : new Uint8Array(buffer);
  const even = buffer.byteLength - (buffer.byteLength % 2);
  return signed ? new Int16Array(buffer, 0, even / 2) : new Uint16Array(buffer, 0, even / 2);
}

/** RGB (pixel- or plane-interleaved) or YBR_FULL samples → RGBA. */
function toRgba(values: ArrayLike<number>, pixels: number, planar: boolean, ybr: boolean): Uint8ClampedArray {
  const out = new Uint8ClampedArray(pixels * 4);
  for (let i = 0; i < pixels; i++) {
    let [a, b, c] = planar ? [values[i], values[i + pixels], values[i + 2 * pixels]] : [values[i * 3], values[i * 3 + 1], values[i * 3 + 2]];
    if (ybr) [a, b, c] = [a + 1.402 * (c - 128), a - 0.344136 * (b - 128) - 0.714136 * (c - 128), a + 1.772 * (b - 128)];
    out[i * 4] = a; out[i * 4 + 1] = b; out[i * 4 + 2] = c; out[i * 4 + 3] = 255;
  }
  return out;
}

/**
 * DICOM RLE (PS3.5 Annex G): a 64-byte header of segment offsets, each
 * segment one byte plane (high byte first), PackBits-coded.
 */
function rle(data: Uint8Array, pixels: number, samples: number, bits: number, signed: boolean): ArrayLike<number> {
  const view = new DataView(data.buffer, data.byteOffset, data.byteLength);
  const segments = view.getUint32(0, true);
  const bytesPer = bits / 8;
  const planes: Uint8Array[] = [];
  for (let s = 0; s < segments; s++) {
    const start = view.getUint32(4 + s * 4, true);
    const end = s + 1 < segments ? view.getUint32(8 + s * 4, true) : data.byteLength;
    const plane = new Uint8Array(pixels);
    let i = start;
    let o = 0;
    while (i < end && o < pixels) {
      const n = (data[i++] << 24) >> 24; // signed byte
      if (n >= 0) {
        for (let k = 0; k <= n && o < pixels; k++) plane[o++] = data[i++];
      } else if (n > -128) {
        const v = data[i++];
        for (let k = 0; k < 1 - n && o < pixels; k++) plane[o++] = v;
      }
    }
    planes.push(plane);
  }
  // Interleave: per sample, its byte planes (most significant first).
  const out = new Float64Array(pixels * samples);
  for (let p = 0; p < pixels; p++) {
    for (let s = 0; s < samples; s++) {
      let v = 0;
      for (let b = 0; b < bytesPer; b++) v = (v << 8) | (planes[s * bytesPer + b]?.[p] ?? 0);
      if (signed && v >= 1 << (bits - 1)) v -= 1 << bits;
      out[p * samples + s] = v;
    }
  }
  return out;
}

function formatDate(da: string): string {
  return /^\d{8}$/.test(da) ? `${da.slice(0, 4)}-${da.slice(4, 6)}-${da.slice(6, 8)}` : da;
}

