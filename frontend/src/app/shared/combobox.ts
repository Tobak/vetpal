import { Component, ElementRef, computed, effect, inject, input, model, output, signal, viewChild } from '@angular/core';
import { Option } from '../core/meta';
import { I18n, fold } from '../core/i18n';
import { greeklish } from '../core/greeklish';

/**
 * Searchable dropdown: a text box that filters the options as you type
 * (ignoring case and accents, and taking Greek typed in Latin letters —
 * «louna» offers Λούνα). **Enter opens it and Enter chooses** [257]; ↑/↓ walk
 * the options only while it is open, and Escape shuts it.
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
             [value]="text()" (focus)="onFocus()" (input)="onInput(box.value)" (keydown)="onKey($event)" (blur)="onBlur()">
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
   * The list is the box's answer, so it opens when it is **asked for**: Enter,
   * or the first letter typed. The text is still selected, so typing replaces
   * what is there rather than adding to it.
   */
  protected onFocus(): void {
    this.typing.set(false);
    this.active.set(-1);
    this.box().nativeElement.select();
  }

  protected onInput(text: string): void {
    this.typing.set(true);
    this.filter.set(text);
    this.value.set(null);
    this.open.set(true);
    this.active.set(this.shown().length ? 0 : -1);
  }

  /**
   * **Enter opens the list and Enter chooses from it** [257] — the box's own
   * key, and the only one that changes what is answered. Enter on a shut box
   * opens it with the first option under the highlight; Enter again takes that
   * option. So the value moves on a press that means «this one» and never on
   * one that means «further down the page».
   *
   * An arrow is **the page's until the list is open**, and the list is only
   * ever open because the reader opened it. Shut, ↑/↓ are not touched at all
   * and go on down the card (app.ts's `moveKey`); open, they walk the options
   * and move no value. Escape shuts it and gives the keys back.
   */
  protected onKey(e: KeyboardEvent): void {
    const n = this.shown().length;
    if (e.key === 'Enter') {
      // Never the form's submit: this box is being answered, not the card.
      e.preventDefault();
      if (!this.open()) {
        this.open.set(true);
        this.active.set(n ? 0 : -1);
        this.scrollActive();
      } else if (this.active() >= 0) {
        this.choose(this.shown()[this.active()]);
      }
    } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && this.open() && n) {
      e.preventDefault();
      this.active.set((this.active() + (e.key === 'ArrowDown' ? 1 : -1) + n) % n);
      this.scrollActive();
    } else if (e.key === 'Escape') {
      this.open.set(false);
      this.typing.set(false);
    }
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

  private scrollActive(): void {
    queueMicrotask(() => this.box().nativeElement.parentElement?.querySelector('li.active')?.scrollIntoView({ block: 'nearest' }));
  }
}
