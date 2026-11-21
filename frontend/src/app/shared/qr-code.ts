import { Component, computed, input } from '@angular/core';
import qrcode from 'qrcode-generator';

/** A QR code as one SVG path: `size` modules square, the four-module margin a reader needs included. */
export interface QrDrawing {
  size: number;
  path: string;
}

/** The margin all round, in modules: four is what the standard asks for, and what a phone needs to find the code. */
const QUIET = 4;

/**
 * `text` as a QR code, drawn as one path of dark runs (one `h` per run of
 * dark modules in a row, so a URL's code is a few hundred commands and not
 * a thousand squares). Level M: a printed poster survives a fold or a smudge.
 */
export function qrDrawing(text: string): QrDrawing {
  const qr = qrcode(0, 'M');
  qr.addData(text);
  qr.make();
  const n = qr.getModuleCount();
  let path = '';
  for (let row = 0; row < n; row++) {
    for (let col = 0; col < n; col++) {
      if (!qr.isDark(row, col)) continue;
      let run = 1;
      while (col + run < n && qr.isDark(row, col + run)) run++;
      path += `M${col + QUIET} ${row + QUIET}h${run}v1h-${run}z`;
      col += run - 1;
    }
  }

  return { size: n + QUIET * 2, path };
}

/**
 * The code as an SVG file of its own, black on white whatever the app's theme:
 * a code is read by a camera, and a camera wants the contrast the standard
 * was made for.
 */
export function qrSvgFile(text: string): Blob {
  const { size, path } = qrDrawing(text);
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${size} ${size}" width="${size * 10}" height="${size * 10}" shape-rendering="crispEdges">`
    + `<rect width="${size}" height="${size}" fill="#fff"/><path d="${path}" fill="#000"/></svg>`;

  return new Blob([svg], { type: 'image/svg+xml' });
}

/** The code as a PNG `px` pixels square, whole modules only, so no edge is blurred. */
export function qrPngFile(text: string, px = 1200): Promise<Blob> {
  const { size, path } = qrDrawing(text);
  const scale = Math.floor(px / size);
  const canvas = document.createElement('canvas');
  canvas.width = canvas.height = size * scale;
  const ctx = canvas.getContext('2d')!;
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.scale(scale, scale);
  ctx.fillStyle = '#000';
  ctx.fill(new Path2D(path));

  return new Promise((resolve, reject) => canvas.toBlob(b => (b ? resolve(b) : reject(new Error('png'))), 'image/png'));
}

/**
 * A page of this app as a whole link, under whichever base it is served from
 * (`/vetpal/` locally, `/` live) — what a code printed for a cage points at.
 */
export function appLink(path: string): string {
  return new URL(path, document.baseURI).href;
}

/** What a cage's card says to a phone: the page that finds whoever is in it when it is scanned [449]. */
export function cageLink(cageId: string): string {
  return appLink(`cage/${encodeURIComponent(cageId)}`);
}

/** Hands a file to the browser to save, under `name`. */
export function saveBlob(blob: Blob, name: string): void {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/**
 * A QR code on the page: an inline SVG whose path is bound as an attribute —
 * nothing parsed as markup, so the strict CSP and Angular's own sanitising
 * have nothing to object to. Its size is the stylesheet's (`.qr`), its colours
 * the two tokens that stay black on white in the dark theme too.
 */
@Component({
  selector: 'app-qr-code',
  template: `
    <svg class="qr" [attr.viewBox]="'0 0 ' + drawing().size + ' ' + drawing().size" role="img"
         [attr.aria-label]="label() || text()" shape-rendering="crispEdges" xmlns="http://www.w3.org/2000/svg">
      <rect class="qr-paper" [attr.width]="drawing().size" [attr.height]="drawing().size" />
      <path class="qr-ink" [attr.d]="drawing().path" />
    </svg>
  `,
})
export class QrCode {
  readonly text = input.required<string>();
  readonly label = input<string>('');
  protected drawing = computed(() => qrDrawing(this.text()));
}
