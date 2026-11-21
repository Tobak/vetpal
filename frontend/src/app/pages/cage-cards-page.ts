import { Component, effect, inject, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { Auth } from '../core/auth';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { QrCode, cageLink } from '../shared/qr-code';

interface Card {
  id: string;
  name: string;
  kind: string;
}

/**
 * /cage-cards — the cards that go on the cages [449], six to an A4 sheet with
 * a dashed line to cut along: the practice, the cage's name and kind, and the
 * code that opens whoever is in it (pages/cage-scan-page.ts). `?id=` prints
 * one cage's card, for a new cage or a card that got wet; without it, every
 * cage the clinic has.
 *
 * The code is the cage's address in this app and nothing else — no animal,
 * no clinic, no token — so a card is printed once and outlives every stay,
 * and a photo of it opens nothing for anybody not signed in to this clinic.
 */
@Component({
  selector: 'app-cage-cards-page',
  imports: [RouterLink, QrCode],
  template: `
    <div class="toolbar no-print">
      <h1 class="h3">{{ i18n.t('Cage cards') }}</h1>
      <div class="d-flex flex-wrap gap-2 align-items-center ms-auto">
        <button type="button" class="btn btn-primary btn-sm" [disabled]="!cards().length" (click)="print()">{{ i18n.t('Print') }}</button>
        @if (one()) {
          <a class="btn btn-outline-secondary btn-sm" routerLink="/cage-cards">{{ i18n.t('Every cage’s card') }}</a>
        }
        <a class="btn btn-outline-secondary btn-sm" routerLink="/records/cages">{{ meta.tableLabel('cages') }}</a>
      </div>
    </div>

    @if (loaded() && !cards().length) {
      <p class="muted">{{ i18n.t('No cages yet. Add the clinic’s cages, then print their cards here.') }}</p>
    }

    @if (cards().length) {
      <article class="sheet cage-cards">
        @for (c of cards(); track c.id) {
          <section class="cage-card">
            <p class="cage-card-practice">{{ auth.user()?.clinic }}</p>
            <p class="cage-card-name">{{ c.name }}</p>
            @if (c.kind) { <p class="cage-card-kind">{{ c.kind }}</p> }
            <app-qr-code class="cage-card-code" [text]="link(c.id)" [label]="c.name" />
            <p class="cage-card-how">{{ i18n.t('Scan for the hospitalization sheet') }}</p>
          </section>
        }
      </article>
    }
  `,
})
export class CageCardsPage {
  protected i18n = inject(I18n);
  protected meta = inject(Meta);
  protected auth = inject(Auth);
  private api = inject(Api);
  private query = toSignal(inject(ActivatedRoute).queryParamMap, { requireSync: true });

  protected cards = signal<Card[]>([]);
  protected loaded = signal(false);
  protected one = signal(false);

  constructor() {
    effect(() => {
      const id = this.query().get('id');
      untracked(() => this.load(id));
    });
  }

  protected link(id: string): string {
    return cageLink(id);
  }

  protected print(): void {
    window.print();
  }

  private async load(id: string | null): Promise<void> {
    this.loaded.set(false);
    this.one.set(id !== null);
    const kind = this.meta.table('cages')?.fields['kind'];
    const card = (row: Record<string, unknown>): Card => ({
      id: String(row['cage_id']),
      name: String(row['name'] ?? ''),
      kind: kind && row['kind'] ? this.meta.enumLabel(kind, String(row['kind'])) : '',
    });
    try {
      if (id !== null) {
        const r = await this.api.get<{ data: Record<string, unknown> }>(`records/cages/${encodeURIComponent(id)}`);
        this.cards.set([card(r.data)]);
      } else {
        // A hundred is the list's own page and more cages than any ward has.
        const r = await this.api.get<{ data: Record<string, unknown>[] }>('records/cages', { limit: 100, sort: 'name', dir: 'asc' });
        this.cards.set(r.data.map(card));
      }
    } catch {
      this.cards.set([]);
    } finally {
      this.loaded.set(true);
    }
  }
}
