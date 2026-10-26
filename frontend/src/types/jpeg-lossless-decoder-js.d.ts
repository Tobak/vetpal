// The package names a types file it doesn't ship; only the decoder is used (core/dicom.ts).
declare module 'jpeg-lossless-decoder-js' {
  export class Decoder {
    constructor(buffer?: ArrayBuffer, numBytes?: number);
    /** The decoded samples (8 or 16 bits each, as the JPEG's precision says). */
    decompress(buffer: ArrayBuffer, offset: number, length: number): ArrayBuffer;
  }
}
