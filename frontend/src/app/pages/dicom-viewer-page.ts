import { Component, DestroyRef, ElementRef, HostListener, computed, effect, inject, signal, untracked, viewChild } from '@angular/core';
import { HttpClient, HttpContext } from '@angular/common/http';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { DicomImage, Frame, parseDicom, renderFrame } from '../core/dicom';
import { safeReturn } from '../core/flash';
import { BACKGROUND } from '../core/loading';
import { I18n } from '../core/i18n';
import { fileUrl as portalFileUrl } from '../portal/portal-data';
import { attachmentUrl } from '../shared/attachments';
import { Icon, Spinner } from '../shared/icons';

interface Item {
  id: number;
  image: DicomImage | null;
  error: string | null;
}

type Tool = 'window' | 'pan' | 'probe' | MarkKind;

/**
 * What can be put on an image. The drag kinds are made in one movement; the
 * click kinds are built a point at a time, which is how a viewer lets you
 * place an angle's arms exactly.
 */
type MarkKind = 'line' | 'roi' | 'ellipse' | 'arrow' | 'text' | 'angle' | 'cobb' | 'polyline';

/** Points to place for each kind; a polyline ends when you double-click. */
const MARK_POINTS: Record<MarkKind, number> = {
  line: 2, roi: 2, ellipse: 2, arrow: 2, text: 1, angle: 3, cobb: 4, polyline: 0,
};

/** The kinds made by dragging rather than by clicking point after point. */
const DRAGGED: MarkKind[] = ['line', 'roi', 'ellipse', 'arrow'];

/** A measurement or a note on the image, in the image's own pixel coordinates. */
interface Mark {
  kind: MarkKind;
  pts: [number, number][];
  /** For a note; empty until it is typed. */
  text?: string;
  /** False while it is still being placed. */
  done: boolean;
}

/**
 * Window presets, as radiology viewers offer them: centre and width in the
 * image's own values. CT is in Hounsfield units, so the numbers mean the same
 * on every scanner; for anything else the image's own window is the preset.
 */
const PRESETS: Record<string, { name: string; center: number; width: number }[]> = {
  CT: [
    { name: 'Soft tissue', center: 50, width: 400 },
    { name: 'Lung', center: -600, width: 1500 },
    { name: 'Bone', center: 400, width: 1800 },
    { name: 'Brain', center: 40, width: 80 },
  ],
};

/** Names of DICOM modalities shown in the viewer (the backend titles files the same way). */
const MODALITIES: Record<string, string> = {
  DX: 'X-ray', CR: 'X-ray', IO: 'Dental X-ray', PX: 'Dental X-ray', US: 'Ultrasound', CT: 'CT', MR: 'MRI',
  RF: 'Fluoroscopy', XA: 'Fluoroscopy', ES: 'Endoscopy',
};

/** Decoded frames kept in memory (a CT of 200 slices would otherwise hold them all). */
const FRAME_CACHE = 24;

/** Images fetched quietly on each side of the one being looked at, so stepping through doesn't wait. */
const PREFETCH = 3;

/** How far PageUp / PageDown jumps, as radiology viewers do, so a long series can be skimmed. */
const PAGE_BY = 10;

/**
 * /viewer?files=12,13,14&return=… — a DICOM study's images (patient files
 * of type DICOM), loaded through the logged-in API and drawn on a canvas.
 * Images are fetched one at a time and only when they are needed: opening a
 * study of 300 slices waits for the first slice, not for all of them, and
 * jumping to slice 200 fetches that one instead of working up to it. The
 * images around the one on screen follow quietly (PREFETCH).
 * Tools: contrast/brightness (drag; on colour images it adjusts the channels), move, measure (mm when the image
 * says its pixel size), chosen with the mouse or with W, M and D as radiology
 * viewers do; wheel zooms, double-click fits; ↑/↓ steps through the images,
 * ←/→ through a loop's frames (or the images, when there is one frame),
 * PageUp/PageDown ten images at a time, Home/End to the ends, Space plays a
 * loop, I inverts, Esc closes. All of that is listed in the instructions
 * panel, opened with ? in the toolbar.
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
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'line'" (click)="tool.set('line')"
                  [title]="i18n.t('Drag between two points to measure.')">{{ i18n.t('Measure') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'polyline'" (click)="tool.set('polyline')"
                  [title]="i18n.t('Click point after point; double-click to finish.')">{{ i18n.t('Path') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'angle'" (click)="tool.set('angle')"
                  [title]="i18n.t('Three clicks: one arm, the corner, the other arm.')">{{ i18n.t('Angle') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'cobb'" (click)="tool.set('cobb')"
                  [title]="i18n.t('Four clicks: two lines, and the angle between them.')">{{ i18n.t('Two lines') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'roi'" (click)="tool.set('roi')"
                  [title]="i18n.t('Drag a box to read the values inside it.')">{{ i18n.t('Area') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'ellipse'" (click)="tool.set('ellipse')"
                  [title]="i18n.t('Drag an ellipse to read the values inside it.')">{{ i18n.t('Ellipse') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'arrow'" (click)="tool.set('arrow')"
                  [title]="i18n.t('Drag to point at something.')">{{ i18n.t('Arrow') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'text'" (click)="tool.set('text')"
                  [title]="i18n.t('Click where the note goes, then type it.')">{{ i18n.t('Note') }}</button>
          <button type="button" class="btn dv-btn" [class.active]="tool() === 'probe'" (click)="tool.set('probe')"
                  [title]="i18n.t('Click or drag to read one pixel.')">{{ i18n.t('Value') }}</button>
        </div>
        @if (marks().length) {
          <button type="button" class="btn btn-sm dv-btn" (click)="clearMarks()">{{ i18n.t('Clear') }}</button>
        }
        <button type="button" class="btn btn-sm dv-btn" (click)="zoomBy(1.25)" [attr.aria-label]="i18n.t('Zoom in')" [title]="i18n.t('Zoom in')">+</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="zoomBy(0.8)" [attr.aria-label]="i18n.t('Zoom out')" [title]="i18n.t('Zoom out')">−</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="fit()">{{ i18n.t('Fit to screen') }}</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="actualSize()" [title]="i18n.t('One image pixel to one screen pixel.')">1:1</button>
        <span class="dv-sep"></span>
        <button type="button" class="btn btn-sm dv-btn" (click)="turn(-90)" [attr.aria-label]="i18n.t('Turn left')" [title]="i18n.t('Turn left')">↺</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="turn(90)" [attr.aria-label]="i18n.t('Turn right')" [title]="i18n.t('Turn right')">↻</button>
        <button type="button" class="btn btn-sm dv-btn" [class.active]="flipX()" (click)="mirror('x')"
                [attr.aria-label]="i18n.t('Mirror across')" [title]="i18n.t('Mirror across')">⇆</button>
        <button type="button" class="btn btn-sm dv-btn" [class.active]="flipY()" (click)="mirror('y')"
                [attr.aria-label]="i18n.t('Mirror down')" [title]="i18n.t('Mirror down')">⇅</button>
        <span class="dv-sep"></span>
        @if (presets().length) {
          <select class="form-select form-select-sm dv-presets" [attr.aria-label]="i18n.t('Window preset')"
                  (change)="applyPreset(presets()[$any($event.target).selectedIndex - 1]); $any($event.target).selectedIndex = 0">
            <option value="" selected>{{ i18n.t('Window preset') }}</option>
            @for (p of presets(); track p.name; let i = $index) {
              <option [value]="i">{{ i18n.t(p.name) }} ({{ round(p.width) }} / {{ round(p.center) }})</option>
            }
          </select>
        }
        <button type="button" class="btn btn-sm dv-btn" [class.active]="inverted()" (click)="inverted.set(!inverted()); repaint()">{{ i18n.t('Invert') }}</button>
        <button type="button" class="btn btn-sm dv-btn" [class.active]="!overlay()" (click)="overlay.set(!overlay())"
                [title]="i18n.t('Hide or show the text over the image.')">{{ i18n.t('Text') }}</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="reset()">{{ i18n.t('Reset') }}</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="saveImage()"
                [title]="i18n.t('Save what is on screen as a PNG.')">{{ i18n.t('Save picture') }}</button>
        <button type="button" class="btn btn-sm dv-btn" (click)="fullScreen()"
                [attr.aria-label]="i18n.t('Full screen')" [title]="i18n.t('Full screen')">⛶</button>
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
             (wheel)="wheel($event)" (dblclick)="doubleClick()" (contextmenu)="$event.preventDefault()">
          <canvas #canvas class="dv-canvas"></canvas>
          @if (current(); as c) {
            @if (c.image && !c.image.unsupported && !c.error && overlay()) {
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
                @if (rot() || flipX() || flipY()) {
                  <span>{{ rot() }}°{{ flipX() ? ' ⇆' : '' }}{{ flipY() ? ' ⇅' : '' }}</span>
                }
                @if (probed(); as p) {
                  <span>{{ i18n.t('value %s at %d, %d', p.text, p.x, p.y) }}</span>
                }
              </div>
            }
            @if (c.error || c.image?.unsupported) {
              <div class="dv-message">
                <p>{{ c.error ?? unsupportedText(c.image!.unsupported!) }}</p>
                <a class="btn btn-sm btn-light" [href]="download(c.id)" download>{{ i18n.t('Download image') }}</a>
              </div>
            }
          }
          <!-- A note's words, typed where it was placed. -->
          @if (typing() !== null) {
            <input class="dv-note form-control form-control-sm" [value]="marks()[typing()!].text ?? ''"
                   [attr.aria-label]="i18n.t('Note')" [attr.placeholder]="i18n.t('Note')"
                   (input)="setText($any($event.target).value)" (keydown.enter)="typing.set(null)"
                   (blur)="typing.set(null)">
          }
          @if (loading()) {
            <div class="dv-message" role="status"><app-spinner /><span class="visually-hidden">{{ i18n.t('Loading images…') }}</span></div>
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
              <dt>{{ i18n.t('Contrast') }} <kbd>W</kbd></dt>
              <dd>{{ i18n.t('Drag: up/down for brightness, left/right for contrast.') }}</dd>
              <dt>{{ i18n.t('Move') }} <kbd>M</kbd></dt>
              <dd>{{ i18n.t('Drag to move the image.') }}</dd>
              <dt>{{ i18n.t('Measure') }} <kbd>D</kbd></dt>
              <dd>{{ i18n.t('Drag between two points to measure.') }} {{ i18n.t('In mm when the image carries its pixel size, otherwise in pixels.') }}
                  {{ i18n.t('Measurements stay on the image; C clears them.') }}</dd>
              <dt>{{ i18n.t('Path') }} <kbd>N</kbd></dt>
              <dd>{{ i18n.t('Click point after point; double-click to finish.') }} {{ i18n.t('It adds the segments up.') }}</dd>
              <dt>{{ i18n.t('Angle') }} <kbd>G</kbd></dt>
              <dd>{{ i18n.t('Three clicks: one arm, the corner, the other arm.') }}</dd>
              <dt>{{ i18n.t('Two lines') }} <kbd>B</kbd></dt>
              <dd>{{ i18n.t('Four clicks: two lines, and the angle between them.') }}
                  {{ i18n.t('For a tibial plateau angle, an axis or a spinal reading.') }}</dd>
              <dt>{{ i18n.t('Ellipse') }} <kbd>Y</kbd></dt>
              <dd>{{ i18n.t('Drag an ellipse to read the values inside it.') }}</dd>
              <dt>{{ i18n.t('Arrow') }} <kbd>J</kbd></dt>
              <dd>{{ i18n.t('Drag to point at something.') }}</dd>
              <dt>{{ i18n.t('Note') }} <kbd>T</kbd></dt>
              <dd>{{ i18n.t('Click where the note goes, then type it.') }}</dd>
              <dt>{{ i18n.t('Area') }} <kbd>E</kbd></dt>
              <dd>{{ i18n.t('Drag a box to read the values inside it.') }} {{ i18n.t('It shows the size, and the smallest, largest and average value.') }}</dd>
              <dt>{{ i18n.t('Value') }} <kbd>P</kbd></dt>
              <dd>{{ i18n.t('Click or drag to read one pixel.') }}</dd>
              <dt>{{ i18n.t('Orientation') }}</dt>
              <dd>{{ i18n.t('R and L turn a quarter, H and V mirror. Reset puts it back.') }}</dd>
              <dt>{{ i18n.t('Window preset') }}</dt>
              <dd>{{ i18n.t('1 to 9 pick from the list; CT presets are in Hounsfield units.') }}</dd>
              <dt>{{ i18n.t('Mouse') }}</dt>
              <dd>{{ i18n.t('Wheel zooms, double-click fits the image to the screen.') }}</dd>
              <dt>{{ i18n.t('Images') }}</dt>
              <dd>{{ i18n.t('↑ ↓ previous and next image, PageUp / PageDown ten at a time, Home / End the first and the last.') }}</dd>
              <dt>{{ i18n.t('Frames') }}</dt>
              <dd>{{ i18n.t('← → one frame of a loop (or one image, when it has a single frame), Space plays and pauses.') }}</dd>
              <dt>{{ i18n.t('Keys') }}</dt>
              <dd>{{ i18n.t('I inverts, + − zoom, 0 fits, A shows actual size, O hides the text, F full screen, Esc closes.') }}</dd>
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
  /**
   * Which world this is standing in: the clinic's own card, or an animal
   * owner reading a study their vet shared with them (`data.portal` on the
   * route). The two are authorized completely differently and neither
   * session can use the other's address for a file, so the page is told
   * rather than left to guess — and the way out follows it.
   */
  private readonly portal = this.route.snapshot.data['portal'] === true;
  private readonly fileUrl = this.portal ? portalFileUrl : attachmentUrl;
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
  private returnUrl = computed(() => safeReturn(this.query().get('return'), this.portal ? '/portal' : '/'));
  /** Turned a quarter at a time, and mirrored, as a radiologist orients a film. */
  protected rot = signal(0);
  protected flipX = signal(false);
  protected flipY = signal(false);
  /** The text in the corners; off to see the image clean. */
  protected overlay = signal(true);
  /** What is under the pointer, with the probe tool: one value, or R G B on a colour image. */
  protected probed = signal<{ x: number; y: number; text: string } | null>(null);
  /** The note being typed, by its place in the marks. */
  protected typing = signal<number | null>(null);
  private pan = { x: 0, y: 0 };
  private frame: Frame | null = null;
  private cache = new Map<string, Frame>();
  private source = document.createElement('canvas'); // the image at its own size, windowed
  private drag: { x: number; y: number; button: number } | null = null;
  /** Measurements on the image, oldest first; the last one is the one being drawn. */
  protected marks = signal<Mark[]>([]);
  private pending = false;
  private timer: ReturnType<typeof setInterval> | null = null;
  private generation = 0;
  /** The request for each image, by id: asked for twice, it is fetched once. */
  private loads = new Map<number, Promise<Item>>();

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

  /**
   * A study: the list of its images at once, then the first one. The rest are
   * fetched as they are looked at, so opening doesn't wait for the whole study.
   */
  private load(ids: number[]): void {
    this.generation++;
    this.loads.clear();
    this.cache.clear();
    this.frame = null;
    this.items.set(ids.map(id => ({ id, image: null, error: null })));
    this.index.set(0);
    this.loading.set(ids.length > 0);
    if (ids.length > 0) void this.show(0);
  }

  /** The image at i, fetched at most once; whoever asks again waits on the same request. */
  private request(id: number): Promise<Item> {
    let pending = this.loads.get(id);
    if (!pending) {
      pending = (async () => {
        try {
          // BACKGROUND: the viewer says what it is doing itself, over the image —
          // the app's loading screen on top of it would hide the study.
          const buffer = await firstValueFrom(this.http.get(this.fileUrl(id),
            { responseType: 'arraybuffer', context: new HttpContext().set(BACKGROUND, true) }));
          return { id, image: parseDicom(buffer), error: null };
        } catch {
          return { id, image: null, error: this.i18n.t('Not a DICOM image the viewer can read.') };
        }
      })();
      this.loads.set(id, pending);
    }

    return pending;
  }

  /** Have image i here, fetching it if needed; null if the study changed while waiting. */
  private async ensure(i: number): Promise<Item | null> {
    const placeholder = this.items()[i];
    if (!placeholder) return null;
    if (placeholder.image || placeholder.error) return placeholder;
    const gen = this.generation;
    const item = await this.request(placeholder.id);
    if (gen !== this.generation || this.items()[i]?.id !== item.id) return null;
    this.items.update(list => list.map((x, j) => (j === i ? item : x)));

    return item;
  }

  /** Show image i, waiting only for that one, then fetch its neighbours quietly. */
  protected async show(i: number): Promise<void> {
    this.stopPlay();
    this.index.set(i);
    this.frameIndex.set(0);
    this.marks.set([]);
    this.probed.set(null);
    let item: Item | null = this.items()[i] ?? null;
    if (item && !item.image && !item.error) {
      // Nothing to draw yet: clear the image before and say it is on its way.
      this.frame = null;
      this.loading.set(true);
      this.repaint();
      const gen = this.generation;
      item = await this.ensure(i);
      if (gen !== this.generation || this.index() !== i) return; // closed, or the user moved on
    }
    this.loading.set(false);
    const img = item?.image;
    if (!img || img.unsupported) {
      this.frame = null;
      this.repaint();
    } else {
      await this.showFrame(0, true);
    }
    void this.prefetch(i);
  }

  /**
   * The images on each side of the one being looked at, nearest first and one
   * at a time, so the next step is already here. Dropped as soon as the user
   * looks at another image, which starts its own.
   */
  private async prefetch(i: number): Promise<void> {
    const gen = this.generation;
    for (let d = 1; d <= PREFETCH; d++) {
      for (const j of [i + d, i - d]) {
        if (gen !== this.generation || this.index() !== i) return;
        const item = this.items()[j];
        if (item && !item.image && !item.error) await this.ensure(j);
      }
    }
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
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      ctx.translate(t.cx, t.cy);
      ctx.rotate((this.rot() * Math.PI) / 180);
      ctx.scale(this.flipX() ? -t.scale : t.scale, this.flipY() ? -t.scale : t.scale);
      ctx.imageSmoothingEnabled = t.scale < 2;
      ctx.drawImage(this.source, -img.columns / 2, -img.rows / 2);
      ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      for (const mark of this.marks()) this.drawMark(ctx, mark, t);
    });
  }

  /**
   * How the image sits on the stage: the scale that fits it (turned a quarter
   * makes its height its width), and the centre it is drawn around. Everything
   * that maps between the image and the screen goes through here, so turning
   * and mirroring it cannot put the measurements somewhere else.
   */
  private transform(w = this.stage().nativeElement.clientWidth, h = this.stage().nativeElement.clientHeight) {
    const img = this.current()!.image!;
    const turned = this.rot() % 180 !== 0;
    const [across, down] = turned ? [img.rows, img.columns] : [img.columns, img.rows];
    const scale = Math.min(w / across, h / down) * this.zoom();

    return { scale, cx: w / 2 + this.pan.x, cy: h / 2 + this.pan.y };
  }

  /** A point on the image (columns, rows) at its place on the stage, in CSS px. */
  private toScreen([ix, iy]: [number, number], t = this.transform()): [number, number] {
    const img = this.current()!.image!;
    const x = (ix - img.columns / 2) * (this.flipX() ? -1 : 1) * t.scale;
    const y = (iy - img.rows / 2) * (this.flipY() ? -1 : 1) * t.scale;
    const a = (this.rot() * Math.PI) / 180;

    return [t.cx + x * Math.cos(a) - y * Math.sin(a), t.cy + x * Math.sin(a) + y * Math.cos(a)];
  }

  /** The other way: where a pointer is, in the image's own pixels. */
  private toImage(e: { clientX: number; clientY: number }): [number, number] {
    const img = this.current()!.image!;
    const r = this.stage().nativeElement.getBoundingClientRect();
    const t = this.transform();
    const [dx, dy] = [e.clientX - r.left - t.cx, e.clientY - r.top - t.cy];
    const a = (-this.rot() * Math.PI) / 180;
    const [x, y] = [dx * Math.cos(a) - dy * Math.sin(a), dx * Math.sin(a) + dy * Math.cos(a)];

    return [
      (x / t.scale) * (this.flipX() ? -1 : 1) + img.columns / 2,
      (y / t.scale) * (this.flipY() ? -1 : 1) + img.rows / 2,
    ];
  }

  /** One measurement over the image: a line with its length, or a box with what is inside it. */
  /** One mark over the image: its shape, then what it measures on a dark plate. */
  private drawMark(ctx: CanvasRenderingContext2D, mark: Mark, t: { scale: number; cx: number; cy: number }): void {
    const pts = mark.pts.map(p => this.toScreen(p, t));
    if (!pts.length) return;
    ctx.strokeStyle = '#f5b301';
    ctx.fillStyle = '#f5b301';
    ctx.lineWidth = 2;
    ctx.beginPath();
    if (mark.kind === 'roi') {
      const [a, b] = pts;
      ctx.rect(Math.min(a[0], b[0]), Math.min(a[1], b[1]), Math.abs(b[0] - a[0]), Math.abs(b[1] - a[1]));
    } else if (mark.kind === 'ellipse') {
      const [a, b] = pts;
      ctx.ellipse((a[0] + b[0]) / 2, (a[1] + b[1]) / 2, Math.abs(b[0] - a[0]) / 2, Math.abs(b[1] - a[1]) / 2, 0, 0, Math.PI * 2);
    } else if (mark.kind === 'cobb') {
      // Two lines that do not meet: the angle between them is what is read.
      for (let i = 0; i + 1 < pts.length; i += 2) {
        ctx.moveTo(pts[i][0], pts[i][1]);
        ctx.lineTo(pts[i + 1][0], pts[i + 1][1]);
      }
    } else if (mark.kind !== 'text') {
      ctx.moveTo(pts[0][0], pts[0][1]);
      for (const [x, y] of pts.slice(1)) ctx.lineTo(x, y);
    }
    ctx.stroke();
    if (mark.kind === 'arrow' && pts.length > 1) this.drawHead(ctx, pts[0], pts[1]);
    if (mark.kind !== 'text') {
      for (const [x, y] of pts) {
        ctx.beginPath();
        ctx.arc(x, y, 3, 0, Math.PI * 2);
        ctx.fill();
      }
    }
    const corner = pts.reduce((best, p) => [Math.max(best[0], p[0]), Math.min(best[1], p[1])], [-Infinity, Infinity]);
    this.label(ctx, this.markLabel(mark), corner[0] + 8, corner[1] - 2);
  }

  /** The head of an arrow, at its second point. */
  private drawHead(ctx: CanvasRenderingContext2D, from: [number, number], to: [number, number]): void {
    const a = Math.atan2(to[1] - from[1], to[0] - from[0]);
    ctx.beginPath();
    ctx.moveTo(to[0], to[1]);
    ctx.lineTo(to[0] - 12 * Math.cos(a - 0.4), to[1] - 12 * Math.sin(a - 0.4));
    ctx.lineTo(to[0] - 12 * Math.cos(a + 0.4), to[1] - 12 * Math.sin(a + 0.4));
    ctx.closePath();
    ctx.fill();
  }

  /** What a mark reads: a length, an angle, the values in an area, or its own words. */
  private markLabel(mark: Mark): string[] {
    const img = this.current()?.image;
    if (!img || mark.pts.length < 2) return mark.kind === 'text' ? [mark.text ?? ''] : [];
    if (mark.kind === 'text') return [mark.text ?? ''];
    if (mark.kind === 'arrow') return [];
    if (mark.kind === 'angle') return mark.pts.length < 3 ? [] : [`${this.cornerAngle(mark.pts).toFixed(1)}°`];
    if (mark.kind === 'cobb') return mark.pts.length < 4 ? [] : [`${this.linesAngle(mark.pts).toFixed(1)}°`];
    if (mark.kind === 'line' || mark.kind === 'polyline') {
      let length = 0;
      for (let i = 0; i + 1 < mark.pts.length; i++) length += this.distance(mark.pts[i], mark.pts[i + 1]);

      return [img.spacing ? `${length.toFixed(1)} mm` : `${Math.round(length)} px`];
    }

    // An area: its size, and the values inside it.
    const [a, b] = mark.pts;
    const [w, h] = [Math.abs(b[0] - a[0]), Math.abs(b[1] - a[1])];
    const size = img.spacing
      ? `${(w * img.spacing[1]).toFixed(1)} × ${(h * img.spacing[0]).toFixed(1)} mm`
      : `${Math.round(w)} × ${Math.round(h)} px`;
    const stats = this.areaStats(mark);

    return stats
      ? [size, `${this.i18n.t('mean')} ${stats.mean.toFixed(1)}`,
        `${this.i18n.t('min')} ${stats.min.toFixed(0)} · ${this.i18n.t('max')} ${stats.max.toFixed(0)}`]
      : [size];
  }

  /** Distance between two image points, in mm when the image says its pixel size. */
  private distance(a: [number, number], b: [number, number]): number {
    const img = this.current()!.image!;
    const [dx, dy] = [b[0] - a[0], b[1] - a[1]];

    return img.spacing ? Math.hypot(dx * img.spacing[1], dy * img.spacing[0]) : Math.hypot(dx, dy);
  }

  /** The angle at the middle point of three, 0–180°. */
  private cornerAngle(pts: [number, number][]): number {
    const [a, v, b] = pts;
    const u = Math.atan2(a[1] - v[1], a[0] - v[0]);
    const w = Math.atan2(b[1] - v[1], b[0] - v[0]);
    const deg = Math.abs(((u - w) * 180) / Math.PI);

    return deg > 180 ? 360 - deg : deg;
  }

  /** The angle between two lines (four points), 0–90°: the Cobb reading. */
  private linesAngle(pts: [number, number][]): number {
    const one = Math.atan2(pts[1][1] - pts[0][1], pts[1][0] - pts[0][0]);
    const two = Math.atan2(pts[3][1] - pts[2][1], pts[3][0] - pts[2][0]);
    const deg = Math.abs(((one - two) * 180) / Math.PI) % 180;

    return deg > 90 ? 180 - deg : deg;
  }

  /**
   * The smallest, largest and average value inside a box or an ellipse; null
   * on a colour image, which has no one value a pixel.
   */
  private areaStats(mark: Mark): { min: number; max: number; mean: number } | null {
    const img = this.current()?.image;
    const grey = this.frame?.grey;
    if (!img || !grey || mark.pts.length < 2) return null;
    const [a, b] = mark.pts;
    const x0 = Math.max(0, Math.floor(Math.min(a[0], b[0])));
    const x1 = Math.min(img.columns, Math.ceil(Math.max(a[0], b[0])));
    const y0 = Math.max(0, Math.floor(Math.min(a[1], b[1])));
    const y1 = Math.min(img.rows, Math.ceil(Math.max(a[1], b[1])));
    const [cx, cy] = [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2];
    const [rx, ry] = [Math.abs(b[0] - a[0]) / 2, Math.abs(b[1] - a[1]) / 2];
    let [min, max, sum, n] = [Infinity, -Infinity, 0, 0];
    for (let y = y0; y < y1; y++) {
      for (let x = x0; x < x1; x++) {
        // An ellipse takes only what is inside it; a box takes the lot.
        if (mark.kind === 'ellipse') {
          if (!rx || !ry) continue;
          const [u, v] = [(x + 0.5 - cx) / rx, (y + 0.5 - cy) / ry];
          if (u * u + v * v > 1) continue;
        }
        const value = grey[y * img.columns + x];
        if (value < min) min = value;
        if (value > max) max = value;
        sum += value;
        n++;
      }
    }

    return n ? { min, max, mean: sum / n } : null;
  }

  /** Lines of text on a dark plate, so they read over any image. */
  private label(ctx: CanvasRenderingContext2D, lines: string[], x: number, y: number): void {
    const shown = lines.filter(line => line !== '');
    if (!shown.length) return;
    ctx.font = '600 13px system-ui, sans-serif';
    const width = Math.max(...shown.map(line => ctx.measureText(line).width)) + 10;
    ctx.fillStyle = 'rgba(0, 0, 0, .7)';
    ctx.fillRect(x, y - 14, width, shown.length * 16 + 4);
    ctx.fillStyle = '#fff';
    shown.forEach((line, i) => ctx.fillText(line, x + 5, y + i * 16));
  }

  /**
   * The mark being placed, if one is — and only while its own tool is still
   * chosen. One left half placed with another tool is ignored, or it would go
   * on following the pointer and swallow what the new tool is doing.
   */
  private placing(): Mark | null {
    const last = this.marks()[this.marks().length - 1];

    return last && !last.done && last.kind === this.markTool() ? last : null;
  }

  private markTool(): MarkKind | null {
    const tool = this.tool();

    return tool === 'window' || tool === 'pan' || tool === 'probe' ? null : tool;
  }

  protected down(e: PointerEvent): void {
    if (!this.frame) return;
    (e.target as Element).setPointerCapture?.(e.pointerId);
    this.drag = { x: e.clientX, y: e.clientY, button: e.button };
    if (e.button !== 0) return;
    const kind = this.markTool();
    if (this.tool() === 'probe') {
      this.readProbe(e);

      return;
    }
    if (!kind) return;
    const p = this.toImage(e);
    // A mark half placed with another tool is abandoned when the tool changes.
    const half = this.placing();
    const open = half && half.kind === kind ? half : null;
    if (half && !open) this.marks.update(list => list.slice(0, -1));
    if (open) {
      // The point that was following the pointer becomes a real one. The last
      // point of an unfinished mark is always the one following the pointer,
      // so it is not counted among those placed.
      const placed = [...open.pts.slice(0, -1), p] as [number, number][];
      const need = MARK_POINTS[kind];
      const done = need > 0 && placed.length >= need;
      this.replaceOpen({ ...open, pts: done ? placed : [...placed, p], done });
    } else {
      const single = MARK_POINTS[kind] === 1;
      this.marks.update(list => [...list, {
        kind,
        pts: single ? [p] : [p, p],
        text: '',
        done: single,
      }]);
    }
    const started = this.placing() ?? this.marks()[this.marks().length - 1];
    if (started?.kind === 'text' && started.done) this.typing.set(this.marks().length - 1);
    this.draw();
  }

  /** Double-click ends a polyline where it is. */
  protected finish(): void {
    const open = this.placing();
    if (!open) return;
    this.replaceOpen({ ...open, pts: open.pts.slice(0, -1), done: true });
    this.draw();
  }

  private replaceOpen(mark: Mark): void {
    this.marks.update(list => list.map((m, i) => (i === list.length - 1 ? mark : m)));
  }

  /**
    * The pixel under the pointer: its own value on a greyscale image (so CT
    * reads in Hounsfield units), or its three channels on a colour one — an
    * ultrasound is often colour, and a probe that said nothing there looked
    * broken.
    */
  private readProbe(e: { clientX: number; clientY: number }): void {
    const img = this.current()?.image;
    const frame = this.frame;
    const [px, py] = this.toImage(e);
    const [x, y] = [Math.floor(px), Math.floor(py)];
    if (!img || !frame || x < 0 || y < 0 || x >= img.columns || y >= img.rows) {
      this.probed.set(null);

      return;
    }
    const at = y * img.columns + x;
    const text = frame.grey
      ? String(Math.round(frame.grey[at] * 10) / 10)
      : frame.rgba
        ? `${frame.rgba[at * 4]} ${frame.rgba[at * 4 + 1]} ${frame.rgba[at * 4 + 2]}`
        : null;
    this.probed.set(text === null ? null : { x, y, text });
  }

  protected move(e: PointerEvent): void {
    const open = this.placing();
    if (!this.frame) return;
    if (this.tool() === 'probe') {
      this.readProbe(e);

      return;
    }
    // A mark being clicked out follows the pointer even with no button down.
    if (open && !DRAGGED.includes(open.kind)) {
      this.replaceOpen({ ...open, pts: [...open.pts.slice(0, -1), this.toImage(e)] as [number, number][] });
      this.draw();

      return;
    }
    if (!this.drag) return;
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
    } else if (tool === 'probe') {
      this.readProbe(e);
    } else if (open) {
      this.replaceOpen({ ...open, pts: [open.pts[0], this.toImage(e)] });
      this.draw();
    }
  }

  protected up(e: PointerEvent): void {
    (e.target as Element).releasePointerCapture?.(e.pointerId);
    this.drag = null;
    const open = this.placing();
    if (open && DRAGGED.includes(open.kind)) {
      this.replaceOpen({ ...open, done: true });
      this.draw();
    }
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

  /** Ends a mark being clicked out, else fits the image as it always did. */
  protected doubleClick(): void {
    if (this.placing()) this.finish();
    else this.fit();
  }

  protected fit(): void {
    this.zoom.set(1);
    this.pan = { x: 0, y: 0 };
    this.draw();
  }

  /** One image pixel to one screen pixel, whatever the screen's density. */
  protected actualSize(): void {
    const img = this.current()?.image;
    const stage = this.stage().nativeElement;
    if (!img) return;
    const turned = this.rot() % 180 !== 0;
    const [across, down] = turned ? [img.rows, img.columns] : [img.columns, img.rows];
    // zoom is a multiple of the fitted scale, so 1:1 is the inverse of that fit.
    this.zoom.set(1 / Math.min(stage.clientWidth / across, stage.clientHeight / down));
    this.pan = { x: 0, y: 0 };
    this.draw();
  }

  /** A quarter turn, and mirroring; the measurements follow the image. */
  protected turn(by: number): void {
    this.rot.set((this.rot() + by + 360) % 360);
    this.draw();
  }

  protected mirror(axis: 'x' | 'y'): void {
    (axis === 'x' ? this.flipX : this.flipY).update(v => !v);
    this.draw();
  }

  /** The presets this image has: Hounsfield ones for CT, else what the image itself says. */
  protected presets(): { name: string; center: number; width: number }[] {
    const img = this.current()?.image;
    if (!img || img.colour) return [];
    const listed = PRESETS[img.modality] ?? [];
    const own = img.window ? [{ name: 'Default', center: img.window.center, width: img.window.width }] : [];
    const full = this.frame
      ? [{ name: 'Full range', center: (this.frame.min + this.frame.max) / 2, width: Math.max(1, this.frame.max - this.frame.min) }]
      : [];

    return [...own, ...listed, ...full];
  }

  /** A preset by its place in the list; the empty choice at the top does nothing. */
  protected applyPreset(preset: { center: number; width: number } | undefined): void {
    if (!preset) return;
    this.win.set({ center: preset.center, width: preset.width });
    this.repaint();
  }

  /** The words of the note being typed. */
  protected setText(text: string): void {
    const at = this.typing();
    if (at === null) return;
    this.marks.update(list => list.map((m, i) => (i === at ? { ...m, text } : m)));
    this.draw();
  }

  protected clearMarks(): void {
    this.marks.set([]);
    this.probed.set(null);
    this.typing.set(null);
    this.draw();
  }

  /** The image as it is on screen, measurements and all, saved as a PNG. */
  protected saveImage(): void {
    const canvas = this.canvasRef().nativeElement;
    const link = document.createElement('a');
    link.href = canvas.toDataURL('image/png');
    link.download = `${this.current()?.id ?? 'image'}.png`;
    link.click();
  }

  protected fullScreen(): void {
    const host = this.stage().nativeElement.closest('.dicom-viewer') ?? this.stage().nativeElement;
    if (document.fullscreenElement) void document.exitFullscreen();
    else void host.requestFullscreen?.();
  }

  protected reset(): void {
    const img = this.current()?.image;
    if (!img || !this.frame) return;
    this.win.set((img.colour ? null : img.window) ?? { center: (this.frame.min + this.frame.max) / 2, width: Math.max(1, this.frame.max - this.frame.min) });
    this.inverted.set(false);
    this.marks.set([]);
    this.probed.set(null);
    this.rot.set(0);
    this.flipX.set(false);
    this.flipY.set(false);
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
    const loop = !!img && !img.unsupported && img.frames > 1;
    // A letter whatever the shift or caps state; the named keys are left as they are.
    const key = e.key.length === 1 ? e.key.toLowerCase() : e.key;
    if (key === 'Escape') {
      if (this.help()) this.help.set(false);
      else if (this.typing() !== null) this.typing.set(null);
      else if (this.placing()) this.finish();
      else this.close();
    } else if (key === 'ArrowRight' || key === 'ArrowLeft') {
      const by = key === 'ArrowRight' ? 1 : -1;
      if (loop) this.step(by);
      else this.wrapTo(by);
    } else if (key === 'ArrowDown' || key === 'ArrowUp') {
      this.wrapTo(key === 'ArrowDown' ? 1 : -1); // images, as a radiology viewer does it
    } else if (key === 'PageDown' || key === 'PageUp') {
      this.jumpBy(key === 'PageDown' ? PAGE_BY : -PAGE_BY);
    } else if (key === 'Home') this.jumpBy(-this.items().length);
    else if (key === 'End') this.jumpBy(this.items().length);
    else if (key === ' ') {
      if (loop) this.togglePlay(); // swallowed either way, or the page scrolls
    } else if (key === 'w') this.tool.set('window');
    else if (key === 'm') this.tool.set('pan');
    else if (key === 'd') this.tool.set('line');
    else if (key === 'e') this.tool.set('roi');
    else if (key === 'y') this.tool.set('ellipse');
    else if (key === 'g') this.tool.set('angle');
    else if (key === 'b') this.tool.set('cobb');
    else if (key === 'n') this.tool.set('polyline');
    else if (key === 'j') this.tool.set('arrow');
    else if (key === 't') this.tool.set('text');
    else if (key === 'p') this.tool.set('probe');
    else if (key === 'i') {
      this.inverted.set(!this.inverted());
      this.repaint();
    } else if (key === 'r') this.turn(90);
    else if (key === 'l') this.turn(-90);
    else if (key === 'h') this.mirror('x');
    else if (key === 'v') this.mirror('y');
    else if (key === 'o') {
      this.overlay.update(on => !on);
    } else if (key === 'c') this.clearMarks();
    else if (key === 'f') this.fullScreen();
    else if (key === 'a') this.actualSize();
    else if (key >= '1' && key <= '9') {
      const preset = this.presets()[Number(key) - 1];
      if (preset) this.applyPreset(preset);
    } else if (key === '+' || key === '=') this.zoomBy(1.25);
    else if (key === '-') this.zoomBy(0.8);
    else if (key === '0') this.fit();
    else return;
    e.preventDefault();
  }

  /** The next or previous image, round again at the ends. */
  private wrapTo(by: number): void {
    const images = this.items().length;
    if (images > 1) void this.show((this.index() + by + images) % images);
  }

  /** Further along the study, stopping at the first and the last image. */
  private jumpBy(by: number): void {
    const images = this.items().length;
    if (images > 1) void this.show(Math.min(images - 1, Math.max(0, this.index() + by)));
  }

  protected close(): void {
    this.router.navigateByUrl(this.returnUrl());
  }

  protected download(id: number): string {
    return this.fileUrl(id) + '?download=1';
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
