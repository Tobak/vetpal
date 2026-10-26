/**
 * Whether a file starts like DICOM (128-byte preamble, then "DICM"), read
 * without loading it whole. Kept apart from core/dicom.ts so the upload list
 * doesn't load the viewer's parser.
 */
export async function looksLikeDicom(file: File): Promise<boolean> {
  if (file.size < 132) return false;
  const head = new Uint8Array(await file.slice(128, 132).arrayBuffer());
  return String.fromCharCode(...head) === 'DICM';
}
