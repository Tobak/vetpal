import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { niceStep } from './money';

/** One line of a stay's monitoring sheet, as the report hands it over. */
export interface VitalsRow {
  checked_at: string;
  temperature_c?: string | number | null;
  pulse_bpm?: string | number | null;
  respiration_bpm?: string | number | null;
  spo2_pct?: string | number | null;
  weight_kg?: string | number | null;
}

/**
 * The vitals of one stay over its own hours, as **inline SVG**.
 *
 * Not the off-screen canvas of shared/weight-chart.ts, for the reason
 * shared/money-chart.ts gives: that one exists to hand a downloadable picture
 * to the lightbox, while this is part of a sheet that is **printed**. SVG
 * reaches the paper at the printer's own resolution, scales with the column on
 * a phone and can say what it is to a screen reader. The strict CSP allows it
 * because every geometric figure here is an *attribute* — there is no `style=`
 * anywhere in this file and every colour is a class in src/styles.css.
 *
 * **A panel per vital, on one shared time axis.** A temperature in °C and a
 * pulse in bpm share no honest axis, so each has its own scale and its own
 * gridlines; what they do share is the hours, worked out once over every point
 * of every panel, so a spike at 04:00 lines up down the page. The axis is
 * **hours to scale** and not one step per check: the gap between the last
 * round of a night and the first of a morning is a real gap and shows as one.
 *
 * There are **no reference ranges** behind the lines. They differ by species,
 * by age and by how frightened the animal is, VetPal holds none, and a band
 * printed on a clinical document would read as the app standing behind
 * figures it had invented. The one range the app does state is the oximeter's,
 * in that field's own hint, where a reader is typing the number in.
 *
 * Every panel is titled by the table definitions (`meta.fieldLabel`) and
 * counted by strings the app already has, so this file has no words of its own
 * to translate twice. The sheet's own table under it (pages/hospital-report-page.ts)
 * is the same figures said in numbers — the version that is read aloud, and
 * what is left if the drawing ever isn't.
 */
@Component({
  selector: 'app-vitals-chart',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @for (p of panels(); track p.field) {
      <figure class="vitals-panel">
        <figcaption class="vc-title">{{ p.label }} <span class="muted">{{ p.span }}</span></figcaption>
        <div class="vitals-box">
          <svg class="vitals-chart" [attr.viewBox]="'0 0 ' + width + ' ' + p.height" role="img"
               [attr.aria-label]="p.aria" preserveAspectRatio="xMidYMid meet">
            <title>{{ p.aria }}</title>
            <!-- What the gridlines are worth, up the side. -->
            @for (g of p.grid; track g.value) {
              <line class="vc-grid" [attr.x1]="pad.left" [attr.x2]="width - pad.right"
                    [attr.y1]="g.y" [attr.y2]="g.y" />
              <text class="vc-axis" [attr.x]="pad.left - 6" [attr.y]="g.y + 3.5" text-anchor="end">{{ g.text }}</text>
            }
            <!-- The readings: a line through them, then the dots, each ringed
                 in the page's own background so it stands off the line. -->
            @if (p.line) {
              <polyline class="vc-line" [attr.points]="p.line" />
            }
            @for (d of p.dots; track d.at) {
              <circle class="vc-ring" [attr.cx]="d.x" [attr.cy]="d.y" r="4" />
              <circle class="vc-dot" [attr.cx]="d.x" [attr.cy]="d.y" r="2.4" />
            }
            <!-- The first, the last, the lowest and the highest figure, written
                 out: the ones a reader looks for and would otherwise read off
                 the axis by eye. All of them where there are few. -->
            @for (v of p.values; track v.at) {
              <text class="vc-value" [attr.x]="v.x" [attr.y]="v.y" text-anchor="middle">{{ v.text }}</text>
            }
            <!-- The hours, under the last panel only: they are the same hours
                 for every panel above it. -->
            @if (p.last) {
              @for (t of times(); track t.x) {
                <text class="vc-axis" [attr.x]="t.x" [attr.y]="p.height - 13" text-anchor="middle">{{ t.day }}</text>
                <text class="vc-axis" [attr.x]="t.x" [attr.y]="p.height - 3" text-anchor="middle">{{ t.hour }}</text>
              }
            }
            <line class="vc-base" [attr.x1]="pad.left" [attr.x2]="width - pad.right"
                  [attr.y1]="base" [attr.y2]="base" />
          </svg>
        </div>
      </figure>
    }
  `,
})
export class VitalsChart {
  private i18n = inject(I18n);
  private meta = inject(Meta);

  readonly checks = input<VitalsRow[]>([]);

  protected readonly width = W;
  protected readonly pad = PAD;
  protected readonly base = PANEL_H - PAD.bottom;

  /** Every reading of every vital, in the ward's own order, with its moment. */
  private series = computed(() => VITALS.map(field => ({
    field,
    points: this.checks().map(r => ({ at: moment(r.checked_at), value: number(r[field]) }))
      .filter((p): p is Point => p.at !== null && p.value !== null)
      .sort((a, b) => a.at - b.at),
  })).filter(s => s.points.length > 0));

  /**
   * The hours every panel is drawn against: the first and the last reading of
   * the whole sheet, so the panels line up with each other and a vital that
   * was only taken twice sits where those two hours actually were.
   */
  private span = computed(() => {
    const all = this.series().flatMap(s => s.points.map(p => p.at));

    return all.length ? { from: Math.min(...all), to: Math.max(...all) } : null;
  });

  /** Where a moment is drawn. One single moment sits in the middle of the panel. */
  private x(at: number): number {
    const span = this.span();
    const plot = W - PAD.left - PAD.right;
    if (!span || span.to === span.from) return PAD.left + plot / 2;

    return PAD.left + INSET + ((at - span.from) / (span.to - span.from)) * (plot - 2 * INSET);
  }

  protected panels = computed(() => {
    const series = this.series();

    return series.map((s, i) => {
      const last = i === series.length - 1;
      const height = PANEL_H + (last ? AXIS_H : 0);
      const field = s.field;
      const decimals = this.decimals(field);
      const values = s.points.map(p => p.value);
      const [lowest, highest] = [Math.min(...values), Math.max(...values)];

      // The panel is **the readings with a little air**, and not the readings
      // rounded out to the nearest gridlines: a pulse of 60-132 snapped to a
      // round step starts the axis at zero, and the worst night of a stay is
      // then a flat line across the top of it. The gridlines are laid inside
      // that instead, on round numbers, and both ends are held to what the
      // column itself can hold (the Registry's own min and max) — so the
      // oxygen panel never draws air above 100%.
      const unit = 10 ** -decimals;
      const pad = Math.max((highest - lowest) * 0.2, unit * 5);
      const column = this.meta.table('hospital_entries')?.fields[field];
      const lo = Math.max(lowest - pad, column?.min ?? -Infinity);
      const hi = Math.min(highest + pad, column?.max ?? Infinity);
      const step = axisStep((hi - lo) / 5, unit);
      const plot = PANEL_H - PAD.top - PAD.bottom;
      const y = (v: number) => PAD.top + plot - ((v - lo) / (hi - lo)) * plot;

      const grid: { value: number; y: number; text: string }[] = [];
      const gridDecimals = Number.isInteger(step) ? 0 : decimals;
      for (let v = Math.ceil(lo / step - 1e-9) * step; v <= hi + 1e-9; v += step) {
        grid.push({ value: v, y: round(y(v)), text: this.figure(v, gridDecimals) });
      }

      const dots = s.points.map(p => ({ at: p.at, x: round(this.x(p.at)), y: round(y(p.value)) }));
      // The lowest and the highest reading are named by **position**, so two
      // identical readings never both claim the label.
      const named = s.points.length <= 6
        ? s.points.map((_, n) => n)
        : [...new Set([0, s.points.length - 1, values.indexOf(lowest), values.indexOf(highest)])];

      return {
        field, last, height, grid, dots,
        label: this.meta.fieldLabel('hospital_entries', field),
        // Two readings make a line; one is a dot and nothing else.
        line: s.points.length > 1 ? dots.map(d => `${d.x},${d.y}`).join(' ') : '',
        // Written out left to right, and any that would be written over the
        // one before it dropped: four checks in one night are four dots a
        // millimetre apart, and four figures on top of each other say less
        // than none would.
        values: thin(named.map(n => {
          const above = dots[n].y - PAD.top > 14;

          return {
            at: s.points[n].at, x: dots[n].x,
            y: round(above ? dots[n].y - 7 : dots[n].y + 12),
            text: this.figure(s.points[n].value, decimals),
          };
        }).sort((a, b) => a.x - b.x), v => v.text.length * 2.6 + 3),
        // «38,2 – 39,4», or the one figure where there is one.
        span: lowest === highest
          ? this.figure(lowest, decimals)
          : `${this.figure(lowest, decimals)} – ${this.figure(highest, decimals)}`,
        aria: [this.meta.fieldLabel('hospital_entries', field),
          lowest === highest ? this.figure(lowest, decimals)
            : `${this.figure(lowest, decimals)} – ${this.figure(highest, decimals)}`,
          this.i18n.t(s.points.length === 1 ? '%d measurement' : '%d measurements', s.points.length),
        ].join(' · '),
      };
    });
  });

  /**
   * The hours under the last panel: every check's while they fit, each one
   * dropped that would touch the one before it, and the last hour always
   * drawn — the two ends of a stay are what the axis is read by.
   *
   * The day is left off where the whole sheet is one day: «20:00» under a
   * column whose own heading already says which day it was.
   */
  protected times = computed(() => {
    const span = this.span();
    if (!span) return [];
    const ats = [...new Set(this.series().flatMap(s => s.points.map(p => p.at)))].sort((a, b) => a - b);
    const oneDay = new Date(span.from).toDateString() === new Date(span.to).toDateString();
    const all = ats.map(at => {
      const when = new Date(at);

      return {
        x: round(this.x(at)),
        day: oneDay ? '' : when.toLocaleDateString(this.i18n.lang(), { day: 'numeric', month: 'short' }),
        hour: `${String(when.getHours()).padStart(2, '0')}:${String(when.getMinutes()).padStart(2, '0')}`,
      };
    });

    // No text measuring in SVG, so a label's width is estimated from its own
    // length — which is what the thinning needs and all it needs: a label a
    // little narrower than its box only leaves air.
    return thin(all, t => Math.max(t.day.length, t.hour.length) * 3.2 + 4);
  });

  /** A figure as the reader's language writes one: «38,5», «24,30», «96». */
  private figure(value: number, decimals: number): string {
    return value.toLocaleString(this.i18n.lang(),
      { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
  }

  /** How many decimals the column itself keeps (the Registry's 'decimals'). */
  private decimals(field: string): number {
    return this.meta.table('hospital_entries')?.fields[field]?.decimals ?? 0;
  }
}

/** The vitals of a check that are a number over time, in the ward's own order. */
const VITALS = ['temperature_c', 'pulse_bpm', 'respiration_bpm', 'spo2_pct', 'weight_kg'] as const;

/** A panel's size in its own units; the width is shared by all of them, so they line up. */
const W = 720;
const PANEL_H = 118;
/** What the last panel is given underneath for the hours. */
const AXIS_H = 26;
const PAD = { top: 14, right: 12, bottom: 14, left: 52 };
/** A little air at both ends, so the first and the last dot are not on the frame. */
const INSET = 18;

interface Point {
  at: number;
  value: number;
}

/**
 * A round step of at least `raw` that is also a whole number of `unit` — the
 * smallest amount the column itself can hold. Without the second half a pulse
 * would be gridlined every 0.5 bpm and a temperature every 0.25 °C, and each
 * label would then be a rounded version of a line that was drawn somewhere
 * else.
 */
function axisStep(raw: number, unit: number): number {
  let step = Math.max(niceStep(raw), unit);
  // niceStep's 2.5 is the only candidate that can miss the unit; the next one up
  // (5 of the same base) is always a multiple of it.
  if (Math.abs(step / unit - Math.round(step / unit)) > 1e-9) step = niceStep(step * 1.01);

  return step;
}

/** A stored "YYYY-MM-DD HH:MM:SS" as a moment, or null for anything else. */
function moment(value: string | null | undefined): number | null {
  if (!value) return null;
  const at = new Date(value.replace(' ', 'T')).getTime();

  return isNaN(at) ? null : at;
}

/** A stored figure as a number: the decimals arrive as strings, the counts as numbers. */
function number(value: string | number | null | undefined): number | null {
  if (value === null || value === undefined || value === '') return null;
  const n = Number(value);

  return isNaN(n) ? null : n;
}

/**
 * The labels that fit, left to right: the first one, then each that does not
 * touch the one kept before it — and **always the last**, which is one end of
 * what the panel is read by, the one before it giving way if it has to.
 *
 * One rule for the figures on the readings and for the hours under them: both
 * are text at a point on the same axis, and two different kinds of crowding
 * would only be two things to get wrong.
 */
function thin<T extends { x: number }>(all: T[], half: (t: T) => number): T[] {
  if (!all.length) return [];
  const fits = (a: T, b: T) => Math.abs(a.x - b.x) >= half(a) + half(b);
  const shown: T[] = [];
  for (const t of all) {
    if (!shown.length || fits(t, shown[shown.length - 1])) shown.push(t);
  }
  const end = all[all.length - 1];
  if (shown[shown.length - 1] !== end) {
    while (shown.length > 1 && !fits(end, shown[shown.length - 1])) shown.pop();
    if (fits(end, shown[shown.length - 1])) shown.push(end);
  }

  return shown;
}

/** Half a unit is as fine as this drawing gets, and keeps the markup short. */
function round(n: number): number {
  return Math.round(n * 10) / 10;
}
