import { Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api } from '../core/api';
import { I18n } from '../core/i18n';
import { Meta } from '../core/meta';
import { PET_GOV_INFO_URL, PET_GOV_URL } from '../core/pet-gov';
import { Icon } from './icons';
import { Section } from './section';

type Row = Record<string, string | null>;
/** A record as the API shows it: its row, and the names of the records it links to. */
interface Shown { data: Row; labels: Record<string, Record<string, string>> }

/** One line of the summary: its label, the value as pet.gov.gr wants it typed, and where to fill it in if missing. */
interface Line { label: string; value: string; missing?: { table: string; id: string } }

/**
 * On a patient's card: what the National Companion Animal Registry
 * (pet.gov.gr) asks for when a vet registers the animal, ready to copy —
 * the owner's ΑΦΜ first, since there it fills in the rest of the owner's
 * details from the tax registry. The registry allows no connection with
 * other software, so nothing is sent: the vet copies and pastes.
 */
@Component({
  selector: 'app-pet-gov-summary',
  imports: [Icon, RouterLink, Section],
  template: `
    @if (lines(); as l) {
      <!-- An ordinary folding part of the card [293] and no longer a
           «details»: it is read where the parts above it are read, so it
           unfolds and brings itself into view the way they do, and what is
           missing rides its headline as an amber pill. -->
      <div class="petgov mb-3">
      <app-section [heading]="i18n.t('For pet.gov.gr')" [key]="patientId()"
                   [badge]="missingCount() ? i18n.t('%d missing', missingCount()) : ''">
        <p class="muted small mt-2 mb-2">{{ i18n.t('What the National Companion Animal Registry asks for, ready to copy. There, type the owner’s VAT number first: their name and ID come from the tax registry.') }}</p>
        @for (group of l; track group.title) {
          <h3 class="h6 mt-3 mb-1">{{ group.title }}</h3>
          <dl class="petgov-lines mb-0">
            @for (line of group.lines; track line.label) {
              <dt>{{ line.label }}</dt>
              <dd>
                @if (line.value) {
                  <span class="petgov-value">{{ line.value }}</span>
                  <button type="button" class="icon-btn" [title]="i18n.t('Copy')" [attr.aria-label]="i18n.t('Copy') + ' ' + line.label"
                          (click)="copy(line.value, line.label)"><app-icon [name]="copied() === line.label ? 'check' : 'copy'" /></button>
                } @else if (line.missing) {
                  <span class="text-warning-emphasis">{{ i18n.t('Missing') }}</span> ·
                  <a [routerLink]="['/records', line.missing.table, line.missing.id]">{{ i18n.t('Add it') }}</a>
                } @else {
                  <span class="muted">—</span>
                }
              </dd>
            }
          </dl>
        }
        <div class="d-flex flex-wrap gap-2 mt-3">
          <button type="button" class="btn btn-outline-secondary btn-sm" (click)="copy(allText(), 'all')">
            <app-icon [name]="copied() === 'all' ? 'check' : 'copy'" /> {{ copied() === 'all' ? i18n.t('Copied') : i18n.t('Copy all') }}
          </button>
          <a class="btn btn-outline-primary btn-sm" [href]="petGovUrl" target="_blank" rel="noopener">{{ i18n.t('Open pet.gov.gr') }} ↗</a>
          <a class="small align-self-center" [href]="petGovInfoUrl" target="_blank" rel="noopener">{{ i18n.t('About the service') }}</a>
        </div>
      </app-section>
      </div>
    }
  `,
})
export class PetGovSummary {
  protected i18n = inject(I18n);
  private meta = inject(Meta);
  private api = inject(Api);

  readonly patientId = input.required<string>();
  /**
   * The animal as the card already read it — its row and the names of what it
   * links to. Handed in rather than asked for again: this block sits on the
   * patient's card and nowhere else, and the card has just loaded exactly
   * this. It used to make the same request a second time.
   */
  readonly row = input.required<Shown>();
  protected readonly petGovUrl = PET_GOV_URL;
  protected readonly petGovInfoUrl = PET_GOV_INFO_URL;
  /** The label of what was just copied (its button shows a tick for a moment). */
  protected copied = signal<string | null>(null);

  private owner = signal<Row | null>(null);
  /**
   * Whether the owner has been read (they may have none). Nothing is drawn
   * until then — the animal's half is here from the start now, and half the
   * lines with «Λείπει» against them, under a badge counting them, is a
   * wrong answer rather than an early one.
   */
  private ready = signal(false);

  /**
   * Whose animal it is, off the row the card handed in. A computed and not the
   * row itself: the row is a new object after every save, and the effect would
   * then fetch the same owner again for a change of microchip number.
   */
  private ownerId = computed(() => this.row().data['owner_id'] ?? null);

  constructor() {
    effect(() => {
      const ownerId = this.ownerId();
      untracked(() => this.loadOwner(ownerId));
    });
  }

  /** The owner's own row: their ΑΦΜ and address are on it and on no label. */
  private async loadOwner(ownerId: string | null): Promise<void> {
    this.ready.set(false);
    this.owner.set(ownerId ? (await this.api.get<{ data: Row }>(`records/owners/${encodeURIComponent(ownerId)}`, {}, true)).data : null);
    this.ready.set(true);
  }

  /** The owner's lines, then the animal's, labelled as in the rest of VetPal. */
  protected lines = computed<{ title: string; lines: Line[] }[] | null>(() => {
    const p = this.ready() ? this.row() : null;
    if (!p) return null;
    const o = this.owner() ?? {};
    const d = p.data;
    const field = (table: string, name: string) => this.meta.fieldLabel(table, name);
    const choice = (name: string) => {
      const f = this.meta.table('patients')?.fields[name];
      return f && d[name] ? this.meta.enumLabel(f, d[name]!) : '';
    };
    const ownerLink = d['owner_id'] ? { table: 'owners', id: d['owner_id'] } : undefined;
    const patientLink = { table: 'patients', id: this.patientId() };
    return [
      {
        title: this.i18n.t('Owner'),
        lines: [
          { label: field('owners', 'vat_number'), value: o['vat_number'] ?? '', missing: ownerLink },
          { label: field('owners', 'name'), value: o['name'] ?? '' },
          { label: field('owners', 'phone'), value: o['phone'] ?? '' },
          { label: field('owners', 'landline'), value: o['landline'] ?? '' },
          { label: field('owners', 'email'), value: o['email'] ?? '' },
          { label: field('owners', 'address'), value: o['address'] ?? '' },
          { label: field('owners', 'municipality'), value: o['municipality'] ?? '' },
          { label: field('owners', 'postal_code'), value: o['postal_code'] ?? '' },
        ],
      },
      {
        title: this.i18n.t('Animal'),
        lines: [
          // Law 4830/2021, art. 4 par. 3 — the registry's order.
          { label: field('patients', 'microchip'), value: d['microchip'] ?? '', missing: patientLink },
          { label: field('patients', 'passport_number'), value: d['passport_number'] ?? '' },
          { label: field('patients', 'species_id'), value: p.labels['species_id']?.[d['species_id'] ?? ''] ?? '' },
          { label: field('patients', 'sex'), value: choice('sex') },
          { label: field('patients', 'color'), value: d['color'] ?? '' },
          { label: field('patients', 'breed_id'), value: p.labels['breed_id']?.[d['breed_id'] ?? ''] ?? '' },
          { label: field('patients', 'breed_note'), value: d['breed_note'] ?? '' },
          { label: field('patients', 'date_of_birth'), value: d['date_of_birth'] ?? '' },
          { label: field('patients', 'mother_microchip'), value: d['mother_microchip'] ?? '' },
          { label: field('patients', 'name'), value: d['name'] ?? '' },
          ...(d['died_on'] ? [{ label: field('patients', 'died_on'), value: d['died_on'] }] : []),
          { label: field('patients', 'serious_disease'), value: choice('serious_disease') },
          ...(d['serious_disease'] === 'other' ? [{ label: field('patients', 'serious_disease_other'), value: d['serious_disease_other'] ?? '' }] : []),
          ...(d['serious_disease'] ? [{ label: field('patients', 'disease_tested_on'), value: d['disease_tested_on'] ?? '', missing: patientLink }] : []),
          ...(d['serious_disease'] === 'leishmaniasis'
            ? [{ label: field('patients', 'antibody_titer'), value: d['antibody_titer'] ?? '', missing: patientLink }] : []),
          { label: field('patients', 'rabies_vaccinated_on'), value: d['rabies_vaccinated_on'] ?? '' },
          { label: field('patients', 'sterilized'), value: choice('sterilized') },
          // Yes: the date it was sterilized; No: the ΕΦΑΓΥΖΣ sample instead.
          ...(d['sterilized'] === 'yes'
            ? [{ label: field('patients', 'sterilized_on'), value: d['sterilized_on'] ?? '', missing: patientLink }] : []),
          ...(d['sterilized'] === 'no' ? [
            { label: field('patients', 'sample_sent_on'), value: d['sample_sent_on'] ?? '', missing: patientLink },
            { label: field('patients', 'sample_code'), value: d['sample_code'] ?? '', missing: patientLink },
          ] : []),
          { label: field('patients', 'hereditary_conditions'), value: d['hereditary_conditions'] ?? '' },
          { label: field('patients', 'mutilated'), value: choice('mutilated') },
          { label: field('patients', 'special_features'), value: d['special_features'] ?? '' },
          { label: field('patients', 'special_role'), value: choice('special_role') },
          ...(d['special_role'] === 'breeding'
            ? [{ label: field('patients', 'breeding_approval'), value: d['breeding_approval'] ?? '', missing: patientLink }] : []),
        ],
      },
    ];
  });

  /** Lines that pet.gov.gr needs and VetPal doesn't have yet (the owner's ΑΦΜ, the microchip). */
  protected missingCount = computed(() => (this.lines() ?? []).flatMap(g => g.lines).filter(l => !l.value && l.missing).length);

  /** Every filled-in line, "Label: value", for pasting into a note or an email. */
  protected allText = computed(() => (this.lines() ?? [])
    .map(g => [g.title, ...g.lines.filter(l => l.value).map(l => `${l.label}: ${l.value}`)].join('\n')).join('\n\n'));

  protected async copy(text: string, label: string): Promise<void> {
    if (await copyText(text)) {
      this.copied.set(label);
      setTimeout(() => this.copied() === label && this.copied.set(null), 1500);
    }
  }
}

/** Copy to the clipboard; where the Clipboard API isn't allowed (a plain http:// address), the older way. */
async function copyText(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    const ok = document.execCommand('copy');
    area.remove();
    return ok;
  }
}
