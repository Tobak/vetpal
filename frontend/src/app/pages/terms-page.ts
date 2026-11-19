import { AfterViewInit, Component, computed, inject } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { I18n } from '../core/i18n';
import { TERMS } from '../core/terms';

/**
 * /terms (#section) — the terms of use, linked from the footer at the foot of
 * the dashboard. Content: core/terms.ts, written out per language as the
 * guide's is (it is prose and not interface, so it goes through no dictionary).
 *
 * Public, outside the guarded shell: terms are what somebody is asked to
 * agree to, and a page that only a signed-in clinic can read is no use for
 * that. It still appears inside the app's frame for a reader who is signed in
 * — the rail is drawn for whoever has an account (app.ts's rail()), not by
 * where the route sits — so clicking the footer link does not throw the
 * clinic out of its own app. Lazy, since it is read once.
 */
@Component({
  selector: 'app-terms-page',
  template: `
    <div class="toolbar">
      <h1 class="h3">{{ i18n.t('Terms of use') }}</h1>
    </div>
    <article class="terms card card-body">
      <p class="terms-updated">{{ terms().updated }}</p>
      <p class="terms-intro">{{ terms().intro }}</p>
      @for (s of terms().sections; track s.id; let n = $index) {
        <section class="terms-section" [id]="s.id">
          <h2 class="h5"><span class="terms-num">{{ n + 1 }}</span>{{ s.title }}</h2>
          @for (p of s.body; track $index) { <p>{{ p }}</p> }
        </section>
      }
    </article>
  `,
})
export class TermsPage implements AfterViewInit {
  protected i18n = inject(I18n);
  private route = inject(ActivatedRoute);

  protected terms = computed(() => TERMS[this.i18n.lang()] ?? TERMS.en);

  /** /terms#payment opens at that part, as the guide's sections do. */
  ngAfterViewInit(): void {
    const id = this.route.snapshot.fragment;
    if (id) setTimeout(() => document.getElementById(id)?.scrollIntoView());
  }
}
