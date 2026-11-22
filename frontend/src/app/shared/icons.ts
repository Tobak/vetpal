import { Component, input } from '@angular/core';

/** Line icons drawn in the current text colour. */
/** Every mark the app draws, named. A question may ask for one (core/dialog.ts). */
export type IconName = 'edit' | 'delete' | 'eye' | 'eye-off' | 'download' | 'download-folder' | 'close'
  | 'user' | 'copy' | 'check' | 'search' | 'scan-phone' | 'alert' | 'sms' | 'email' | 'share' | 'shared'
  | 'sun' | 'moon' | 'calendar' | 'bell' | 'chat'
  // The marks the sidebar and the dashboard are built from [228]. A menu item
  // is read at a glance by its shape before its word, which is the whole point
  // of a rail of icons; the words are still there beside them.
  | 'grid' | 'paw' | 'users' | 'file' | 'pill' | 'box' | 'card' | 'cross' | 'tag' | 'bed'
  | 'plus' | 'chevron' | 'clock' | 'spark' | 'arrow' | 'arrow-left' | 'arrow-up' | 'reply' | 'heart'
  | 'menu' | 'upload' | 'book' | 'logout' | 'bookmark';

@Component({
  selector: 'app-icon',
  template: `
    <svg viewBox="0 0 24 24" [attr.width]="size()" [attr.height]="size()" fill="none" stroke="currentColor" stroke-width="1.8"
         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
      @switch (name()) {
        @case ('edit') { <path d="M4 20h4L19 9l-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/> }
        @case ('delete') {
          <path d="M4 7h16"/><path d="M10 11v6M14 11v6"/>
          <path d="M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12"/><path d="M9 7V4h6v3"/>
        }
        @case ('download') { <path d="M12 4v11"/><path d="M7 10l5 5 5-5"/><path d="M5 20h14"/> }
        @case ('download-folder') {
          <!-- Several files saved into a folder the reader chooses (a DICOM
               study's images): the download arrow, inside the folder. -->
          <path d="M3 6h5l2 2.5h11V19a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6z"/>
          <path d="M12 10.5v5"/><path d="M9.5 13l2.5 2.5 2.5-2.5"/>
        }
        @case ('copy') { <rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h8"/> }
        @case ('check') { <path d="M5 12l5 5 9-10"/> }
        @case ('scan-phone') {
          <!-- A phone with a scanning line across it: the phone lent as a scanner [455]. -->
          <rect x="6.5" y="2.5" width="11" height="19" rx="2"/><path d="M10.5 18.5h3"/><path d="M4 9.5h16"/>
        }
        @case ('search') { <circle cx="11" cy="11" r="7"/><path d="M16.5 16.5L21 21"/> }
        @case ('alert') { <circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5"/><path d="M12 16.5h.01"/> }
        @case ('email') { <rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3.5 6.5l8.5 6 8.5-6"/> }
        @case ('sms') {
          <path d="M4 5h16a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H9l-5 4V6a1 1 0 0 1 1-1z"/>
          <path d="M8.5 10.5h.01M12 10.5h.01M15.5 10.5h.01"/>
        }
        <!-- The clinic's own people talking to each other [327]: two bubbles,
             one behind the other, which is what tells it apart at a glance
             from the single bubble an SMS to an owner wears. -->
        @case ('chat') {
          <path d="M8 4h11a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1h-1v3l-3.5-3H8a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1z"/>
          <path d="M4 8v8a1 1 0 0 0 1 1h1v3l3.5-3"/>
        }
        @case ('user') { <circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/> }
        <!-- Giving an owner's ask an hour: the month's grid with the two rings
             a wall calendar hangs by (shared/record-table.ts's book button). -->
        @case ('calendar') {
          <rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18"/><path d="M8 3v4M16 3v4"/>
        }
        <!-- The two themes (core/theme.ts): the switch in the bar shows the
             one being drawn. There was a half-filled disc here too, for
             «Match my device», and it went with that answer [195]. -->
        @case ('sun') {
          <circle cx="12" cy="12" r="4"/>
          <path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M19.1 4.9l-1.8 1.8M6.7 17.3l-1.8 1.8"/>
        }
        <!-- Keeping the login page among the browser's bookmarks (shared/bookmark-button.ts). -->
        @case ('bookmark') { <path d="M6 3h12a1 1 0 0 1 1 1v17l-7-4.5L5 21V4a1 1 0 0 1 1-1z"/> }
        @case ('moon') { <path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z"/> }
        @case ('close') { <path d="M6 6l12 12M18 6L6 18"/> }
        <!-- Being told: the one question the app asks that is about nothing
             already on the page, so it wears neither the bin nor the «!». -->
        @case ('bell') { <path d="M6 9a6 6 0 0 1 12 0c0 3.5 1 5 1.8 5.8H4.2C5 14 6 12.5 6 9z"/><path d="M10 19a2 2 0 0 0 4 0"/> }
        @case ('eye') {
          <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>
        }
        @case ('share') {
          <!-- Shared with the animal's owner, or not yet: an open hand holding
               something out, filled in when it has been shared ('shared'). -->
          <circle cx="18" cy="6" r="2.6"/><circle cx="6" cy="12" r="2.6"/><circle cx="18" cy="18" r="2.6"/>
          <path d="M8.3 10.8l7.4-3.6M8.3 13.2l7.4 3.6"/>
        }
        @case ('shared') {
          <circle cx="18" cy="6" r="2.6" fill="currentColor"/><circle cx="6" cy="12" r="2.6" fill="currentColor"/>
          <circle cx="18" cy="18" r="2.6" fill="currentColor"/>
          <path d="M8.3 10.8l7.4-3.6M8.3 13.2l7.4 3.6"/>
        }
        @case ('eye-off') {
          <path d="M9.9 5.2A10.4 10.4 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-2.6 3.6"/>
          <path d="M6.6 6.6C3.8 8.4 2 12 2 12s3.6 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/>
          <path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="M3 3l18 18"/>
        }
        <!-- ── The sidebar's rail, and the dashboard's emblems [228] ─────────
             Line marks at the same weight as the rest: four panes for the
             dashboard, the brand's own paw for the patients, a clipboard for
             what was written at a visit, a capsule for the prescriptions, a
             carton for the materials, a card for the money. -->
        @case ('grid') {
          <rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/>
          <rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>
        }
        @case ('paw') {
          <path d="M12 13.2c-3.7 0-6.1 2.7-5.5 5.1.5 2 2.4 2.5 4 1.5.9-.6 2.1-.6 3 0 1.6 1 3.5.5 4-1.5.6-2.4-1.8-5.1-5.5-5.1Z"/>
          <ellipse cx="6.2" cy="10" rx="2.1" ry="2.7" transform="rotate(-27 6.2 10)"/>
          <ellipse cx="17.8" cy="10" rx="2.1" ry="2.7" transform="rotate(27 17.8 10)"/>
          <ellipse cx="10" cy="6.5" rx="2" ry="2.6" transform="rotate(-8 10 6.5)"/>
          <ellipse cx="14" cy="6.5" rx="2" ry="2.6" transform="rotate(8 14 6.5)"/>
        }
        @case ('users') {
          <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/>
          <path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
        }
        @case ('file') { <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6M8 13h8M8 17h6"/> }
        @case ('pill') { <path d="m10.5 20.5 10-10a4.95 4.95 0 0 0-7-7l-10 10a4.95 4.95 0 0 0 7 7ZM8.5 8.5l7 7"/> }
        @case ('box') { <path d="m21 8-9 5-9-5 9-5 9 5Z"/><path d="m3 8 9 5v9l-9-5V8ZM21 8l-9 5v9l9-5V8Z"/> }
        @case ('card') { <rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M7 15h3"/> }
        <!-- The clinic itself: the cross on its door. -->
        @case ('cross') { <path d="M10 3h4v7h7v4h-7v7h-4v-7H3v-4h7z"/> }
        <!-- What an animal *is*: the species and the breeds, kept as lists. -->
        @case ('tag') { <path d="M3 11.5V4a1 1 0 0 1 1-1h7.5L21 12.5 12.5 21z"/><circle cx="7.5" cy="7.5" r="1.4"/> }
        <!-- The ward: a cage with an animal in it for the night. -->
        @case ('bed') { <path d="M3 18V7M3 11h11a4 4 0 0 1 4 4v3M3 18h18M21 18v-3"/><circle cx="7.5" cy="8.5" r="1.6"/> }
        @case ('plus') { <path d="M12 5v14M5 12h14"/> }
        @case ('chevron') { <path d="m9 18 6-6-6-6"/> }
        @case ('clock') { <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/> }
        <!-- Nothing is wrong: the one mark on the page that reports no state. -->
        @case ('spark') { <path d="m12 3 1.1 3.5a6 6 0 0 0 4 4L21 12l-3.9 1.4a6 6 0 0 0-4 4L12 21l-1.3-3.6a6 6 0 0 0-4-4L3 12l3.7-1.5a6 6 0 0 0 4-4L12 3Z"/> }
        @case ('arrow') { <path d="M5 12h14M14 7l5 5-5 5"/> }
        <!-- The two ways back [246]: to the page before (the bar, beside the
             search) and to the top of this one (the button that floats over its
             lower right corner). The same arrow as above, turned — a mark read
             by its direction has to be the one mark at every angle, or the app
             has two arrows and the reader has to learn which means what. -->
        @case ('arrow-left') { <path d="M19 12H5M10 7l-5 5 5 5"/> }
        @case ('arrow-up') { <path d="M12 19V5M7 10l5-5 5 5"/> }
        <!-- Answering one message in particular [331]: the same arrowhead as
             those three, back the way it came — a line that goes up to the
             message above and turns into it. It is the one mark every chat
             ever written uses for this, which is the whole argument for it. -->
        @case ('reply') { <path d="M9 17l-5-5 5-5"/><path d="M4 12h9a7 7 0 0 1 7 7v1"/> }
        <!-- A like on a message [332]. Drawn as the outline every other mark
             here is, and **filled by CSS** where the reader has given it
             (.chat-like.liked in styles.css): the same shape for both states,
             so what a press did is read off the weight of it and not off a
             second mark. -->
        @case ('heart') {
          <path d="M12 19.3l-1.1-1C6.3 14.2 3.8 11.9 3.8 9.1A4.3 4.3 0 0 1 8.1 4.8c1.4 0 2.8.7 3.9 1.9 1.1-1.2 2.5-1.9 3.9-1.9a4.3 4.3 0 0 1 4.3 4.3c0 2.8-2.5 5.1-7.1 9.2l-1.1 1z"/>
        }
        @case ('menu') { <path d="M4 7h16M4 12h16M4 17h16"/> }
        @case ('upload') { <path d="M12 19V8"/><path d="M7 13l5-5 5 5"/><path d="M5 4h14"/> }
        @case ('book') { <path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 19a2 2 0 0 0 2 2h13"/> }
        @case ('logout') { <path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 8l-4 4 4 4"/><path d="M6 12h10"/> }
      }
    </svg>
  `,
})
export class Icon {
  readonly name = input.required<IconName>();
  /**
   * How big the mark is drawn, in pixels. 18 as it always was, so every call
   * already written is unchanged; the sidebar's rail and the dashboard's
   * emblems ask for their own sizes [228], which is what a mark drawn inside
   * a 38px tinted square needs and a table's edit button does not.
   */
  readonly size = input(18);
}

/** Inline SVG flags (emoji flags don't render on Windows). */
@Component({
  selector: 'app-flag',
  template: `
    @if (lang() === 'el') {
      <svg viewBox="0 0 27 18" preserveAspectRatio="none" aria-hidden="true" focusable="false">
        <rect width="27" height="18" fill="#0d5eaf"/>
        <path d="M0 3h27M0 7h27M0 11h27M0 15h27" stroke="#fff" stroke-width="2"/>
        <rect width="10" height="10" fill="#0d5eaf"/>
        <path d="M0 5h10M5 0v10" stroke="#fff" stroke-width="2"/>
      </svg>
    } @else if (lang() === 'it') {
      <!-- Green–white–red vertical thirds. -->
      <svg viewBox="0 0 3 2" preserveAspectRatio="none" aria-hidden="true" focusable="false">
        <rect width="1" height="2" fill="#009246"/>
        <rect x="1" width="1" height="2" fill="#fff"/>
        <rect x="2" width="1" height="2" fill="#ce2b37"/>
      </svg>
    } @else if (lang() === 'es') {
      <!-- Red–yellow–red bands (1:2:1); the coat of arms is left out at this size. -->
      <svg viewBox="0 0 30 20" preserveAspectRatio="none" aria-hidden="true" focusable="false">
        <rect width="30" height="20" fill="#aa151b"/>
        <rect y="5" width="30" height="10" fill="#f1bf00"/>
      </svg>
    } @else {
      <svg viewBox="0 0 60 30" preserveAspectRatio="none" aria-hidden="true" focusable="false">
        <clipPath id="uk-clip"><path d="M30 15h30v15zv15H0zH0V0zV0h30z"/></clipPath>
        <rect width="60" height="30" fill="#012169"/>
        <path d="M0 0l60 30m0-30L0 30" stroke="#fff" stroke-width="6"/>
        <path d="M0 0l60 30m0-30L0 30" clip-path="url(#uk-clip)" stroke="#c8102e" stroke-width="4"/>
        <path d="M30 0v30M0 15h60" stroke="#fff" stroke-width="10"/>
        <path d="M30 0v30M0 15h60" stroke="#c8102e" stroke-width="6"/>
      </svg>
    }
  `,
})
export class Flag {
  readonly lang = input.required<string>();
}

/** Loading indicator: two circular arrows, spinning — the DICOM viewer's alone [402] (animation in styles.css: .spin-arrows). */
@Component({
  selector: 'app-spinner',
  template: `
    <svg class="spin-arrows" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
         stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
      <path d="M21 4v5h-5"/>
      <path d="M3 20v-5h5"/>
      <path d="M4.6 9A8 8 0 0 1 19 7.5L21 9"/>
      <path d="M19.4 15A8 8 0 0 1 5 16.5L3 15"/>
    </svg>
  `,
})
export class Spinner {}
