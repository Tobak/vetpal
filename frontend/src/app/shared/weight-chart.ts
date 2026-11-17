import { Component, inject, input, signal } from '@angular/core';
import { Api } from '../core/api';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { Lightbox } from '../core/lightbox';
import { niceStep } from './money';

type Row = Record<string, string | null>;
interface Point { date: string; kg: number; }

/**
 * On a patient's card: a button that draws the weights of the patient's
 * visits over time (a line, the dates to scale) and opens the picture in
 * the lightbox, whose download button saves it as a PNG.
 *
 * It stands in the card's own row of buttons, beside «Print the clinical
 * history» [238]: the two are the same thing asked twice — what this animal's
 * visits say, on paper and as a picture — and the chart was a step away in the
 * visits' toolbar, which a reader had to unfold a list of rows to reach. No
 * icon on it for that reason: the row it is in writes its buttons as words.
 *
 * The weights are asked for **on the click and not before**, which the move
 * makes the rule rather than an optimisation: the button is now drawn on every
 * saved patient's card instead of inside a part that is loaded when it is
 * opened [194], and reading every visit of an animal on the way into its card
 * is exactly the request that rule took away. So the button is never disabled —
 * nothing is known about the weights until it is pressed — and a patient with
 * none gets the amber flash saying so, in place of the old tooltip on a dead
 * button. The load is a foreground one, so the app's own loading screen covers
 * the wait.
 */
@Component({
  selector: 'app-weight-chart',
  template: `
    <button type="button" class="btn btn-outline-secondary" [disabled]="busy()"
            [title]="i18n.t('Weight over time')" (click)="open()">
      {{ i18n.t('Weight chart') }}
    </button>
  `,
})
export class WeightChart {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private flash = inject(Flash);
  private lightbox = inject(Lightbox);

  readonly patientId = input.required<string>();
  readonly patientName = input('');

  /** While the visits are being read, so a second press can't ask twice. */
  protected busy = signal(false);

  /** Every visit of the patient, oldest first (the API gives at most 100 a page), keeping those weighed. */
  private async load(patient: string): Promise<Point[]> {
    const rows: Row[] = [];
    for (let offset = 0; ; offset += PAGE) {
      const r = await this.api.get<{ data: Row[] }>('records/clinical_history',
        { patient_id: patient, sort: 'visit_date', dir: 'asc', offset, limit: PAGE });
      rows.push(...r.data);
      if (r.data.length < PAGE) break;
    }
    return rows.filter(r => r['weight_kg'] != null && r['visit_date'])
      .map(r => ({ date: r['visit_date']!, kg: Number(r['weight_kg']) }));
  }

  protected async open(): Promise<void> {
    this.busy.set(true);
    let points: Point[];
    try {
      points = await this.load(this.patientId());
    } finally {
      this.busy.set(false);
    }
    if (!points.length) {
      this.flash.next(this.i18n.t('No weights recorded yet.'), 'warning');
      return;
    }
    const title = `${this.patientName() ? this.patientName() + ' — ' : ''}${this.i18n.t('Weight (kg)')}`;
    const png = draw(points, title, this.subtitle(points));
    const name = `${this.patientName() || this.patientId()} - ${this.i18n.t('Weight')}.png`.replace(/[\\/:*?"<>|]/g, ' ');
    this.lightbox.show([{ src: png, download: png, filename: name, title }]);
  }

  /** "2025-11-14 – 2026-06-05 · 3 measurements" */
  private subtitle(p: Point[]): string {
    const span = p.length > 1 ? `${p[0].date} – ${p[p.length - 1].date}` : p[0]?.date ?? '';
    return `${span} · ${this.i18n.t(p.length === 1 ? '%d measurement' : '%d measurements', p.length)}`;
  }
}

const PAGE = 100;

/** Picture size in CSS pixels (drawn at twice that for sharp prints) and the plot's margins. */
const W = 960, H = 520, SCALE = 2;
const M = { top: 84, right: 40, bottom: 56, left: 72 };
/**
 * Deliberately **not** the app's theme tokens, which is why these are still
 * written out here: this chart is drawn to a PNG that the clinic saves,
 * prints and puts in a file, so it is a picture rather than a part of the
 * page — a photograph is not re-coloured by a dark screen either, and a dark
 * chart would reach the printer as a black rectangle. The lightbox shows it
 * on its own card in both themes.
 *
 * They are the **light** theme's own values written out, though, so they are
 * re-chosen whenever it is [227] — a picture of a clinic's record printed in
 * last year's greys beside a page in this year's is the one way this can go
 * wrong.
 */
const C = {
  surface: '#ffffff', text: '#0f172a', muted: '#64748b', grid: '#e2e8f0',
  line: '#1e6b52', // the app's teal, dark enough for a data mark on white (6.4:1)
};
const FONT = 'Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';

/** The chart as a PNG data URL. */
function draw(points: Point[], title: string, subtitle: string): string {
  const canvas = document.createElement('canvas');
  canvas.width = W * SCALE;
  canvas.height = H * SCALE;
  const g = canvas.getContext('2d')!;
  g.scale(SCALE, SCALE);
  g.fillStyle = C.surface;
  g.fillRect(0, 0, W, H);

  g.textBaseline = 'alphabetic';
  g.fillStyle = C.text;
  g.font = `600 20px ${FONT}`;
  g.fillText(title, M.left - 40, 36);
  g.fillStyle = C.muted;
  g.font = `14px ${FONT}`;
  g.fillText(subtitle, M.left - 40, 60);

  const plot = { x: M.left, y: M.top, w: W - M.left - M.right, h: H - M.top - M.bottom };

  // Weight axis: round steps around the weights, not from zero (a change of a few hundred grams matters).
  const kgs = points.map(p => p.kg);
  const [lo0, hi0] = [Math.min(...kgs), Math.max(...kgs)];
  const pad = Math.max((hi0 - lo0) * 0.15, 0.5);
  const step = niceStep((hi0 - lo0 + 2 * pad) / 5);
  const lo = Math.max(0, Math.floor((lo0 - pad) / step) * step);
  const hi = Math.ceil((hi0 + pad) / step) * step;
  const y = (kg: number) => plot.y + plot.h - ((kg - lo) / (hi - lo)) * plot.h;

  // Time axis: days to scale, a little air at both ends; a single weighing sits in the middle.
  const days = points.map(p => dayNumber(p.date));
  const [d0, d1] = [days[0], days[days.length - 1]];
  const inset = 24;
  const x = (d: number) => d1 === d0 ? plot.x + plot.w / 2 : plot.x + inset + ((d - d0) / (d1 - d0)) * (plot.w - 2 * inset);

  // Gridlines and weight labels.
  g.lineWidth = 1;
  g.strokeStyle = C.grid;
  g.fillStyle = C.muted;
  g.font = `13px ${FONT}`;
  g.textAlign = 'right';
  g.textBaseline = 'middle';
  const decimals = step < 0.1 ? 2 : step < 1 ? 1 : 0;
  for (let v = lo; v <= hi + step / 2; v += step) {
    const yy = Math.round(y(v)) + 0.5;
    g.beginPath();
    g.moveTo(plot.x, yy);
    g.lineTo(plot.x + plot.w, yy);
    g.stroke();
    g.fillText(v.toFixed(decimals), plot.x - 10, yy);
  }

  // Dates under the axis: each weighing's while they fit, skipping any that would touch the one
  // before; the last date always shows (in place of the one before it if they touch).
  g.textAlign = 'center';
  g.textBaseline = 'top';
  const half = g.measureText('0000-00-00').width / 2 + 6;
  const fits = (i: number, j: number) => Math.abs(x(days[i]) - x(days[j])) >= 2 * half;
  const shown: number[] = [];
  days.forEach((_, i) => {
    if (!shown.length || fits(i, shown[shown.length - 1])) shown.push(i);
  });
  const last = days.length - 1;
  if (shown[shown.length - 1] !== last) {
    while (shown.length > 1 && !fits(last, shown[shown.length - 1])) shown.pop();
    if (fits(last, shown[shown.length - 1])) shown.push(last);
  }
  for (const i of shown) g.fillText(points[i].date, x(days[i]), plot.y + plot.h + 12);

  // The line (2px), then the dots with a ring of the background so they stand out from it.
  g.strokeStyle = C.line;
  g.lineWidth = 2;
  g.lineJoin = g.lineCap = 'round';
  g.beginPath();
  points.forEach((p, i) => (i ? g.lineTo(x(days[i]), y(p.kg)) : g.moveTo(x(days[i]), y(p.kg))));
  g.stroke();
  for (const [i, p] of points.entries()) {
    g.beginPath();
    g.arc(x(days[i]), y(p.kg), 6.5, 0, 2 * Math.PI);
    g.fillStyle = C.surface;
    g.fill();
    g.beginPath();
    g.arc(x(days[i]), y(p.kg), 4.5, 0, 2 * Math.PI);
    g.fillStyle = C.line;
    g.fill();
  }

  // Values on the first, the last, the lightest and the heaviest weighing (all of them when few).
  const labelled = points.length <= 6 ? points.map((_, i) => i)
    : [...new Set([0, points.length - 1, kgs.indexOf(lo0), kgs.indexOf(hi0)])];
  g.fillStyle = C.text;
  g.font = `600 13px ${FONT}`;
  g.textAlign = 'center';
  for (const i of labelled) {
    const yy = y(points[i].kg);
    const above = yy - plot.y > 24;
    g.textBaseline = above ? 'bottom' : 'top';
    g.fillText(points[i].kg.toFixed(2), x(days[i]), above ? yy - 10 : yy + 10);
  }

  return canvas.toDataURL('image/png');
}

/** Days since 1970 of a "YYYY-MM-DD" date (whole days, so time zones don't matter). */
function dayNumber(date: string): number {
  const [y, m, d] = date.split('-').map(Number);
  return Date.UTC(y, m - 1, d) / 86_400_000;
}
