import { Injectable, computed, inject, signal } from '@angular/core';
import { Dialog } from './dialog';
import { Flash } from './flash';
import { I18n } from './i18n';

/** A file as it is saved: where its bytes are read from and what to call it on disk. */
export interface SavableFile {
  url: string;
  name: string;
}

/**
 * Choosing a folder to write into. Not in TypeScript's DOM library yet, and
 * not in every browser either (Chrome and Edge have it, Firefox and Safari
 * don't) — which is what canChooseFolder() asks and the fallback below is for.
 */
declare global {
  interface Window {
    showDirectoryPicker?(options?: { id?: string; mode?: 'read' | 'readwrite'; startIn?: string }): Promise<FileSystemDirectoryHandle>;
  }
}

/** Where the files go: a folder the reader chose, the browser's downloads, or nowhere (they said no). */
type Where = FileSystemDirectoryHandle | 'downloads' | null;

/** The pause between two downloads where the browser's own downloader does it, so it queues them. */
const BETWEEN_MS = 300;

/**
 * Saving several files at once — a DICOM study, which is one row of a file
 * list and many images: the reader chooses a folder and every image is
 * written into it under its own name.
 *
 * One service for both readers, because the clinic's own list
 * (shared/attachments.ts) and the owners' portal (portal/portal-files.ts) are
 * the same list of the same files and a study is one line in both; only the
 * address the bytes come from differs, and that is the caller's half. The
 * progress is in signals rather than in either component, so
 * shared/saving-files.ts can draw it the one way in both places.
 *
 * The files are fetched through the signed-in API like everything else and
 * written one by one, so a study of 161 images is never held in memory whole
 * and a file that can't be read leaves the rest of the study saved. Where the
 * browser can't choose a folder, they are handed to its own downloader
 * instead — the reader is told so first, since a hundred files landing in
 * Downloads unannounced is not what they asked for.
 */
@Injectable({ providedIn: 'root' })
export class SaveFiles {
  private i18n = inject(I18n);
  private flash = inject(Flash);
  private dialog = inject(Dialog);

  /** What is being saved (a study's title), or null while nothing is. */
  readonly what = signal<string | null>(null);
  readonly done = signal(0);
  readonly total = signal(0);
  readonly percent = computed(() => (this.total() ? Math.round((this.done() / this.total()) * 100) : 0));
  /** Stop asked for: the file in flight is dropped and the rest are left. */
  readonly cancelling = signal(false);

  private stop: AbortController | null = null;
  /** The folder is being asked for: nothing is under way yet, but a second click must not ask again. */
  private asking = false;

  /** Whether this browser can be asked for a folder to write into. */
  canChooseFolder(): boolean {
    return typeof window.showDirectoryPicker === 'function';
  }

  /** Stop the run where it is; what has been written stays written. */
  cancel(): void {
    if (!this.what()) return;
    this.cancelling.set(true);
    this.stop?.abort();
  }

  /**
   * Save `files`: the reader picks a folder and they are written into it, each
   * under its own name (the same name twice over is numbered, since a folder
   * holds one of each). `what` is what they are, for the messages.
   *
   * Nothing is said when the reader closes the folder picker: they changed
   * their mind, which is not an error.
   */
  async save(files: SavableFile[], what: string): Promise<void> {
    if (this.asking || this.what() || !files.length) return;
    this.asking = true;
    let where: Where;
    try {
      where = await this.where(files.length);
    } finally {
      this.asking = false;
    }
    if (where === null) return; // the picker was closed, or the warning not accepted
    const folder = where === 'downloads' ? null : where;
    this.what.set(what);
    this.done.set(0);
    this.total.set(files.length);
    this.cancelling.set(false);
    this.stop = new AbortController();
    const used = new Set<string>();
    let saved = 0;
    for (const file of files) {
      if (this.cancelling()) break;
      try {
        if (folder) {
          await this.write(folder, file, this.nameIn(used, file.name));
        } else {
          this.handOver(file, this.nameIn(used, file.name));
          await pause(BETWEEN_MS);
        }
        saved++;
      } catch {
        // A file that can't be read or written doesn't stop the study: what
        // arrived is said at the end, with the count that didn't.
      }
      this.done.update(n => n + 1);
    }
    this.report(saved, files.length, folder);
    this.what.set(null);
    this.total.set(0);
    this.cancelling.set(false);
    this.stop = null;
  }

  /**
   * Where to put them: the folder the reader picks, or the browser's own
   * downloads folder where it can't be asked for one and the reader accepts
   * that instead. Null: they said no, or closed the picker.
   */
  private async where(count: number): Promise<Where> {
    if (!this.canChooseFolder()) {
      const ok = await this.dialog.confirm({
        title: this.i18n.t('Your browser can\'t choose a folder: save the %d files where it puts downloads?', count),
        message: this.i18n.t('They are saved one by one, under their own names.'),
        confirm: this.i18n.t('Download'),
      });

      return ok ? 'downloads' : null;
    }
    try {
      // Opened on the click itself (nothing is awaited before it), as the
      // browser requires, and remembered by its id: the next study offers the
      // folder the last one went to.
      return await window.showDirectoryPicker!({ id: 'vetpal-files', mode: 'readwrite', startIn: 'downloads' });
    } catch {
      return null; // closed, or the folder refused: nothing to report
    }
  }

  /** One file, streamed from the API straight into the folder. */
  private async write(folder: FileSystemDirectoryHandle, file: SavableFile, name: string): Promise<void> {
    const response = await fetch(file.url, { signal: this.stop?.signal, credentials: 'same-origin' });
    if (!response.ok) throw new Error(`${response.status}`);
    const to = await (await folder.getFileHandle(name, { create: true })).createWritable();
    try {
      if (response.body) {
        await response.body.pipeTo(to); // closes it itself
      } else {
        await to.write(await response.blob());
        await to.close();
      }
    } catch (e) {
      await to.abort().catch(() => undefined); // leaves no half-written file behind

      throw e;
    }
  }

  /**
   * One file handed to the browser's own downloader, where no folder can be
   * chosen: the address is the API's own, so the bytes go from the server to
   * the disk without passing through the page.
   */
  private handOver(file: SavableFile, name: string): void {
    const link = document.createElement('a');
    link.href = `${file.url}${file.url.includes('?') ? '&' : '?'}download=1`;
    link.download = name;
    link.rel = 'noopener';
    document.body.appendChild(link);
    link.click();
    link.remove();
  }

  /** What was saved, and where — or what wasn't. */
  private report(saved: number, count: number, folder: FileSystemDirectoryHandle | null): void {
    if (saved < count) {
      this.flash.next(this.i18n.t('%d of %d files were saved.', saved, count), 'warning');
    } else {
      this.flash.next(folder
        ? this.i18n.t('%d files saved in «%s».', saved, folder.name)
        : this.i18n.t('%d files were sent to your browser\'s downloads folder.', saved));
    }
  }

  /**
   * The name a file is written under: unique in the folder, since two series
   * of a study can hold the same name and the second would otherwise be
   * written over the first.
   */
  private nameIn(used: Set<string>, name: string): string {
    const dot = name.lastIndexOf('.');
    const [stem, ext] = dot > 0 ? [name.slice(0, dot), name.slice(dot)] : [name, ''];
    let tried = name;
    for (let n = 2; used.has(tried.toLowerCase()); n++) {
      tried = `${stem} (${n})${ext}`;
    }
    used.add(tried.toLowerCase());

    return tried;
  }
}

function pause(ms: number): Promise<void> {
  return new Promise(resolve => setTimeout(resolve, ms));
}

/**
 * The name a file is saved under: its own, with what no filesystem accepts
 * taken out — the path separators above all, a name being a name here and
 * never a way out of the folder the reader chose — and a DICOM image given
 * the .dcm ending it often hasn't got, since an export folder's files are
 * frequently named without one and nothing on the reader's computer would
 * know what to open them with.
 */
export function savedFileName(name: string, mime: string): string {
  const safe = name.replace(/[\\/:*?"<>|]/g, '_').replace(/[\u0000-\u001f\u007f]/g, '')
    .replace(/^[\s.]+|[\s.]+$/g, '').slice(0, 120) || 'file';

  return mime === 'application/dicom' && !/\.[a-z0-9]{1,8}$/i.test(safe) ? `${safe}.dcm` : safe;
}
