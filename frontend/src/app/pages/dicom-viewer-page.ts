import { Component, DestroyRef, ElementRef, HostListener, computed, effect, inject, signal, untracked, viewChild } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { DicomImage, Frame, parseDicom, renderFrame } from '../core/dicom';
import { safeReturn } from '../core/flash';
import { I18n } from '../core/i18n';
import { attachmentUrl } from '../shared/attachments';
import { Icon, Spinner } from '../shared/icons';

interface Item {
  id: number;
  image: DicomImage | null;
  error: string | null;
}

type Tool = 'window' | 'pan' | 'measure';

/** Names of DICOM modalities shown in the viewer (the backend titles files the same way). */
const MODALITIES: Record<string, string> = {
  DX: 'X-ray', CR: 'X-ray', IO: 'Dental X-ray', PX: 'Dental X-ray', US: 'Ultrasound', CT: 'CT', MR: 'MRI',
  RF: 'Fluoroscopy', XA: 'Fluoroscopy', ES: 'Endoscopy',
};

/** Decoded frames kept in memory (a CT of 200 slices would otherwise hold them all). */
const FRAME_CACHE = 24;

/**
 * /viewer?files=12,13,14&return=… — a DICOM study's images (patient files
 * of type DICOM), loaded through the logged-in API and drawn on a canvas.
 * Tools: contrast/brightness (drag; on colour images it adjusts the channels), move, measure (mm when the image
 * says its pixel size); wheel zooms, double-click fits; ←/→ steps through
 * frames (or images), PageUp/PageDown through images, Esc closes. All of
 * that is listed in the instructions panel, opened with ? in the toolbar.
 */
@Component({
  selector: 'app-dicom-viewer-page',
  imports: [Icon, Spinner],
  template: `
    <div class="dicom-viewer">
      <div class="dv-toolbar">
        <button type="button" class="btn btn-sm dv-btn" (click)="close()">← {{ i18n.t('Close') }}</button>
        <span class="dv-sep"></span>
        <div class="btn-group btn-group-sm" role="group" [attr.aria-label]="i18n.t('Tool')">
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'window'" (click)="tool.set('window')"
                  [title]="i18n.t('Drag: up/down for brightness, left/right for contrast.')">{{ i18n.t('Contrast') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'pan'" (click)="tool.set('pan')">{{ i18n.t('Move') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'measure'" (click)="tool.set('measure')"
                  [title]="i18n.t('Drag between two points to measure.')">{{ i18n.t('Measure') }}</button>
        </div>
        <button type="button" class="btn btn-sm dv-btn" (click)="zoomBy(1.25)" [attr.aria-label]="i18n.t('Zoom in')" [title]="i18n.t('Zoom in')">+</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="zoomBy(0.8)" [attr.aria-label]="i18n.t('Zoom out')" [title]="i18n.t('Zoom out')">−</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="fit()">{{ i18n.t('Fit to screen') }}</button>
        <button type="button" class="btn btn-sm dv-btn" [class.active]="inverted()" (click)="inverted.set(!inverted()); repaint()">{{ i18n.t('Invert') }}</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="reset()">{{ i18n.t('Reset') }}</button>
        <button type="button" class="btn btn-sm dv-btn" [class.active]="help()" (click)="help.set(!help())"
                [title]="i18n.t('Instructions')" [attr.aria-label]="i18n.t('Instructions')">?</button>
        <span class="flex-grow-1"></span>
        @if (current(); as c) {
          <a class="btn btn-sm dv-btn" [href]="download(c.id)" download [title]="i18n.t('Download image')" [attr.aria-label]="i18n.t('Download image')">
            <app-icon name="download" />
          </a>
        }
      </div>

      <div class="dv-body">
        @if (items().length > 1) {
          <nav class="dv-list" [attr.aria-label]="i18n.t('Images')">
            @for (it of items(); track it.id; let i = $index) {
              <button type="button" class="dv-thumb" [class.active]="i === index()" [class.failed]="!!it.error" (click)="show(i)"
                      [attr.aria-label]="i18n.t('Image %d of %d', i + 1, items().length)">
                {{ i + 1 }}
              </button>
            }
          </nav>
        }
        <div #stage class="dv-stage" [class]="'dv-stage tool-' + tool()"
             (pointerdown)="down($event)" (pointermove)="move($event)" (pointerup)="up($event)" (pointercancel)="up($event)"
             (wheel)="wheel($event)" (dblclick)="fit()" (contextmenu)="$event.preventDefault()">
          <canvas #canvas class="dv-canvas"></canvas>
          @if (current(); as c) {
            @if (c.image && !c.image.unsupported && !c.error) {
              <div class="dv-info dv-info-tl">
                <strong>{{ modality(c.image) }}</strong>
                @if (c.image.bodyPart || c.image.description) { <span>{{ c.image.bodyPart || c.image.description }}</span> }
                @if (c.image.date) { <span>{{ c.image.date }}</span> }
              </div>
              <div class="dv-info dv-info-tr">
                @if (items().length > 1) { <span>{{ i18n.t('Image %d of %d', index() + 1, items().length) }}</span> }
                @if (c.image.frames > 1) { <span>{{ i18n.t('Frame %d of %d', frameIndex() + 1, c.image.frames) }}</span> }
              </div>
              <div class="dv-info dv-info-bl">
                <span>W {{ round(win().width) }} · L {{ round(win().center) }}</span>
                <span>{{ round(zoom() * 100) }}%</span>
                <span>{{ c.image.columns }} × {{ c.image.rows }}</span>
              </div>
            }
            @if (c.error || c.image?.unsupported) {
              <div class="dv-message">
                <p>{{ c.error ?? unsupportedText(c.image!.unsupported!) }}</p>
                <a class="btn btn-sm btn-light" [href]="download(c.id)" download>{{ i18n.t('Download image') }}</a>
              </div>
            }
          }
          @if (loading()) {
            <div class="dv-message" role="status"><app-spinner /><span>{{ i18n.t('Loading images…') }}</span></div>
          }
        </div>
      </div>

      <!-- The instructions, over the image; the backdrop and Esc close them. -->
      @if (help()) {
        <div class="dv-help-backdrop" (click)="help.set(false)">
          <div class="dv-help" role="dialog" aria-modal="true" [attr.aria-label]="i18n.t('How to use the viewer')" (click)="$event.stopPropagation()">
            <div class="dv-help-head">
              <strong>{{ i18n.t('How to use the viewer') }}</strong>
              <button type="button" class="btn btn-sm dv-btn" (click)="help.set(false)" [attr.aria-label]="i18n.t('Close')">✕</button>
            </div>
            <dl>
              <dt>{{ i18n.t('Contrast') }}</dt>
              <dd>{{ i18n.t('Drag: up/down for brightness, left/right for contrast.') }}</dd>
              <dt>{{ i18n.t('Move') }}</dt>
              <dd>{{ i18n.t('Drag to move the image.') }}</dd>
              <dt>{{ i18n.t('Measure') }}</dt>
              <dd>{{ i18n.t('Drag between two points to measure.') }} {{ i18n.t('In mm when the image carries its pixel size, otherwise in pixels.') }}</dd>
              <dt>{{ i18n.t('Mouse') }}</dt>
              <dd>{{ i18n.t('Wheel zooms, double-click fits the image to the screen.') }}</dd>
              <dt>{{ i18n.t('Keys') }}</dt>
              <dd>{{ i18n.t('← → frame or image, PageUp/PageDown image, + − zoom, 0 fit, Esc close.') }}</dd>
            </dl>
          </div>
        </div>
      }

      @if (current()?.image; as img) {
        @if (img.frames > 1 && !img.unsupported) {
          <div class="dv-frames">
            <button type="button" class="btn btn-sm dv-btn" (click)="step(-1)" [attr.aria-label]="i18n.t('Previous')">‹</button>
            <button type="button" class="btn btn-sm dv-btn" (click)="togglePlay()">{{ playing() ? i18n.t('Pause') : i18n.t('Play') }}</button>
            <input type="range" class="form-range" min="0" [max]="img.frames - 1" [value]="frameIndex()" [attr.aria-label]="i18n.t('Frame')"
                   (input)="showFrame(+$any($event.target).value)">
            <button type="button" class="btn btn-sm dv-btn" (click)="step(1)" [attr.aria-label]="i18n.t('Next')">›</button>
          </div>
        }
      }
    </div>
  `,
})
export class DicomViewerPage {
  protected i18n = inject(I18n);
  private http = inject(HttpClient);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private query = toSignal(this.route.queryParamMap, { requireSync: true });
  private stage = viewChild.required<ElementRef<HTMLDivElement>>('stage');
  private canvasRef = viewChild.required<ElementRef<HTMLCanvasElement>>('canvas');

  protected items = signal<Item[]>([]);
  protected index = signal(0);
  protected frameIndex = signal(0);
  protected loading = signal(true);
  protected tool = signal<Tool>('window');
  /** The instructions panel (the ? button). */
  protected help = signal(false);
  protected inverted = signal(false);
  protected zoom = signal(1);
  protected win = signal({ center: 0, width: 1 });
  protected playing = signal(false);
  protected current = computed<Item | null>(() => this.items()[this.index()] ?? null);

  private ids = computed(() => (this.query().get('files') ?? '').split(',').map(Number).filter(n => Number.isInteger(n) && n > 0).slice(0, 500));
  private returnUrl = computed(() => safeReturn(this.query().get('return'), '/'));
  private pan = { x: 0, y: 0 };
  private frame: Frame | null = null;
  private cache = new Map<string, Frame>();
  private source = document.createElement('canvas'); // the image at its own size, windowed
  private drag: { x: number; y: number; button: number } | null = null;
  private ruler: { a: [number, number]; b: [number, number] } | null = null;
  private pending = false;
  private timer: ReturnType<typeof setInterval> | null = null;
  private generation = 0;

  constructor() {
    effect(() => {
      const ids = this.ids();
      untracked(() => this.load(ids));
    });
    const resize = new ResizeObserver(() => this.repaint());
    effect(() => resize.observe(this.stage().nativeElement));
    inject(DestroyRef).onDestroy(() => {
      resize.disconnect();
      this.stopPlay();
      this.generation++;
    });
  }

  /** Load the files in turn: the first is shown as soon as it's ready. */
  private async load(ids: number[]): Promise<void> {
    const gen = ++this.generation;
    this.items.set(ids.map(id => ({ id, image: null, error: null })));
    this.loading.set(ids.length > 0);
    for (let i = 0; i < ids.length; i++) {
      let item: Item;
      try {
        const buffer = await firstValueFrom(this.http.get(attachmentUrl(ids[i]), { responseType: 'arraybuffer' }));
        item = { id: ids[i], image: parseDicom(buffer), error: null };
      } catch {
        item = { id: ids[i], image: null, error: this.i18n.t('Not a DICOM image the viewer can read.') };
      }
      if (gen !== this.generation) return;
      this.items.update(list => list.map((x, j) => (j === i ? item : x)));
      if (i === this.index()) await this.show(i);
    }
    this.loading.set(false);
  }

  protected async show(i: number): Promise<void> {
    this.stopPlay();
    this.index.set(i);
    this.frameIndex.set(0);
    this.ruler = null;
    const img = this.current()?.image;
    if (!img || img.unsupported) {
      this.frame = null;
      this.loading.set(this.items().some(x => !x.image && !x.error));
      this.repaint();
      return;
    }
    await this.showFrame(0, true);
    this.loading.set(false);
  }

  protected async showFrame(f: number, resetWindow = false): Promise<void> {
    const item = this.current();
    const img = item?.image;
    if (!item || !img || img.unsupported) return;
    const key = `${item.id}:${f}`;
    let frame = this.cache.get(key);
    if (!frame) {
      try {
        frame = await img.frame(f);
      } catch {
        this.items.update(list => list.map(x => (x.id === item.id ? { ...x, error: this.i18n.t('Not a DICOM image the viewer can read.') } : x)));
        this.repaint();
        return;
      }
      this.cache.set(key, frame);
      if (this.cache.size > FRAME_CACHE) this.cache.delete(this.cache.keys().next().value!);
    }
    if (this.current()?.id !== item.id) return; // moved on meanwhile
    this.frameIndex.set(f);
    this.frame = frame;
    if (resetWindow) {
      this.win.set((img.colour ? null : img.window) ?? { center: (frame.min + frame.max) / 2, width: Math.max(1, frame.max - frame.min) });
      this.inverted.set(false);
      this.fit();
    }
    this.repaint();
  }

  /** Window the frame into the source canvas, then draw. */
  protected repaint(): void {
    const img = this.current()?.image;
    if (this.frame && img) {
      if (this.source.width !== img.columns || this.source.height !== img.rows) {
        [this.source.width, this.source.height] = [img.columns, img.rows];
      }
      const ctx = this.source.getContext('2d')!;
      const data = ctx.createImageData(img.columns, img.rows);
      const { center, width } = this.win();
      renderFrame(this.frame, data.data, center, width, img.invert !== this.inverted());
      ctx.putImageData(data, 0, 0);
    }
    this.draw();
  }

  /** Draw the source canvas zoomed and moved, and the ruler (at most once per frame of the screen). */
  private draw(): void {
    if (this.pending) return;
    this.pending = true;
    requestAnimationFrame(() => {
      this.pending = false;
      const canvas = this.canvasRef().nativeElement;
      const stage = this.stage().nativeElement;
      const dpr = window.devicePixelRatio || 1;
      const [w, h] = [stage.clientWidth, stage.clientHeight];
      if (canvas.width !== Math.round(w * dpr) || canvas.height !== Math.round(h * dpr)) {
        [canvas.width, canvas.height] = [Math.round(w * dpr), Math.round(h * dpr)];
      }
      const ctx = canvas.getContext('2d')!;
      ctx.setTransform(1, 0, 0, 1, 0, 0);
      ctx.fillStyle = '#000';
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      const img = this.current()?.image;
      if (!this.frame || !img || img.unsupported || this.current()?.error) return;
      const t = this.transform(w, h);
      ctx.setTransform(t.scale * dpr, 0, 0, t.scale * dpr, t.x * dpr, t.y * dpr);
      ctx.imageSmoothingEnabled = t.scale < 2;
      ctx.drawImage(this.source, 0, 0);
      if (this.ruler) this.drawRuler(ctx, t, dpr, img);
    });
  }

  /** Image → screen: scale and offset (CSS px), the image fitted and centred, then zoomed and moved. */
  private transform(w = this.stage().nativeElement.clientWidth, h = this.stage().nativeElement.clientHeight) {
    const img = this.current()!.image!;
    const scale = Math.min(w / img.columns, h / img.rows) * this.zoom();
    return { scale, x: (w - img.columns * scale) / 2 + this.pan.x, y: (h - img.rows * scale) / 2 + this.pan.y };
  }

  private toImage(e: PointerEvent): [number, number] {
    const r = this.stage().nativeElement.getBoundingClientRect();
    const t = this.transform();
    return [(e.clientX - r.left - t.x) / t.scale, (e.clientY - r.top - t.y) / t.scale];
  }

  private drawRuler(ctx: CanvasRenderingContext2D, t: { scale: number; x: number; y: number }, dpr: number, img: DicomImage): void {
    const { a, b } = this.ruler!;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    const [ax, ay, bx, by] = [t.x + a[0] * t.scale, t.y + a[1] * t.scale, t.x + b[0] * t.scale, t.y + b[1] * t.scale];
    ctx.strokeStyle = '#f5b301';
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.moveTo(ax, ay);
    ctx.lineTo(bx, by);
    ctx.stroke();
    for (const [x, y] of [[ax, ay], [bx, by]]) {
      ctx.beginPath();
      ctx.arc(x, y, 3, 0, Math.PI * 2);
      ctx.fillStyle = '#f5b301';
      ctx.fill();
    }
    const [dx, dy] = [b[0] - a[0], b[1] - a[1]];
    const label = img.spacing
      ? `${Math.hypot(dx * img.spacing[1], dy * img.spacing[0]).toFixed(1)} mm`
      : `${Math.round(Math.hypot(dx, dy))} px`;
    ctx.font = '600 13px system-ui, sans-serif';
    const width = ctx.measureText(label).width + 10;
    ctx.fillStyle = 'rgba(0, 0, 0, .7)';
    ctx.fillRect(bx + 8, by - 10, width, 20);
    ctx.fillStyle = '#fff';
    ctx.fillText(label, bx + 13, by + 4);
  }

  protected down(e: PointerEvent): void {
    if (!this.frame) return;
    (e.target as Element).setPointerCapture?.(e.pointerId);
    this.drag = { x: e.clientX, y: e.clientY, button: e.button };
    if (this.tool() === 'measure' && e.button === 0) {
      const p = this.toImage(e);
      this.ruler = { a: p, b: p };
      this.draw();
    }
  }

  protected move(e: PointerEvent): void {
    if (!this.drag || !this.frame) return;
    const [dx, dy] = [e.clientX - this.drag.x, e.clientY - this.drag.y];
    this.drag = { ...this.drag, x: e.clientX, y: e.clientY };
    // Middle or right button always moves the image.
    const tool = this.drag.button === 1 || this.drag.button === 2 ? 'pan' : this.tool();
    if (tool === 'pan') {
      this.pan = { x: this.pan.x + dx, y: this.pan.y + dy };
      this.draw();
    } else if (tool === 'window') {
      const range = Math.max(1, this.frame.max - this.frame.min);
      const k = range / 600;
      this.win.update(w => ({ width: Math.max(1, w.width + dx * k), center: w.center - dy * k }));
      this.repaint();
    } else if (this.ruler) {
      this.ruler = { ...this.ruler, b: this.toImage(e) };
      this.draw();
    }
  }

  protected up(e: PointerEvent): void {
    (e.target as Element).releasePointerCapture?.(e.pointerId);
    this.drag = null;
  }

  /** Zoom towards the pointer. */
  protected wheel(e: WheelEvent): void {
    if (!this.frame) return;
    e.preventDefault();
    const factor = e.deltaY < 0 ? 1.15 : 1 / 1.15;
    const r = this.stage().nativeElement.getBoundingClientRect();
    this.zoomBy(factor, e.clientX - r.left, e.clientY - r.top);
  }

  protected zoomBy(factor: number, cx?: number, cy?: number): void {
    const stage = this.stage().nativeElement;
    const [w, h] = [stage.clientWidth, stage.clientHeight];
    const before = this.zoom();
    const after = Math.min(40, Math.max(0.1, before * factor));
    const [px, py] = [cx ?? w / 2, cy ?? h / 2];
    // Keep the point under the pointer in place: offsets are measured from the stage centre.
    const ratio = after / before;
    this.pan = { x: (this.pan.x - (px - w / 2)) * ratio + (px - w / 2), y: (this.pan.y - (py - h / 2)) * ratio + (py - h / 2) };
    this.zoom.set(after);
    this.draw();
  }

  protected fit(): void {
    this.zoom.set(1);
    this.pan = { x: 0, y: 0 };
    this.draw();
  }

  protected reset(): void {
    const img = this.current()?.image;
    if (!img || !this.frame) return;
    this.win.set((img.colour ? null : img.window) ?? { center: (this.frame.min + this.frame.max) / 2, width: Math.max(1, this.frame.max - this.frame.min) });
    this.inverted.set(false);
    this.ruler = null;
    this.fit();
    this.repaint();
  }

  protected step(by: number): void {
    const img = this.current()?.image;
    if (!img) return;
    this.showFrame((this.frameIndex() + by + img.frames) % img.frames);
  }

  protected togglePlay(): void {
    if (this.playing()) {
      this.stopPlay();
      return;
    }
    this.playing.set(true);
    this.timer = setInterval(() => this.step(1), 100); // 10 frames a second
  }

  private stopPlay(): void {
    if (this.timer) clearInterval(this.timer);
    this.timer = null;
    this.playing.set(false);
  }

  @HostListener('document:keydown', ['$event'])
  protected key(e: KeyboardEvent): void {
    if ((e.target as HTMLElement)?.tagName === 'INPUT') return;
    const img = this.current()?.image;
    const images = this.items().length;
    if (e.key === 'Escape') {
      if (this.help()) this.help.set(false);
      else this.close();
    }
    else if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
      const by = e.key === 'ArrowRight' ? 1 : -1;
      if (img && img.frames > 1) this.step(by);
      else if (images > 1) this.show((this.index() + by + images) % images);
    } else if ((e.key === 'PageDown' || e.key === 'PageUp') && images > 1) {
      this.show((this.index() + (e.key === 'PageDown' ? 1 : -1) + images) % images);
    } else if (e.key === '+' || e.key === '=') this.zoomBy(1.25);
    else if (e.key === '-') this.zoomBy(0.8);
    else if (e.key === '0') this.fit();
    else return;
    e.preventDefault();
  }

  protected close(): void {
    this.router.navigateByUrl(this.returnUrl());
  }

  protected download(id: number): string {
    return attachmentUrl(id) + '?download=1';
  }

  protected modality(img: DicomImage): string {
    return MODALITIES[img.modality] ? this.i18n.t(MODALITIES[img.modality]) : img.modality || 'DICOM';
  }

  protected unsupportedText(what: string): string {
    return what === 'no image'
      ? this.i18n.t('This DICOM file has no image to show.')
      : this.i18n.t('This image uses %s, which the viewer can\'t show yet. Download it to open it in your imaging software.', what);
  }

  protected round(n: number): number {
    return Math.round(n);
  }
}
