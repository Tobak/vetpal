import { Component, computed, input } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';

/**
 * The mark of a record type, for the counters on the dashboard: a solid
 * silhouette pressed into the middle of the card's grey face. It is printed three times
 * — a dark copy up-left, a near-white one down-right, the face between them —
 * which sinks the shape below the surface, and flecks of noise are bitten out
 * of it, like a worn stamp. Greys only (`.emblem` in styles.css); decorative,
 * so it carries no label.
 */
@Component({
  selector: 'app-table-emblem',
  imports: [NgTemplateOutlet],
  template: `
    <svg class="emblem" viewBox="0 0 64 64" aria-hidden="true" focusable="false">
      <defs>
        <!-- Flecks bitten out of the ink: noise cut down to its lightest patches, then taken away. -->
        <filter [attr.id]="ids().worn" x="-12%" y="-12%" width="124%" height="124%">
          <feTurbulence type="fractalNoise" baseFrequency=".3" numOctaves="2" seed="9" result="noise"/>
          <feComponentTransfer in="noise" result="holes">
            <feFuncA type="discrete" tableValues="0 0 0 0 0 0 1"/>
          </feComponentTransfer>
          <feComposite in="SourceGraphic" in2="holes" operator="out"/>
        </filter>
      </defs>
      <!-- The shape is drawn three times over rather than once and pointed at
           by <use href="#…">: a fragment link is read against <base href>, so
           the moment the address moves on (leaving the dashboard, with it still
           on screen while the next page loads) it can point at another page
           and the icons go blank. Cut-outs (a calendar's days, a clipboard's
           lines) are subpaths of the shape holding them, so
           fill-rule="evenodd" punches them through. -->
      <ng-template #glyph>
          @switch (table()) {
            @case ('owners') {
              <!-- Two people: the owner and the next of kin. -->
              <circle cx="23" cy="22" r="9.5"/>
              <path d="M7 56a16 16 0 0 1 32 0z"/>
              <circle cx="45" cy="22" r="7.5"/>
              <path d="M33 56a12 12 0 0 1 24 0z"/>
            }
            @case ('patients') {
              <!-- The paw of the brand mark. -->
              <g transform="translate(4 5) scale(1.75)">
                <path d="M16 14.5c-4.8 0-9.5 5.8-9.5 10 0 3.1 2.4 4.8 5.2 4.8 1.7 0 2.7-.9 4.3-.9s2.6.9 4.3.9c2.8 0 5.2-1.7 5.2-4.8 0-4.2-4.7-10-9.5-10z"/>
                <ellipse cx="5.6" cy="12.4" rx="3.3" ry="4.3" transform="rotate(-25 5.6 12.4)"/>
                <ellipse cx="11.7" cy="6.2" rx="3.4" ry="4.7" transform="rotate(-8 11.7 6.2)"/>
                <ellipse cx="20.3" cy="6.2" rx="3.4" ry="4.7" transform="rotate(8 20.3 6.2)"/>
                <ellipse cx="26.4" cy="12.4" rx="3.3" ry="4.3" transform="rotate(25 26.4 12.4)"/>
              </g>
            }
            @case ('veterinarians') {
              <!-- The clinic's cross. -->
              <rect x="26" y="10" width="12" height="44" rx="5"/>
              <rect x="10" y="26" width="44" height="12" rx="5"/>
            }
            @case ('appointments') {
              <!-- Wall calendar, its days punched out. -->
              <rect x="17" y="7" width="6" height="15" rx="3"/>
              <rect x="41" y="7" width="6" height="15" rx="3"/>
              <path d="M14 14h36a6 6 0 0 1 6 6v5H8v-5a6 6 0 0 1 6-6z"/>
              <path fill-rule="evenodd" d="M8 29h48v21a6 6 0 0 1-6 6H14a6 6 0 0 1-6-6z
                M18.5 34a3.2 3.2 0 1 0 0 6.4 3.2 3.2 0 1 0 0-6.4z
                M32 34a3.2 3.2 0 1 0 0 6.4 3.2 3.2 0 1 0 0-6.4z
                M45.5 34a3.2 3.2 0 1 0 0 6.4 3.2 3.2 0 1 0 0-6.4z
                M18.5 44.5a3.2 3.2 0 1 0 0 6.4 3.2 3.2 0 1 0 0-6.4z
                M32 44.5a3.2 3.2 0 1 0 0 6.4 3.2 3.2 0 1 0 0-6.4z"/>
            }
            @case ('clinical_history') {
              <!-- The visit's clipboard, written on. -->
              <rect x="25" y="6" width="14" height="9" rx="3"/>
              <path fill-rule="evenodd" d="M18 11h28a6 6 0 0 1 6 6v33a6 6 0 0 1-6 6H18a6 6 0 0 1-6-6V17a6 6 0 0 1 6-6z
                M20.5 25h23a2.5 2.5 0 0 1 0 5h-23a2.5 2.5 0 0 1 0-5z
                M20.5 34h23a2.5 2.5 0 0 1 0 5h-23a2.5 2.5 0 0 1 0-5z
                M20.5 43h13a2.5 2.5 0 0 1 0 5h-13a2.5 2.5 0 0 1 0-5z"/>
            }
            @case ('reminders') {
              <!-- Bell. -->
              <path d="M32 7a4.2 4.2 0 0 1 4.2 4.2v1.5A15 15 0 0 1 47 27v11.6l4.4 7.2a2.6 2.6 0 0 1-2.2 4H14.8a2.6 2.6 0 0 1-2.2-4L17 38.6V27a15 15 0 0 1 10.8-14.3v-1.5A4.2 4.2 0 0 1 32 7z"/>
              <path d="M25 53a7 7 0 0 0 14 0z"/>
            }
            @case ('medications') {
              <!-- Capsule, its two halves apart. -->
              <g transform="rotate(-40 32 33)">
                <path d="M21 24h11v18H21a9 9 0 0 1 0-18z"/>
                <path d="M34 24h9a9 9 0 0 1 0 18h-9z"/>
              </g>
            }
            @case ('species') {
              <!-- An animal's head: the kind of creature a species names. -->
              <path d="M18 31 15.5 12 32 21z"/>
              <path d="M46 31 48.5 12 32 21z"/>
              <path fill-rule="evenodd" d="M32 21a16.5 15 0 1 0 0 30 16.5 15 0 1 0 0-30z
                M24.5 31.5a2.8 2.8 0 1 0 0 5.6 2.8 2.8 0 1 0 0-5.6z
                M39.5 31.5a2.8 2.8 0 1 0 0 5.6 2.8 2.8 0 1 0 0-5.6z
                M27.5 41h9L32 46z"/>
            }
            @case ('breeds') {
              <!-- Show rosette: the breed's ribbon. -->
              <path d="M21 34h22l4 22-15-8-15 8z"/>
              <path fill-rule="evenodd" d="M32 9a14.5 14.5 0 1 0 0 29 14.5 14.5 0 1 0 0-29z
                M32 18.5a5 5 0 1 0 0 10 5 5 0 1 0 0-10z"/>
            }
            @case ('ledger_entries') {
              <!-- Coins: the money the books count, stacked. -->
              <ellipse cx="32" cy="17" rx="19" ry="7.5"/>
              <path d="M13 24c0 4.1 8.5 7.5 19 7.5s19-3.4 19-7.5v7c0 4.1-8.5 7.5-19 7.5s-19-3.4-19-7.5z"/>
              <path d="M13 38c0 4.1 8.5 7.5 19 7.5s19-3.4 19-7.5v7c0 4.1-8.5 7.5-19 7.5s-19-3.4-19-7.5z"/>
            }
            @case ('controlled') {
              <!-- Padlock, its keyhole punched out: the drugs kept under lock and answered for. -->
              <path d="M32 6a13 13 0 0 1 13 13v8h-8v-8a5 5 0 0 0-10 0v8h-8v-8A13 13 0 0 1 32 6z"/>
              <path fill-rule="evenodd" d="M16 27h32a5 5 0 0 1 5 5v21a5 5 0 0 1-5 5H16a5 5 0 0 1-5-5V32a5 5 0 0 1 5-5z
                M32 36a4.5 4.5 0 0 0-2.5 8.3V49a2.5 2.5 0 0 0 5 0v-4.7A4.5 4.5 0 0 0 32 36z"/>
            }
            @default {
              <!-- A record type without its own mark yet: a plain bookmark. -->
              <path d="M20 9h24a6 6 0 0 1 6 6v40l-18-9.5L14 55V15a6 6 0 0 1 6-6z"/>
            }
          }
      </ng-template>
      <g [attr.filter]="'url(#' + ids().worn + ')'">
        <g class="em-a" fill="currentColor" transform="translate(-2.2 -2.2)"><ng-container [ngTemplateOutlet]="glyph" /></g>
        <g class="em-b" fill="currentColor" transform="translate(2.2 2.2)"><ng-container [ngTemplateOutlet]="glyph" /></g>
        <g class="em-c" fill="currentColor"><ng-container [ngTemplateOutlet]="glyph" /></g>
      </g>
    </svg>
  `,
})
export class TableEmblem {
  /** The record type, as the backend names it ('patients'). */
  readonly table = input.required<string>();
  /** Own filter id per instance: two emblems on a page would collide. */
  private readonly seq = ++count;
  protected ids = computed(() => ({ worn: `em-worn-${this.seq}` }));
}

let count = 0;
