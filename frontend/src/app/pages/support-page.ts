import { Component, inject, signal } from '@angular/core';
import { Api, apiErrors } from '../core/api';
import { Auth } from '../core/auth';
import { I18n } from '../core/i18n';
import { Updates } from '../core/updates';
import { DigitsOnly } from '../shared/directives';

interface Sent { id: number; category: string; message: string; status: 'unread' | 'read' | 'answered'; reply: string | null; replied_at: string | null; created_at: string }

/** What a message can be about: [code, label]. */
const CATEGORIES: [string, string][] = [
  ['problem', 'Problem'], ['suggestion', 'Suggestion'], ['question', 'Question'], ['account', 'Account / payment'], ['other', 'Other'],
];

/**
 * /support — Help & feedback: a message to whoever runs VetPal (a problem,
 * a suggestion, a question…), sent with the page it is about and the app's
 * version; below, the account's messages, whether they were read, and the
 * answers. Nothing is emailed: the answers show here.
 */
@Component({
  selector: 'app-support-page',
  imports: [DigitsOnly],
  template: `
    <h1 class="h3">{{ i18n.t('Help & feedback') }}</h1>
    <div class="profile">
      <form #form class="card card-body mb-4" (submit)="send($event, category.value, message.value, name.value, phone.value, form)">
        <p class="muted">{{ i18n.t('Found a problem, have an idea or a question? Write to us: we answer here, usually within one working day.') }}</p>
        @if (sent()) { <div class="alert alert-success">{{ i18n.t(sent()!) }}</div> }
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <div class="mb-3">
          <label class="form-label" for="support-category">{{ i18n.t('About') }}</label>
          <select #category class="form-select" id="support-category" required>
            @for (c of categories; track c[0]) { <option [value]="c[0]">{{ i18n.t(c[1]) }}</option> }
          </select>
        </div>
        <!-- Who to call back, if they'd like a call: both optional; the name starts as the account's. -->
        <div class="row g-3 mb-3">
          <div class="col-sm-6">
            <label class="form-label" for="support-name">{{ i18n.t('Name') }} <span class="muted small">({{ i18n.t('optional') }})</span></label>
            <input #name class="form-control" id="support-name" autocomplete="name" maxlength="100" [value]="auth.user()?.name ?? ''">
          </div>
          <div class="col-sm-6">
            <label class="form-label" for="support-phone">{{ i18n.t('Phone') }} <span class="muted small">({{ i18n.t('optional') }})</span></label>
            <input #phone appDigitsOnly class="form-control" id="support-phone" type="tel" inputmode="numeric" pattern="[0-9]*" autocomplete="tel" maxlength="30">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="support-message">{{ i18n.t('Message') }}</label>
          <textarea #message class="form-control" id="support-message" rows="6" maxlength="5000" required
                    [placeholder]="i18n.t('For a problem: what you did, what happened, what you expected.')"></textarea>
        </div>
        <div><button class="btn btn-primary" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Sending…') : i18n.t('Send') }}</button></div>
      </form>

      <h2 class="h5">{{ i18n.t('Your messages') }}</h2>
      @for (m of mine(); track m.id) {
        <div class="card card-body mb-2">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
            <span class="badge text-bg-light border">{{ i18n.t(categoryLabel(m.category)) }}</span>
            <span class="badge" [class]="badge[m.status]">{{ i18n.t(statusLabel[m.status]) }}</span>
            <span class="ms-auto muted small">{{ m.created_at.slice(0, 16) }}</span>
          </div>
          <div class="admin-message-text">{{ m.message }}</div>
          @if (m.reply) {
            <div class="admin-reply mt-2"><strong>{{ i18n.t('Answer') }}</strong> <span class="muted small">{{ m.replied_at?.slice(0, 16) }}</span><div>{{ m.reply }}</div></div>
          }
        </div>
      } @empty {
        <p class="muted">{{ i18n.t('No messages yet.') }}</p>
      }
    </div>
  `,
})
export class SupportPage {
  protected i18n = inject(I18n);
  protected auth = inject(Auth);
  private api = inject(Api);
  private updates = inject(Updates);
  protected readonly categories = CATEGORIES;
  protected readonly statusLabel: Record<string, string> = { unread: 'Sent', read: 'Read', answered: 'Answered' };
  protected readonly badge: Record<string, string> = { unread: 'text-bg-secondary', read: 'text-bg-info', answered: 'text-bg-success' };

  protected mine = signal<Sent[]>([]);
  protected busy = signal(false);
  protected sent = signal<string | null>(null);
  protected errors = signal<string[]>([]);
  /** The page the user was on before opening this one (the menu link passes it in the history state), sent with the message. */
  private from = (history.state?.from as string | undefined) ?? '';

  constructor() {
    this.load();
  }

  private async load(): Promise<void> {
    this.mine.set((await this.api.get<{ data: Sent[] }>('support', {}, true)).data);
  }

  protected categoryLabel(code: string): string {
    return CATEGORIES.find(c => c[0] === code)?.[1] ?? code;
  }

  protected async send(event: Event, category: string, message: string, name: string, phone: string, form: HTMLFormElement): Promise<void> {
    event.preventDefault();
    this.busy.set(true);
    this.errors.set([]);
    this.sent.set(null);
    try {
      const r = await this.api.post<{ message: string }>('support', {
        category, message, name, phone, page: this.from.slice(0, 255), app_version: this.updates.current ? String(this.updates.current) : '',
      });
      this.sent.set(r.message);
      form.reset();
      // The name starts as the account's again for the next message (reset empties it).
      form.querySelector<HTMLInputElement>('#support-name')!.value = this.auth.user()?.name ?? '';
      await this.load();
    } catch (e) {
      this.errors.set(apiErrors(e));
    } finally {
      this.busy.set(false);
    }
  }
}
