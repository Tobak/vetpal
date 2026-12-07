import { AfterViewChecked, Component, ElementRef, HostListener, computed, inject, viewChild } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Activity, ActivityEntry } from '../core/activity';
import { I18n } from '../core/i18n';
import { covered } from '../core/key-nav';
import { Meta } from '../core/meta';
import { Icon } from './icons';
import { initialsOf } from './initials';

/**
 * Each act, as words. Labels and not sentences, so they translate in every
 * language without a Greek article having to agree with anything: «Μαρία ·
 * Δημιουργία · Ραντεβού «Λούνα · 20/11 09:00»». Keyed by the server's
 * `ActivityService::ACTIONS`.
 */
/** How near the foot of the list starts asking for the next forty [344][353]: a few lines' slack. */
const NEAR_FOOT_PX = 120;

const SAYS: Record<string, string> = {
  created: 'Created',
  updated: 'Changed',
  deleted: 'Deleted',
  told_sms: 'Told the owner by SMS',
  told_email: 'Told the owner by email',
  told_all: 'Told the day’s owners',
  vet_invited: 'Sent the vet a calendar invitation',
  vet_cancelled: 'Sent the vet a cancellation',
  file_added: 'Added a file',
  file_deleted: 'Deleted a file',
  study_deleted: 'Deleted an imaging study',
  files_shared: 'Shared files with the owner',
  files_unshared: 'Stopped sharing files',
  photo_set: 'Set the photo',
  photo_removed: 'Removed the photo',
  request_booked: 'Booked a request',
  request_declined: 'Declined a request',
  order_ready: 'Set an order aside',
  order_collected: 'Handed over an order',
  order_declined: 'Declined an order',
  imported: 'Imported',
  merged: 'Merged',
  starter_added: 'Added from the starter list',
  owner_messaged: 'Wrote to the owner',
  owner_link_sent: 'Sent a confirmation link',
  colleague_invited: 'Invited a colleague',
  colleague_removed: 'Removed a colleague',
};

/**
 * **The clinic's activity log** [342], in a panel over the page in the
 * chat's corner and of the chat's shape (`.chat-dock`), because it is read
 * the same way: in the middle of doing something else, and closed again.
 *
 * A day at a time — today when it opens, the arrows in its head stepping
 * back, never into a day still to come. Each line is **when · who · what ·
 * which record**; the record is a link while it is there to open and plain
 * words once it has been deleted. What the **others** did since this reader
 * last looked is marked until the panel is shut. Today updates by itself
 * while the panel is open (`core/activity.ts`).
 *
 * Plain text, drawn by interpolation. Escape shuts it unless something is
 * drawn over the page, as the chat's does; it is not modal.
 */
@Component({
  selector: 'app-activity-dock',
  imports: [RouterLink, Icon],
  template: `
    @if (activity.exists() && activity.open()) {
      <section class="chat-dock activity-dock" id="activity-dock" [attr.aria-label]="i18n.t('Activity')"
               animate.enter="dock-emerge" animate.leave="dock-sink">
        <header class="chat-head">
          <app-icon name="clock" [size]="17" />
          <strong class="chat-title">{{ i18n.t('Activity') }}</strong>
          <span class="activity-day">
            <button type="button" class="icon-btn" (click)="activity.step(-1)" [disabled]="activity.loading()"
                    [attr.aria-label]="i18n.t('The day before')" [title]="i18n.t('The day before')">
              <app-icon name="arrow-left" [size]="15" />
            </button>
            <span>{{ dayLabel() }}</span>
            <button type="button" class="icon-btn activity-next" (click)="activity.step(1)"
                    [disabled]="activity.loading() || activity.onToday()"
                    [attr.aria-label]="i18n.t('The day after')" [title]="i18n.t('The day after')">
              <app-icon name="arrow-left" [size]="15" />
            </button>
          </span>
          <button type="button" class="btn-close" [attr.aria-label]="i18n.t('Close')" (click)="activity.shut()"></button>
        </header>
        <!-- Forty at a time [344][353]: the next forty come as the list is scrolled
             near its foot, and nothing is drawn while they do [350]. -->
        <div class="chat-list activity-list" #list aria-live="polite" (scroll)="scrolled()">
          @if (activity.loading() && !activity.entries().length) {
            <!-- Nothing spins in the panel [397]: it is simply empty until the day comes. -->
            <div class="chat-waiting"></div>
          } @else {
            @for (e of activity.entries(); track e.id) {
              <article class="activity-row" [class.new]="isNew(e)">
                <span class="avatar" aria-hidden="true">{{ letters(e.person_name) }}</span>
                <div class="activity-what">
                  <p class="activity-who">
                    <strong [class.forum-staff]="e.support">{{ e.mine ? i18n.t('You') : e.person_name }}</strong>
                    <span class="muted">{{ e.created_at.slice(11, 16) }}</span>
                  </p>
                  <p class="activity-did">
                    {{ i18n.t(says(e)) }}@if (kind(e); as k) { · {{ k }}}
                    @if (e.subject_name) {
                      <!-- &ngsp; is a space Angular keeps: a plain one between an
                           expression and an element is taken out. -->
                      &ngsp;@if (e.there && link(e); as to) {
                        <a [routerLink]="to">«{{ e.subject_name }}»</a>
                      } @else {
                        <span [class.activity-gone]="!e.there && e.subject_table">«{{ e.subject_name }}»</span>
                      }
                    }
                  </p>
                  @if (e.detail) { <p class="activity-detail muted">{{ e.detail }}</p> }
                </div>
              </article>
            } @empty {
              <p class="chat-empty">{{ i18n.t('Nothing was done on this day.') }}</p>
            }
          }
        </div>
      </section>
    }
  `,
})
export class ActivityDock implements AfterViewChecked {
  private list = viewChild<ElementRef<HTMLElement>>('list');
  protected i18n = inject(I18n);
  protected activity = inject(Activity);
  private meta = inject(Meta);
  protected readonly letters = initialsOf;

  /** «Today», «Yesterday», or the day as the reader's language writes one. */
  protected dayLabel = computed(() => {
    const day = this.activity.day();
    const today = this.activity.today();
    if (!day) return '';
    if (day === today) return this.i18n.t('Today');
    const at = new Date(day + 'T12:00:00');
    const yesterday = new Date(today + 'T12:00:00');
    yesterday.setDate(yesterday.getDate() - 1);
    if (at.toDateString() === yesterday.toDateString()) return this.i18n.t('Yesterday');

    return new Intl.DateTimeFormat(this.i18n.lang(), { weekday: 'short', day: 'numeric', month: 'short' }).format(at);
  });

  protected says(e: ActivityEntry): string {
    return SAYS[e.action] ?? e.action;
  }

  /** What kind of record it was about, where the act is about a kind: «Ραντεβού», «Ιδιοκτήτης». */
  protected kind(e: ActivityEntry): string {
    if (!e.subject_table || !this.meta.table(e.subject_table)) return '';

    return e.action === 'imported' || e.action === 'starter_added' ? this.meta.tableLabel(e.subject_table) : this.meta.singular(e.subject_table);
  }

  /** Where the record's own card is, while it is there to be opened. */
  protected link(e: ActivityEntry): string[] | null {
    return e.subject_table && e.subject_id && this.meta.table(e.subject_table) ? ['/records', e.subject_table, e.subject_id] : null;
  }

  /** Done by somebody else since this reader last looked — marked until the panel is shut. */
  protected isNew(e: ActivityEntry): boolean {
    return !e.mine && this.activity.onToday() && e.id > this.activity.seenAtOpen();
  }

  /** Near the foot of what is drawn, the next forty [344][353]. */
  protected scrolled(): void {
    const el = this.list()?.nativeElement;
    if (el && el.scrollHeight - el.scrollTop - el.clientHeight < NEAR_FOOT_PX) {
      void this.activity.older();
    }
  }

  /**
   * A page may not fill the panel, and a list with nothing to scroll fires
   * no scroll event — so the next page is asked for after a draw too, until
   * there is a scrollbar or nothing more to have (the chat's own answer [329]).
   */
  ngAfterViewChecked(): void {
    const el = this.list()?.nativeElement;
    if (el && el.scrollHeight <= el.clientHeight && this.activity.more()) {
      void this.activity.older();
    }
  }

  @HostListener('document:keydown.escape')
  protected escape(): void {
    if (this.activity.open() && !covered()) {
      this.activity.shut();
    }
  }
}
