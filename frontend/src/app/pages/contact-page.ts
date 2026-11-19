import { Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Api, apiErrors } from '../core/api';
import { I18n } from '../core/i18n';
import { DigitsOnly } from '../shared/directives';

/**
 * /contact — the public contact form (for the landing page, no account):
 * name, email, phone and message, kept for the administrators (nothing is
 * emailed). A small sum to answer ("7 + 4"), checked by the server, keeps
 * simple bots out; a wrong answer brings a new one, keeping what was typed.
 * "Website" is hidden from people: a bot that fills it in is told all went
 * well, and nothing is kept.
 */
@Component({
  selector: 'app-contact-page',
  imports: [RouterLink, DigitsOnly],
  template: `
    <!-- A login screen in look and behaviour [394]: the login-screen class, and
         its address in core/login-address.ts and public/boot.js. (No backticks
         in this comment: the template is a template literal.) -->
    <div class="login-box login-screen card card-body">
      <h1 class="h4 mb-1"><img class="logo" src="favicon.svg?v=6" alt="" width="32" height="32">VetPal</h1>
      <p class="muted mb-3">{{ i18n.t('Questions, a demo or prices? Leave your details and we’ll get back to you.') }}</p>
      @if (sent()) {
        <div class="alert alert-success">{{ i18n.t(sent()!) }}</div>
        <a routerLink="/login">{{ i18n.t('Sign in') }} →</a>
      } @else {
        @for (e of errors(); track $index) { <div class="alert alert-danger">{{ i18n.t(e) }}</div> }
        <form (submit)="send($event, name.value, email.value, phone.value, message.value, answer, website.value)">
          <div class="mb-3">
            <label class="form-label" for="contact-name">{{ i18n.t('Name') }}</label>
            <input #name class="form-control" id="contact-name" autocomplete="name" maxlength="100" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="contact-email">Email</label>
            <input #email class="form-control" id="contact-email" type="email" autocomplete="email" maxlength="255" required>
          </div>
          <div class="mb-3">
            <label class="form-label" for="contact-phone">{{ i18n.t('Phone') }} <span class="muted small">({{ i18n.t('optional') }})</span></label>
            <input #phone appDigitsOnly class="form-control" id="contact-phone" type="tel" inputmode="numeric" pattern="[0-9]*" autocomplete="tel" maxlength="30">
          </div>
          <div class="mb-3">
            <label class="form-label" for="contact-message">{{ i18n.t('Message') }}</label>
            <textarea #message class="form-control" id="contact-message" rows="5" maxlength="5000" required></textarea>
          </div>
          <!-- Are you human? A sum from the server; its answer travels encrypted in the token. -->
          <div class="mb-3">
            <label class="form-label" for="contact-check">{{ i18n.t('Are you human? How much is %s?', check()?.question ?? '…') }}</label>
            <input #answer class="form-control contact-check" id="contact-check" inputmode="numeric" pattern="[0-9]*" maxlength="3"
                   autocomplete="off" required [disabled]="!check()">
          </div>
          <!-- A trap for bots: hidden from people and screen readers. -->
          <div class="visually-hidden" aria-hidden="true">
            <label for="contact-website">Website</label>
            <input #website id="contact-website" name="website" tabindex="-1" autocomplete="off">
          </div>
          <button class="btn btn-primary w-100" type="submit" [disabled]="busy()">{{ busy() ? i18n.t('Sending…') : i18n.t('Send') }}</button>
        </form>
        <p class="text-center mt-3 mb-0"><a routerLink="/login">{{ i18n.t('Sign in') }}</a></p>
      }
    </div>
  `,
})
export class ContactPage {
  protected i18n = inject(I18n);
  private api = inject(Api);
  protected busy = signal(false);
  protected sent = signal<string | null>(null);
  protected errors = signal<string[]>([]);
  /** The question to answer and its token (the answer inside, encrypted). */
  protected check = signal<{ token: string; question: string } | null>(null);

  constructor() {
    this.newCheck();
  }

  private async newCheck(): Promise<void> {
    this.check.set(null);
    try {
      this.check.set(await this.api.get<{ token: string; question: string }>('contact/check', {}, true));
    } catch (e) {
      this.errors.set(apiErrors(e));
    }
  }

  protected async send(event: Event, name: string, email: string, phone: string, message: string, answer: HTMLInputElement, website: string): Promise<void> {
    event.preventDefault();
    this.busy.set(true);
    this.errors.set([]);
    try {
      await this.api.csrfCookie();
      this.sent.set((await this.api.post<{ message: string }>('contact', {
        name, email, phone, message, website, check_token: this.check()?.token ?? '', check_answer: answer.value,
      })).message);
    } catch (e) {
      this.errors.set(apiErrors(e));
      // Each question is good for one try: a new one, the rest of the form kept as typed.
      answer.value = '';
      await this.newCheck();
    } finally {
      this.busy.set(false);
    }
  }
}
