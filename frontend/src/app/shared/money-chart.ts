import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { I18n } from '../core/i18n';
import { money, niceStep } from './money';

/** One month of the books: what came in and what went out. */
export interface MoneyMonth {
  month: string;
  income_eur: number;
  expense_eur: number;
}

/** How tall the drawing is in its own units; its width comes from the months. */
const H = 240;
const PAD = { top: 16, right: 8, bottom: 30, left: 56 };
const BAND = 56; // the width one month gets
const GAP = 6; // between the two bars of a month

/**
 * Income against expenses, month by month, as **inline SVG**.
 *
 * Not the off-screen canvas of shared/weight-chart.ts: that one exists to hand
 * a downloadable picture to the lightbox, while this is part of a page that is
 * read and printed. SVG prints at the printer's resolution, scales with the
 * column on a phone, and can say what it is to a screen reader. The strict CSP
 * allows it — x, y, width and fill are attributes, not the inline `style`
 * attribute that is banned — so there is no style= anywhere here and every
 * colour is a class in src/styles.css.
 *
 * The same numbers are in a table under it (pages/accounting-page.ts), which is
 * the version that is read aloud, and what is left if the drawing ever isn't.
 */
@Component({
  selector: 'app-money-chart',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (bars().length) {
      <svg class="money-chart" [attr.viewBox]="'0 0 ' + width() + ' ' + height" role="img"
           [attr.aria-label]="label()" preserveAspectRatio="xMinYMid meet">
        <title>{{ label() }}</title>
        <!-- Gridlines, with what they are worth up the side. -->
        @for (line of grid(); track line.value) {
          <line class="mc-grid" [attr.x1]="pad.left" [attr.x2]="width() - pad.right" [attr.y1]="line.y" [attr.y2]="line.y" />
          <text class="mc-axis" [attr.x]="pad.left - 8" [attr.y]="line.y + 4" text-anchor="end">{{ line.text }}</text>
        }
        @for (b of bars(); track b.month) {
          <!-- Two bars a month: in, then out. A zero month draws nothing but its name. -->
          @if (b.inHeight > 0) {
            <rect class="mc-in" [attr.x]="b.x" [attr.y]="b.inY" [attr.width]="b.w" [attr.height]="b.inHeight" rx="2" />
          }
          @if (b.outHeight > 0) {
            <rect class="mc-out" [attr.x]="b.x + b.w + gap" [attr.y]="b.outY" [attr.width]="b.w" [attr.height]="b.outHeight" rx="2" />
          }
          <text class="mc-axis" [attr.x]="b.x + b.w + gap / 2" [attr.y]="height - 10" text-anchor="middle">{{ b.label }}</text>
        }
        <line class="mc-base" [attr.x1]="pad.left" [attr.x2]="width() - pad.right"
              [attr.y1]="height - pad.bottom" [attr.y2]="height - pad.bottom" />
      </svg>
      <p class="mc-key muted small mb-0">
        <span class="mc-swatch mc-swatch-in" aria-hidden="true"></span> {{ i18n.plural('Income') }}
        <span class="mc-swatch mc-swatch-out ms-3" aria-hidden="true"></span> {{ i18n.plural('Expense', 'Expenses') }}
      </p>
    }
  `,
})
export class MoneyChart {
  protected i18n = inject(I18n);

  readonly months = input<MoneyMonth[]>([]);

  protected readonly height = H;
  protected readonly pad = PAD;
  protected readonly gap = GAP;

  protected width = computed(() => PAD.left + PAD.right + Math.max(1, this.months().length) * BAND);

  /** The top of the scale: a round step above the biggest bar, never 0. */
  private top = computed(() => {
    const most = Math.max(0, ...this.months().flatMap(m => [m.income_eur, m.expense_eur]));
    return most <= 0 ? 1 : niceStep(most / 4) * 4;
  });

  protected grid = computed(() => {
    const top = this.top();
    const step = top / 4;
    return [0, 1, 2, 3, 4].map(i => ({
      value: i,
      y: this.y(i * step),
      // Thousands as "1.2k" so the axis stays narrow; the table below has the cents.
      text: i * step >= 1000 ? (i * step / 1000).toLocaleString(this.i18n.lang(), { maximumFractionDigits: 1 }) + 'k'
        : (i * step).toLocaleString(this.i18n.lang(), { maximumFractionDigits: 0 }),
    }));
  });

  protected bars = computed(() => {
    const base = this.y(0);
    const w = (BAND - GAP) / 2 - 4;
    return this.months().map((m, i) => {
      const x = PAD.left + i * BAND + 4;
      const [inY, outY] = [this.y(m.income_eur), this.y(m.expense_eur)];
      return {
        month: m.month, x, w,
        inY, inHeight: Math.max(0, base - inY),
        outY, outHeight: Math.max(0, base - outY),
        label: this.monthName(m.month),
      };
    });
  });

  protected label = computed(() => {
    const lang = this.i18n.lang();
    const total = (key: 'income_eur' | 'expense_eur') => this.months().reduce((s, m) => s + m[key], 0);
    return this.i18n.t('Income and expenses by month: %s in, %s out',
      money(total('income_eur'), lang), money(total('expense_eur'), lang));
  });

  private y(eur: number): number {
    const plot = H - PAD.top - PAD.bottom;
    return PAD.top + plot - (eur / this.top()) * plot;
  }

  /** «Οκτ» — the short month name the language writes, with the year on January. */
  private monthName(month: string): string {
    const date = new Date(month + '-01T00:00:00'); // local midnight: no time-zone slip
    const name = date.toLocaleDateString(this.i18n.lang(), { month: 'short' });
    return date.getMonth() === 0 ? `${name} ${date.getFullYear()}` : name;
  }
}
