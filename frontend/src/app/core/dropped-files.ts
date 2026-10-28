/**
 * The files in a drop, including everything inside any folder dropped — an
 * X-ray or ultrasound export is a folder, and `DataTransfer.files` is empty
 * for one.
 *
 * Kept apart from the upload list so it can be read on its own, and because
 * it has one sharp edge: the dropped items may only be read while the drop
 * handler is still running, so entries() must be called before anything is
 * awaited. filesFromDrop does that first, so calling it straight from the
 * handler is safe.
 */

/** How deep a dropped folder is followed (an export is one or two levels). */
const MAX_DEPTH = 8;

/**
 * Everything dropped: the files themselves, and the contents of any folder,
 * however many. `folder` says a folder was among them, so the caller knows to
 * keep only what it can use.
 */
export async function filesFromDrop(transfer: DataTransfer): Promise<{ files: File[]; folder: boolean }> {
  // Read now: the item list is emptied as soon as the drop handler returns.
  const entries = Array.from(transfer.items)
    .filter(item => item.kind === 'file')
    .map(item => item.webkitGetAsEntry());
  if (!entries.some(entry => entry?.isDirectory)) {
    return { files: Array.from(transfer.files), folder: false };
  }

  const files: File[] = [];
  for (const entry of entries) {
    if (entry) await collect(entry, files, 0);
  }

  return { files, folder: true };
}

/** A file entry's file, or a folder's, however deep. */
async function collect(entry: FileSystemEntry, into: File[], depth: number): Promise<void> {
  if (entry.isFile) {
    const file = await new Promise<File | null>(resolve => (entry as FileSystemFileEntry).file(resolve, () => resolve(null)));
    if (file) into.push(file);

    return;
  }
  if (!entry.isDirectory || depth >= MAX_DEPTH) return;
  const reader = (entry as FileSystemDirectoryEntry).createReader();
  // readEntries hands over a batch at a time, and an empty one means the end.
  for (;;) {
    const batch = await new Promise<FileSystemEntry[]>(resolve => reader.readEntries(resolve, () => resolve([])));
    if (!batch.length) return;
    for (const child of batch) await collect(child, into, depth + 1);
  }
}
