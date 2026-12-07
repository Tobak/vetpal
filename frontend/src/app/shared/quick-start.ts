import { Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { Flash } from '../core/flash';
import { I18n, onLanguageChange } from '../core/i18n';
import { Meta } from '../core/meta';
import { Icon } from './icons';

/** What GET /quick-start answers: the steps done, and how much each list would add now. */
interface QuickStartState {
  steps: Record<string, boolean>;
  kits: Record<Kit, number>;
}

type Kit = 'materials' | 'services' | 'breeds';

/** One line of the card: what to do, why, and where it is done. */
interface Step {
  key: string;
  title: string;
  text: string;
  links: { label: string; to: string; fragment?: string }[];
  /** A list it can add from here, in the page's language. */
  kit?: Kit;
  /** Ticked off by nothing the server can see: a pointer, not a task. */
  info?: boolean;
}

/** The steps a clinic cannot work without, in the order each needs the one before. */
const FIRST: Step[] = [
  { key: 'vets', title: 'Add your vets', text: 'Appointments are booked for a vet, and a vet’s card can invite them to sign in.',
    links: [{ label: 'Add a vet', to: '/records/veterinarians/new' }] },
  { key: 'patients', title: 'Bring in your clients and their pets',
    text: 'Import them from your old program or a spreadsheet, or add the first owner and pet by hand.',
    links: [{ label: 'Import', to: '/import' }, { label: 'Add an owner', to: '/records/owners/new' },
      { label: 'Add a patient', to: '/records/patients/new' }] },
  { key: 'appointments', title: 'Book the first appointment', text: 'On the calendar, for a vet and a room.',
    links: [{ label: 'Open the calendar', to: '/calendar' }] },
  { key: 'visits', title: 'Write up a visit', text: 'Open a patient and add a visit: what was found, what was done and the materials used.',
    links: [{ label: 'Open the patients', to: '/records/patients' }] },
];

/** What a clinic can do later, or never: the three lists, the colleagues and the owners' portal. */
const LATER: Step[] = [
  { key: 'materials', kit: 'materials', title: 'Your materials',
    text: 'Start from a list of common vaccines, medicines and consumables, with no stock or prices. Controlled drugs are left out: add your own.',
    links: [{ label: 'Open the materials', to: '/records/products' }] },
  { key: 'services', kit: 'services', title: 'Your price list',
    text: 'Start from a list of common services at 0.00, then set your own prices.',
    links: [{ label: 'Open the price list', to: '/records/services' }] },
  { key: 'breeds', kit: 'breeds', title: 'More species and breeds',
    text: 'Add the breeds of the other countries VetPal is used in, and any species on our list you have not got: reptiles, birds, farm animals.',
    links: [{ label: 'Open the breeds', to: '/records/breeds' }] },
  { key: 'people', title: 'Invite your colleagues', text: 'Each signs in with a password of their own and works in the same records.',
    links: [{ label: 'Invite', to: '/profile', fragment: 'people' }] },
  { key: 'portal', info: true, title: 'Tell owners about their portal',
    text: 'Owners see their pets’ visits, vaccines and appointments, and ask you for an appointment.',
    links: [{ label: 'Read how', to: '/how-to', fragment: 'portal' }] },
  // Ticked off by anything this person has written in the forum, a reply included.
  { key: 'forum', title: 'Say hello in the forum',
    text: 'Tell the other practices on VetPal who you are and where you work: the Welcome board is there for it.',
    links: [{ label: 'Open the Welcome board', to: '/forum/welcome' }] },
];

/**
 * **The quick start** on a new clinic's dashboard (App\Services\QuickStartService):
 * the first things to set up, each ticked off by itself as soon as the
 * clinic has one — an import ticks off «clients and pets» without anybody
 * pressing anything here — and three lists that can be added in one press, in
 * the language the page is in.
 *
 * The account holder's, until they hide it (`quick_start` on the user, so the
 * dashboard asks for nothing once it is hidden); the guide's first section
 * brings it back. The lists are read again when the flag changes, a list's
 * count being the names it has not got **in that language**.
 */
@Component({
  selector: 'app-quick-start',
  imports: [RouterLink, Icon],
  template: `
    @if (state(); as s) {
      <section class="dash-block quick-start" [attr.aria-label]="i18n.t('Quick start')">
        <div class="toolbar">
          <div>
            <h2 class="h5">{{ i18n.t('Quick start') }}</h2>
            <small class="muted">{{ done() === FIRST.length
              ? i18n.t('You are set up. Hide this whenever you like.')
              : i18n.t('The first things to set up: about ten minutes, less if you import your clients.') }}</small>
          </div>
          <button type="button" class="btn btn-outline-secondary btn-sm" (click)="hide()">{{ i18n.t('Hide') }}</button>
        </div>
        <div class="dash-body">
          @for (part of PARTS; track part.first) {
            @if (!part.first) { <h3 class="quick-later">{{ i18n.t('When you are ready') }}</h3> }
            <ol class="quick-steps">
              @for (step of part.steps; track step.key; let n = $index) {
                <li class="quick-step" [class.is-done]="isDone(s, step)">
                  <span class="quick-mark" aria-hidden="true">
                    @if (isDone(s, step)) { <app-icon name="check" /> } @else { {{ part.first ? n + 1 : '•' }} }
                  </span>
                  <div class="quick-what">
                    <strong>{{ i18n.t(step.title) }}</strong>
                    @if (isDone(s, step)) { <span class="visually-hidden"> ({{ i18n.t('done') }})</span> }
                    <small class="muted d-block">{{ i18n.t(step.text) }}</small>
                  </div>
                  <div class="quick-do">
                    @if (step.kit && s.kits[step.kit]) {
                      <button type="button" class="btn btn-primary btn-sm" [disabled]="!!busy()" (click)="add(step.kit)">
                        {{ i18n.t('Add %d', s.kits[step.kit]) }}
                      </button>
                    }
                    @for (l of step.links; track l.to) {
                      <a class="btn btn-outline-secondary btn-sm" [routerLink]="l.to" [fragment]="l.fragment">{{ i18n.t(l.label) }}</a>
                    }
                  </div>
                </li>
              }
            </ol>
          }
        </div>
      </section>
    }
  `,
})
export class QuickStart {
  protected i18n = inject(I18n);
  private api = inject(Api);
  private auth = inject(Auth);
  private flash = inject(Flash);
  private meta = inject(Meta);

  protected readonly FIRST = FIRST;
  protected readonly PARTS = [{ first: true, steps: FIRST }, { first: false, steps: LATER }];
  protected state = signal<QuickStartState | null>(null);
  protected busy = signal<Kit | null>(null);
  protected done = computed(() => FIRST.filter(s => this.state()?.steps[s.key]).length);

  constructor() {
    void this.load();
    onLanguageChange(() => void this.load());
  }

  /** Ticked off: the clinic has one. A pointer (the portal) is never ticked, there being nothing to count. */
  protected isDone(s: QuickStartState, step: Step): boolean {
    return !step.info && !!s.steps[step.key];
  }

  private async load(): Promise<void> {
    try {
      this.state.set(await this.api.get<QuickStartState>('quick-start', {}, true));
    } catch {
      this.state.set(null); // a card that cannot say where the clinic is says nothing
    }
  }

  protected async add(kit: Kit): Promise<void> {
    this.busy.set(kit);
    try {
      const { added } = await this.api.post<{ added: number }>(`quick-start/${kit}`);
      this.flash.next(this.i18n.t('%d added.', added));
      this.meta.invalidate({ materials: 'products', services: 'services', breeds: 'breeds' }[kit]);
      await this.load();
    } catch (e) {
      this.flash.next(apiErrors(e).join(' '), 'danger');
    } finally {
      this.busy.set(null);
    }
  }

  protected async hide(): Promise<void> {
    try {
      await this.api.post('quick-start/hide');
      this.auth.user.update(u => (u ? { ...u, quick_start: false } : u));
      this.flash.next(this.i18n.t('The quick start is hidden. Bring it back from the guide (More › How to).'));
    } catch (e) {
      this.flash.next(apiErrors(e).join(' '), 'danger');
    }
  }
}
