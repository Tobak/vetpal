import { inject } from '@angular/core';
import { Flash } from '../core/flash';
import { I18n } from '../core/i18n';
import { SLOW_POLL_MS, pollWhileVisible } from '../core/poll';
import { fileRows } from '../shared/file-rows';
import { PortalAppointment, PortalFile, PortalReminder } from './portal-data';

/**
 * The three lists a portal page watches. Both of its pages carry all three, so
 * either payload is one of these without being made to say so.
 */
export interface PortalWatched {
  appointments: PortalAppointment[];
  reminders: PortalReminder[];
  files: PortalFile[];
}

/** What a clinic has done since the page last looked. */
interface News {
  booked: number;
  moved: number;
  due: number;
  shared: number;
}

/** The three lists as they stood, in the shapes the comparison needs. */
interface Snapshot {
  /** Appointment (clinic + code) => the hour it was at, so a move is seen as a move. */
  appointments: Map<string, string>;
  reminders: Set<string>;
  files: Set<string>;
}

/**
 * Keep a portal page up to date with what its clinic has done since it opened,
 * and say what an owner reading the page would otherwise never learn without
 * reloading it: an appointment **booked**, an appointment **moved**, something
 * new their animals are **due**, a file **shared**. The visits and the animals
 * themselves ride along in the same payload and simply become right.
 *
 * Both of the portal's pages take it (the first one and an animal's), since
 * all four things are listed in both places. It is a function and not a
 * component because what it needs is each page's own two halves: the lists as
 * they stand, and how that page reads itself again.
 *
 * `page` answers null while the page has not loaded yet, which is what keeps a
 * first load from being reported as news: a tab opened and looked away from
 * before its answer came back would otherwise count everything in it as new.
 *
 * `at` says **which** page the lists belong to, for the same reason: an animal
 * opened while a read was on its way would otherwise have its own lists held up
 * against the last animal's and every row in them read as news. The first page
 * is only ever itself and answers the same thing always.
 */
export function watchPortalPage(page: () => PortalWatched | null, read: () => Promise<void>,
  at: () => string = () => ''): void {
  const flash = inject(Flash);
  const i18n = inject(I18n);
  let asking = false;

  const again = async (): Promise<void> => {
    const before = page();
    if (before === null || asking || document.visibilityState !== 'visible') return;
    const [was, where] = [snapshot(before), at()];
    asking = true;
    try {
      await read();
    } finally {
      asking = false;
    }
    const now = page();
    if (now !== null && at() === where) {
      say(news(was, snapshot(now)), flash, i18n);
    }
  };

  // Seldom, and at once on coming back to the tab — core/poll.ts says why.
  pollWhileVisible(again, SLOW_POLL_MS);
}

function snapshot(page: PortalWatched): Snapshot {
  return {
    appointments: new Map(page.appointments.map(a => [`${a.clinic_id}|${a.id}`, a.start_time])),
    // **Not** the row's id: a reminder's occurrences are thrown away and remade
    // on every save of the reminder it belongs to (App\Services\NotificationService),
    // so by id a clinic correcting a title would hand the owner «6 new reminders»
    // for the six they already had. What makes an occurrence the same occurrence
    // is what NotificationRepository::replaceForReminder carries the stamps over by:
    // the animal and the day it falls on, with the title beside them.
    reminders: new Set(page.reminders.map(r => `${r.clinic_id}|${r.patient_id}|${r.due_date}|${r.title}`)),
    files: new Set(documents(page.files)),
  };
}

/**
 * Only what has **arrived** or **moved** is news; nothing is ever said about a
 * row that has gone. A list of what is coming loses a row for reasons that are
 * no news at all — an hour that simply passes drops off it, and the first page
 * carries the nearest PortalService::AHEAD 20 across every animal, so booking
 * one can push the twentieth off the end. A «cancelled» message read off a
 * disappearance would be a lie as often as not, and the clinic tells an owner
 * an appointment is off in the message it sends them (NotifyService::calledOff),
 * which is the one place that knows it really is off.
 */
function news(was: Snapshot, now: Snapshot): News {
  let booked = 0;
  let moved = 0;
  for (const [key, at] of now.appointments) {
    const before = was.appointments.get(key);
    if (before === undefined) {
      booked++;
    } else if (before !== at) {
      moved++;
    }
  }

  return {
    booked,
    moved,
    due: [...now.reminders].filter(key => !was.reminders.has(key)).length,
    shared: [...now.files].filter(key => !was.files.has(key)).length,
  };
}

/**
 * One message, the flash bar showing one at a time: the kind of news where
 * there is one kind of it, and otherwise a sentence that promises no more than
 * it can keep. Fragments joined together would read as English word order in
 * every language, so each of these is a whole sentence of its own.
 */
function say(what: News, flash: Flash, i18n: I18n): void {
  const kinds = [what.booked, what.moved, what.due, what.shared].filter(n => n > 0);
  if (!kinds.length) {
    return;
  }
  if (kinds.length > 1) {
    flash.next(i18n.t('Your records here have just been updated.'));
  } else if (what.booked) {
    flash.next(what.booked === 1
      ? i18n.t('A new appointment has been booked for you.')
      : i18n.t('%d new appointments have been booked for you.', what.booked));
  } else if (what.moved) {
    flash.next(what.moved === 1
      ? i18n.t('An appointment has been moved to another time.')
      : i18n.t('%d appointments have been moved to another time.', what.moved));
  } else if (what.due) {
    flash.next(what.due === 1
      ? i18n.t('There is a new reminder for your animals.')
      : i18n.t('There are %d new reminders for your animals.', what.due));
  } else {
    flash.next(what.shared === 1
      ? i18n.t('A new file has been shared with you.')
      : i18n.t('%d new files have been shared with you.', what.shared));
  }
}

/**
 * What the reader would count as one file, which is what the list draws:
 * `fileRows` is asked rather than the rows counted here, so a DICOM study that
 * is one line for the vet and one line for the owner is also **one** new
 * thing — not the hundred and sixty-one images it is made of.
 */
function documents(files: PortalFile[]): string[] {
  return fileRows(files).map(row => (row.study ? `S${row.first.study_uid}` : `F${row.first.id}`));
}
