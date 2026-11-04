/**
 * A list of files as it is **read**: one line per file, except a DICOM study,
 * which is one line and many images.
 *
 * Both lists that show files go through this — the patient's card in the
 * clinic (shared/attachments.ts) and the animal's page in the owners' portal
 * (portal/portal-files.ts) — so a study that is one row for the vet is one
 * row for the owner, with its images in the same order the viewer reads them.
 */

/** The least a file has to say to be put in a row. */
export interface RowFile {
  id: number;
  size: number;
  /** DICOM: the study the image belongs to, the series within it, and its place in that series. */
  study_uid?: string | null;
  series_uid?: string | null;
  instance_number?: number | null;
}

export interface FileRow<T extends RowFile = RowFile> {
  /** The file the row is named after: the only one, or the study's first image. */
  first: T;
  files: T[];
  study: boolean;
  /** What the row takes up: the file, or the whole study. */
  size: number;
}

/**
 * The rows of a file list, in the order the files came. A study keeps the
 * place of its first image, and its own images are put in reading order —
 * by series, then by instance number, then by id, which is what the viewer
 * steps through.
 */
export function fileRows<T extends RowFile>(files: T[]): FileRow<T>[] {
  const rows: FileRow<T>[] = [];
  const studies = new Map<string, FileRow<T>>();
  for (const file of files) {
    const uid = file.study_uid;
    if (!uid) {
      rows.push({ first: file, files: [file], study: false, size: file.size });
    } else if (studies.has(uid)) {
      const row = studies.get(uid)!;
      row.files.push(file);
      row.size += file.size;
    } else {
      const row: FileRow<T> = { first: file, files: [file], study: true, size: file.size };
      studies.set(uid, row);
      rows.push(row);
    }
  }
  for (const row of studies.values()) {
    row.files.sort((x, y) => (x.series_uid ?? '').localeCompare(y.series_uid ?? '')
      || (x.instance_number ?? 0) - (y.instance_number ?? 0) || x.id - y.id);
  }

  return rows;
}
