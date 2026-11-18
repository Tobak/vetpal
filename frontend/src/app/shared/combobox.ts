import { Component, ElementRef, computed, effect, inject, input, model, output, signal, viewChild } from '@angular/core';
import { Option } from '../core/meta';
import { I18n, fold } from '../core/i18n';
import { greeklish } from '../core/greeklish';

/**
 * Searchable dropdown: a text box that filters the options as you type
 * (ignoring case and accents, and taking Greek typed in Latin letters —
 * «louna» offers Λούνα). **A click opens it, and so does Enter** [281]; Enter
 * then chooses [257]; ↑/↓ walk
 * the options while it is open and **step the answer while it is shut** [263],
 * as they do a native `select`'s; Escape shuts it.
 *
 * With `parentValue` set, only options whose `parent` matches are offered
 * (breeds of the chosen species); picking an option while no parent is
 * chosen emits `parentPick` so the form can fill the parent in.
 */
@Component({
  selector: 'app-combobox',
  template: `
    <div class="combo">
      <input #box class="form-control" type="text" autocomplete="off" role="combobox"
             [id]="inputId()" [required]="required()" [attr.aria-expanded]="open()"
             [attr.aria-controls]="inputId() + '-list'" [placeholder]="i18n.t('Type to search…')"
             [value]="text()" (focus)="onFocus()" (click)="onPress()" (input)="onInput(box.value)"
             (keydown)="onKey($event)" (blur)="onBlur()">
      @if (open()) {
        <ul class="combo-list" role="listbox" [id]="inputId() + '-list'">
          @for (o of shown(); track o.id; let i = $index) {
            <li role="option" [class.active]="i === active()" [class.selected]="o.id === value()"
                [attr.aria-selected]="o.id === value()" (mousedown)="$event.preventDefault(); choose(o)">{{ o.label }}</li>
          } @empty {
            <li class="empty">{{ i18n.t('No matches') }}</li>
          }
        </ul>
      }
    </div>
  `,
})
export class Combobox {
  protected i18n = inject(I18n);
  readonly options = input<Option[]>([]);
  readonly value = model<string | null>(null);
  readonly parentValue = input<string | null | undefined>(undefined); // undefined: not a dependent list
  readonly required = input(false);
  readonly inputId = input('combo');
  readonly parentPick = output<string>();
  /**
   * Whether the box has been left holding text that names no option — «Λουνα»
   * where the pet is «Λούνη». The form asks for this because it validates
   * itself now (the browser's own refusal was in the browser's language), and
   * the typed text lives only here: `value` went null the moment it was typed,
   * so from outside an unmatched box and an empty one look exactly alike.
   */
  readonly unmatched = output<boolean>();

  private box = viewChild.required<ElementRef<HTMLInputElement>>('box');
  protected open = signal(false);
  protected active = signal(-1);
  private filter = signal('');
  private typing = signal(false);

  private selected = computed(() => this.options().find(o => o.id === this.value()));
  /** While typing, the typed text; otherwise the chosen option's label. */
  protected text = computed(() => (this.typing() ? this.filter() : (this.selected()?.label ?? '')));

  private allowed = computed(() => {
    const parent = this.parentValue();
    return this.options().filter(o => !parent || o.parent === parent);
  });

  protected shown = computed(() => {
    const typed = this.typing() ? this.filter() : '';
    const f = fold(typed);
    // Latin letters also offer the Greek they were typed for — «louna» is
    // Λούνα (core/greeklish.ts) — beside the plain match and never instead of
    // it, so nothing that used to be offered stops being offered.
    const greek = greeklish(typed);
    return this.allowed()
      .filter(o => {
        const label = fold(o.label);
        return label.includes(f) || (greek !== null && greek.test(label));
      })
      .slice(0, 200);
  });

  constructor() {
    // When the parent changes (another species), clear a choice that no longer fits.
    effect(() => {
      const parent = this.parentValue();
      const current = this.selected();
      if (parent && current && current.parent !== parent) {
        this.value.set(null);
      }
    });
  }

  /**
   * Arriving in the box **opens nothing** [257]. It used to open the list on
   * the way in, which made the field a trap for the arrows: ↓ down a card
   * stepped into a dropdown, the list sprang open under it, and every further
   * ↓ moved a highlight inside that list instead of carrying on down the card
   * — a reader on their way past a field they had no intention of answering.
   * The list is the box's answer, so it opens when it is **asked for**: a
   * click [281], Enter, or the first letter typed. The text is still selected,
   * so typing replaces what is there rather than adding to it.
   */
  protected onFocus(): void {
    this.typing.set(false);
    this.active.set(-1);
    this.box().nativeElement.select();
  }

  /**
   * **A press on the box opens the list** [281], and a second one shuts it, as
   * a native `select` does. Since [257] arriving in the box opens nothing —
   * rightly, because an arrow stepping down a card must not spring a list open
   * on a field nobody meant to answer — but Enter and the first letter typed
   * were then the *only* ways in, and a reader with a mouse alone had no way
   * of seeing the options at all. The press is what the focus could not be: it
   * is asked by a hand and never by a key on its way past, so the arrows go on
   * finding the list shut.
   *
   * `click` and not `mousedown`, because the focus arrives between the two and
   * `onFocus` takes the highlight back off (`active` -1): opened here, the list
   * comes up exactly as Enter brings it up, with the first option under the
   * highlight, so a click and then ↓ walk on from it. A press on an **option**
   * is that `li`'s own `mousedown` and never reaches this: it shuts the list,
   * which removes the `li`, and the click is then made on `.combo` rather than
   * on the box.
   */
  protected onPress(): void {
    if (this.open()) this.open.set(false);
    else this.openList();
  }

  protected onInput(text: string): void {
    this.typing.set(true);
    this.filter.set(text);
    this.value.set(null);
    this.open.set(true);
    this.active.set(this.shown().length ? 0 : -1);
  }

  /**
   * **Enter opens the list and Enter chooses from it** [257] — the key for a
   * reader who wants to *see* the options, the list being only ever open
   * because they opened it. Enter on a shut box opens it with the first option
   * under the highlight; Enter again takes that option; while it is open ↑/↓
   * walk that highlight and move no value, so it is still the press meaning
   * «this one» that answers the field.
   *
   * **Shut, ↑/↓ step the answer** [263] — the option above and the option
   * below, `stepValue`, with no list drawn: the two keys a list is changed
   * with in every program on a clinic's desk, and this box is a `select` in
   * every way that matters to a hand. They were the page's until then
   * (app.ts's `moveKey`), which a reader reaching for them to change a vet
   * found hard to credit. ←/→ are still the way out of the field and still
   * carry on into the row before and the row after at a row's ends, so nothing
   * on the page is any further away for it. Escape shuts the list.
   */
  protected onKey(e: KeyboardEvent): void {
    const n = this.shown().length;
    if (e.key === 'Enter') {
      // Never the form's submit: this box is being answered, not the card.
      e.preventDefault();
      if (!this.open()) {
        this.openList();
      } else if (this.active() >= 0) {
        this.choose(this.shown()[this.active()]);
      }
    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      // **Both keys are the box's, open or shut** [263]: open they walk the
      // highlight as they always did, shut they step the answer itself. They
      // are taken even where there is nothing to step to — an empty list of
      // breeds — because what a key *means* here cannot depend on how many
      // options a species happens to have, and a shut native select with no
      // options does nothing by them either.
      e.preventDefault();
      const by = e.key === 'ArrowDown' ? 1 : -1;
      if (!this.open()) {
        this.stepValue(by);
      } else if (n) {
        this.active.set((this.active() + by + n) % n);
        this.scrollActive();
      }
    } else if (e.key === 'Escape') {
      this.open.set(false);
      this.typing.set(false);
    }
  }

  /**
   * The option above or below the one answered, **without opening the list**
   * [263] — what ↑/↓ do to a shut dropdown, a native `select` being changed
   * that way everywhere and this box standing in for one all over the app (a
   * species, a vet, a material). From nothing answered at all, ↓ takes the
   * first option and ↑ the last, as a select does.
   *
   * It **stops** at the ends instead of wrapping, which the open list's own
   * highlight goes on doing: a reader holding ↓ down a list of four hundred
   * medicines would otherwise come round to the top of it and have no way of
   * telling that it had happened, and a value is not a highlight — it is the
   * answer, and the answer is not to be put back where it started by a key
   * nobody meant to hold.
   *
   * The options stepped are the ones the field **allows** (a species' breeds,
   * never every breed) and never the ones a typed word filtered: the list is
   * shut, so there is no filtering anybody can see, and stepping through what
   * cannot be seen is a value arriving from nowhere.
   */
  private stepValue(by: number): void {
    const list = this.allowed();
    if (!list.length) return;
    const at = list.findIndex(o => o.id === this.value());
    const next = at < 0
      ? (by > 0 ? list[0] : list[list.length - 1])
      : list[Math.min(Math.max(at + by, 0), list.length - 1)];
    if (next.id !== this.value()) this.choose(next);
  }

  protected onBlur(): void {
    this.open.set(false);
    if (!this.typing()) {
      return;
    }
    const typed = fold(this.filter().trim());
    // Accept an exact (case/accent-insensitive) match typed without picking.
    const exact = typed ? this.allowed().find(o => fold(o.label) === typed) : undefined;
    if (exact) {
      this.choose(exact);
    } else {
      this.typing.set(typed !== ''); // keep showing unmatched text so it can be corrected
      this.box().nativeElement.setCustomValidity(typed ? this.i18n.t('Choose an option from the list') : '');
      this.unmatched.emit(typed !== '');
    }
  }

  protected choose(o: Option): void {
    this.value.set(o.id);
    this.typing.set(false);
    this.open.set(false);
    this.box().nativeElement.setCustomValidity('');
    this.unmatched.emit(false);
    if (this.parentValue() === null && o.parent) {
      this.parentPick.emit(o.parent); // picking a breed first fills in its species
    }
  }

  /** Up with the first option under the highlight — Enter's way in and a click's. */
  private openList(): void {
    this.open.set(true);
    this.active.set(this.shown().length ? 0 : -1);
    this.scrollActive();
  }

  private scrollActive(): void {
    queueMicrotask(() => this.box().nativeElement.parentElement?.querySelector('li.active')?.scrollIntoView({ block: 'nearest' }));
  }
}
