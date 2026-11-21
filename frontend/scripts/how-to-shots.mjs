// Screenshots for the How to page (public/how-to), taken with headless Edge over the
// DevTools protocol — no packages needed. Against the running app (Apache) with the
// demo data; sign-in from the environment, never written here:
//   VETPAL_EMAIL=… VETPAL_PASSWORD=… node scripts/how-to-shots.mjs public/how-to <dicomIds> el en
// <dicomIds>: attachment IDs of a DICOM study on patient P024 for the viewer shot (upload one
// first, in the language being shot, so its title is in that language). Afterwards bump
// HOW_TO_SHOTS_VERSION in src/app/core/how-to.ts and run npm run build.
// <dicomIds> '-' leaves the viewer out; ONLY=import,import-matching retakes just those shots
// (new shots need no version bump: their names are new), and an ONLY run without notify or
// notify-off in it writes to nobody on the way past.
// The notify shots tell the owner of one appointment and one reminder occurrence of the
// demo data by email, so the ✓ and «Resend» are in the shot, and the account shots drag
// the space slider without saving — nothing else is written.
// Those emails REALLY GO OUT now (SES SMTP), to whatever MAIL_TO_ADDRESS says while that
// is set — two per language, and none at all for a row already told. Set MAIL_MAILER=log
// in backend/.env first if you would rather they didn't leave at all.
// The owners' portal shot wants a portal account as well, since it is a session of its
// own: PORTAL_EMAIL=… PORTAL_PASSWORD=… for an owner this clinic lists (see the recipe
// itself for how to make one). Without them that one shot is left out.
// THEME=dark takes the same shots in the dark theme, for public/how-to/dark (same names):
//   THEME=dark VETPAL_EMAIL=… node scripts/how-to-shots.mjs public/how-to/dark <dicomIds> el en
// Unset it is light — set on purpose, not left to the default, since the owners' portal
// defaults to dark and its shot would otherwise come out dark in the light set.
import { spawn } from 'node:child_process';
import { mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [outDir, dicomIds, ...langs] = process.argv.slice(2);
const BASE = 'http://localhost/vetpal';
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
const PORT = 9333;
const THEME = process.env.THEME === 'dark' ? 'dark' : 'light';
const profile = join(process.env.TEMP ?? '.', 'vetpal-shots-profile');
const sleep = ms => new Promise(r => setTimeout(r, ms));

const edge = spawn(EDGE, ['--headless=new', `--remote-debugging-port=${PORT}`, `--user-data-dir=${profile}`, '--no-first-run',
  '--hide-scrollbars', '--window-size=1760,900', '--force-device-scale-factor=1', 'about:blank'], { stdio: 'ignore' });

let ws;
let nextId = 1;
const waiting = new Map();
function send(method, params = {}) {
  const id = nextId++;
  ws.send(JSON.stringify({ id, method, params }));
  return new Promise((resolve, reject) => waiting.set(id, { resolve, reject }));
}
async function evaluate(expression) {
  const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
  if (r.exceptionDetails) throw new Error(r.exceptionDetails.text + ' ' + (r.exceptionDetails.exception?.description ?? ''));
  return r.result.value;
}
/**
 * Wait until the page says yes. The answer is asked for as a **boolean**: a
 * condition that is just an element (`document.querySelector('.quick-book')`)
 * is an object the protocol cannot hand back by value, so the question comes
 * home as an error rather than as a yes, is swallowed as a page still
 * navigating, and the wait then times out on a dialog that is standing wide
 * open. Every other condition in here already said `!!` or compared a number;
 * the one that didn't waited fifteen seconds and killed the run.
 */
async function waitFor(expression, timeout = 15000) {
  const start = Date.now();
  while (Date.now() - start < timeout) {
    try { if (await evaluate(`!!(${expression})`)) return; } catch { /* page navigating */ }
    await sleep(200);
  }
  throw new Error('timeout waiting for ' + expression);
}
/** The same question where a no is an answer and not a failure: «is it there, within reason?» */
const shows = (expression, timeout = 2000) => waitFor(expression, timeout).then(() => true, () => false);
/** The page is ready: Angular rendered, no loading screen, nothing pending for a moment. */
async function settled() {
  await waitFor(`document.querySelector('app-root main') && !document.querySelector('.loading-screen')`);
  // A message left over from the page before sits in the sticky top and takes itself
  // away a few seconds later, moving the whole page up under us: closed here, so a
  // shot is never framed around a bar that is about to go.
  await evaluate(`document.querySelector('.flash .btn-close')?.click()`);
  await sleep(900);
}
async function go(path) {
  await send('Page.navigate', { url: BASE + path });
  await sleep(400);
  await settled();
}
const only = process.env.ONLY ? process.env.ONLY.split(',') : null;
async function shot(name, clip) {
  if (only && !only.includes(name.replace(/^[a-z]+-/, ''))) return;
  const r = await send('Page.captureScreenshot', { format: 'webp', quality: 82, ...(clip ? { clip: { ...clip, scale: 1 } } : {}) });
  writeFileSync(join(outDir, `${name}.webp`), Buffer.from(r.data, 'base64'));
  console.log('  ', name);
}
/** Everything scrolls under the sticky top, so that is what a scroll has to clear. */
const UNDER_TOP = `((document.querySelector('.app-top')?.offsetHeight ?? 60) + 16)`;
/**
 * Put what the shot is about just under the sticky top. Done again until it
 * lands, because the page is still settling while we scroll (a photo arrives,
 * a child list fills in, the flash bar above fades away): one scroll worked
 * out before any of that leaves the headline cut in half by the navbar.
 */
const scrollTo = async selectorJs => {
  const correct = () => evaluate(`(() => { const el = ${selectorJs}; if (!el) return null;
    const delta = el.getBoundingClientRect().top - ${UNDER_TOP};
    if (Math.abs(delta) > 2) window.scrollBy(0, delta);
    return delta; })()`);
  let found = false;
  for (let i = 0; i < 4; i++) {
    const off = await correct();
    if (off === null) return false;
    found = true;
    if (Math.abs(off) <= 2) break;
    await sleep(250);
  }
  // A last look once the page has stopped moving: a card loses a few pixels as its
  // own parts arrive (the medications card, the pet.gov.gr summary), and a scroll
  // that was right a moment ago leaves the headline half under the navbar.
  await sleep(600);
  await correct();
  return found;
};
/** The account's language wins over the browser's, so each language is set on the account (null: none). */
const API = '/vetpal/backend/public/api/';
const accountLocale = () => evaluate(`fetch('${API}user', { headers: { Accept: 'application/json' } }).then(r => r.json()).then(d => d.user.locale ?? null)`);
const setAccountLocale = locale => evaluate(`(() => {
  const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
  return fetch('${API}user/locale', { method: 'PUT', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf },
    body: JSON.stringify({ locale: ${JSON.stringify(locale)} }) }).then(r => r.status);
})()`);
/**
 * Make sure a part of a card is open, by its headline, and say whether the
 * card has that part at all. Only a patient's card folds: everywhere else the
 * headline is plain text and the part is already there, so there is nothing
 * to click.
 */
const openSection = text => evaluate(`(() => {
  const label = ${JSON.stringify(text)};
  const head = [...document.querySelectorAll('.section-head > button, .section-head > .section-plain')]
    .find(h => h.textContent.trim().replace(/^[▾▸]/, '').trim().startsWith(label));
  if (!head) return false;
  if (head.tagName === 'BUTTON' && head.getAttribute('aria-expanded') !== 'true') head.click();
  return true;
})()`);
/** The same part, opened and then scrolled to, its headline at the top of the shot. */
const openAt = async text => {
  if (!await openSection(text)) return false;
  await sleep(400);
  await scrollTo(`[...document.querySelectorAll('.section-head')]
    .find(h => h.textContent.trim().replace(/^[▾▸]/, '').trim().startsWith(${JSON.stringify(text)}))`);
  await sleep(300);
  return true;
};
const heading = text =>`[...document.querySelectorAll('h2')].find(h => h.textContent.trim().startsWith(${JSON.stringify(text)}))`;

/**
 * The week the calendar is shot in and the slot booked into, worked out from
 * today rather than written down. The demo diary is seeded around whenever it
 * was last run (DemoDiarySeeder: six weeks back, three ahead), so a date typed
 * in here draws an emptier and emptier grid as the weeks go by — and a day
 * written down beside a week that doesn't contain it belongs to no column of
 * the page at all, which is a click on nothing and a wait for a dialog that
 * never opens. The coming Monday, and the Tuesday of its week: ahead of today,
 * so the week is one a clinic would be looking at and the slot one it could
 * still book.
 */
const ymd = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const WEEK = (() => { const d = new Date(); d.setDate(d.getDate() + ((8 - (d.getDay() || 7)) % 7 || 7)); return ymd(d); })();
const SLOT_DAY = (() => { const d = new Date(`${WEEK}T12:00`); d.setDate(d.getDate() + 1); return ymd(d); })();
const SLOT_TIME = '10:00';

/**
 * Tell the first owner one of the dashboard's lists can still reach by email,
 * and give back that record's id. Email is the right channel for a shot: it
 * costs the clinic nothing, so the ✓ and «Resend» can be shown. The message
 * does go out (see the note at the top), and an owner already told is left
 * alone — so a second run of this sends nothing. `kind` is the table its rows
 * link to: appointments for the upcoming ones, reminders for the notifications.
 */
const tellOwner = kind => evaluate(`(() => {
  const link = 'a[href*="/records/${kind}/"]';
  const rows = [...document.querySelectorAll('.data-table tbody tr')].filter(r => r.querySelector(link));
  const id = tr => tr.querySelector(link).getAttribute('href').split('/records/${kind}/')[1].split('?')[0];
  const email = tr => { const b = tr.querySelectorAll('app-notify-button'); return b[b.length - 1]; }; // SMS, then email
  const reachable = tr => email(tr) && email(tr).querySelector('button:not([disabled])');
  // One already told, and still within reach: nothing to send for the shot.
  const told = rows.find(tr => reachable(tr) && email(tr).querySelector('.notify-sent'));
  if (told) return id(told);
  const next = rows.find(tr => reachable(tr));
  if (!next) return null;
  reachable(next).click();
  return id(next);
})()`);

/**
 * A visit of this clinic to show, found rather than written down: one that has
 * materials on it, so the materials shot has something in it. A record code
 * written in here rots the moment the demo data changes — and the shot then
 * quietly becomes a picture of "record not found".
 */
const aVisit = () => evaluate(`(async () => {
  const get = async (table, params) => {
    const r = await fetch('${API}records/' + table + params, { headers: { Accept: 'application/json' } });
    return r.ok ? (await r.json()).data ?? [] : [];
  };
  const used = await get('stock_usage', '?limit=1');
  if (used[0]?.record_id) return used[0].record_id;
  const visits = await get('clinical_history', '?limit=1&sort=visit_date&dir=desc');
  return visits[0]?.record_id ?? null;
})()`);

/** A clients and a pets file as another program would export them (made-up people), in the shot's language. */
function sampleExports(lang) {
  const el = lang === 'el';
  const dir = join(tmpdir(), 'vetpal-shots-import');
  mkdirSync(dir, { recursive: true });
  const clients = el
    ? 'Κωδικός;Ονοματεπώνυμο;Κινητό;E-mail;Α.Φ.Μ.;Υπόλοιπο\nK1023;Ελένη Μαυρίδου;6944123456;eleni@example.com;094019245;0\nK1024;Γιώργος Σταθόπουλος;6977654321;;;12,50\n'
    : 'Client code;Full name;Mobile;E-mail;VAT;Balance\nK1023;Helen Marsh;07700900123;helen@example.com;;0\nK1024;George Stanton;07700900456;;;12.50\n';
  const pets = el
    ? 'Όνομα ζώου,Είδος,Ράτσα,Φύλο,Ημερομηνία γέννησης,Πελάτης\nΜπόμπος,Σκύλος,Λαμπραντόρ,Αρσενικό,12/04/2021,Ελένη Μαυρίδου\nΖιζή,Γάτα,,Θηλυκό,03/09/2019,Γιώργος Σταθόπουλος\n'
    : 'Pet name,Species,Breed,Sex,Date of birth,Owner\nBobby,Dog,Labrador,Male,12/04/2021,Helen Marsh\nZiggy,Cat,,Female,03/09/2019,George Stanton\n';
  const paths = [join(dir, el ? 'πελάτες.csv' : 'clients.csv'), join(dir, el ? 'ζώα.csv' : 'pets.csv')];
  writeFileSync(paths[0], clients);
  writeFileSync(paths[1], pets);
  return paths;
}

let originalLocale;
try {
  let targets;
  for (let i = 0; i < 50; i++) {
    try { targets = await (await fetch(`http://127.0.0.1:${PORT}/json/list`)).json(); if (targets.length) break; } catch { /* starting */ }
    await sleep(200);
  }
  const page = targets.find(t => t.type === 'page');
  ws = new WebSocket(page.webSocketDebuggerUrl);
  await new Promise(r => ws.addEventListener('open', r));
  ws.addEventListener('message', e => {
    const m = JSON.parse(e.data);
    if (m.id && waiting.has(m.id)) { (m.error ? waiting.get(m.id).reject : waiting.get(m.id).resolve)(m.error ?? m.result); waiting.delete(m.id); }
  });
  await send('Page.enable');
  await send('Runtime.enable');
  await send('Emulation.setDeviceMetricsOverride', { width: 1760, height: 900, deviceScaleFactor: 1, mobile: false });

  // Sign in once (the session cookie is shared by both languages).
  await send('Page.navigate', { url: BASE + '/login' });
  // The form posts for real (so a password manager sees it), and its hidden _token
  // arrives with the CSRF cookie. In a browser that has never been here, the login page
  // asks for the token and for the maintenance flag in the same breath, and with no
  // session cookie yet each answer starts a session of its own: the second one wins, and
  // the token in the form belongs to a session that is gone (419 → ?failed=stale). So the
  // field is filled again from a token asked for on its own, once a session is in hand.
  await waitFor(`!!document.querySelector('#login-email') && !!document.querySelector('input[name=_token]')?.value`);
  await evaluate(`fetch('${API}../csrf-token', { headers: { Accept: 'application/json' } })
    .then(r => r.json()).then(d => { document.querySelector('input[name=_token]').value = d.token; })`);
  await evaluate(`(() => { document.querySelector('#login-email').value = ${JSON.stringify(process.env.VETPAL_EMAIL ?? '')};
    document.querySelector('#login-password').value = ${JSON.stringify(process.env.VETPAL_PASSWORD ?? '')};
    document.querySelector('form').requestSubmit(); })()`);
  await waitFor(`location.pathname === '/vetpal/' && !!document.querySelector('.stat')`);
  originalLocale = await accountLocale();

  for (const lang of langs) {
    console.log(lang);
    mkdirSync(outDir, { recursive: true });
    const name = n => `${lang}-${n}`;
    await setAccountLocale(lang);
    await evaluate(`localStorage.setItem('vetpal.locale', '${lang}')`);
    // Read by public/boot.js before the first frame of every page go() opens.
    await evaluate(`localStorage.setItem('vetpal.theme', '${THEME}')`);
    await go('/'); await shot(name('dashboard'));
    await scrollTo(heading(lang === 'el' ? 'Χαμηλό απόθεμα' : 'Low stock')); await sleep(300); await shot(name('dashboard-stock'));
    // One box for the whole clinic: the bar's own field, with a pet's name typed
    // into it and the answers under it — a pet, whose it is and its hours at
    // once. The box in the bar *is* the box [234]: nothing opens over the page,
    // so there is nothing to open and nothing to click away — the shot is the
    // page with its dropdown down, and a blur takes the dropdown back so the
    // next shot is not taken through it.
    await go('/');
    await evaluate(`(() => {
      const box = document.querySelector('.search-input');
      if (!box) return;
      box.focus();
      box.value = ${JSON.stringify('Λού')};
      box.dispatchEvent(new Event('input', { bubbles: true }));
    })()`);
    await waitFor(`document.querySelectorAll('.search-hit').length > 0`);
    await sleep(300); await shot(name('search'));
    await evaluate(`document.querySelector('.search-input')?.blur()`);
    // The grid itself is waited for, not just the page: it is drawn only once
    // the week's appointments are in (`ready()` in calendar-page.ts), and the
    // read is a background one — so there is no loading screen for settled()
    // to wait on, and both the shot and the click below would otherwise land
    // on a toolbar with nothing under it.
    await go(`/calendar?week=${WEEK}`);
    await waitFor(`document.querySelectorAll('.cal-slot').length > 0`);
    await sleep(500); await shot(name('calendar'));
    // Booking from a slot, over the week: the little box the calendar opens,
    // with a pet chosen so the owner and their phone show under it.
    await evaluate(`document.querySelector('.cal-day[data-date="${SLOT_DAY}"] .cal-slot[data-time="${SLOT_TIME}"]')?.click()`);
    await waitFor(`document.querySelector('.quick-book')`);
    await evaluate(`(() => {
      const box = document.querySelector('#quick-patient');
      if (!box) return;
      box.focus();
      box.value = ${JSON.stringify('Λούνα')};
      box.dispatchEvent(new Event('input', { bubbles: true }));
    })()`);
    await sleep(300);
    await evaluate(`document.querySelector('.combo-list li')?.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))`);
    await sleep(400); await shot(name('quick-appointment'));
    await evaluate(`document.querySelector('.dialog-backdrop')?.click()`);
    await sleep(300);
    await go(`/records/appointments/new?start_time=${SLOT_DAY}T${SLOT_TIME}`); await shot(name('appointment-new'));
    // An owner's card, open on its details: where their email address stands with
    // them (confirmed, or waiting with the link to send again). Nothing is written.
    await go('/records/owners/O001');
    if (await openSection(lang === 'el' ? 'Στοιχεία' : 'Details')) {
      await sleep(400);
      await scrollTo(`document.querySelector('.form-text.confirmed, .unconfirmed-note') ?? document.querySelector('#f-email')`);
      await sleep(300); await shot(name('owner-email'));
    } else {
      console.log('    (no owner O001 in this clinic: owner-email left out)');
    }
    // The clinic's own message to an owner, further down the same card: typed
    // in and left there. Send email is never pressed, so nothing goes out —
    // unlike the notify shots below, which really do write to an owner.
    if (await openSection(lang === 'el' ? 'Μήνυμα στον ιδιοκτήτη' : 'Write to the owner')) {
      await sleep(400);
      await evaluate(`(() => {
        const fill = (id, text) => { const el = document.getElementById(id); if (!el) return;
          el.value = text; el.dispatchEvent(new Event('input', { bubbles: true })); };
        fill('owner-message-subject', ${JSON.stringify(lang === 'el' ? 'Τα αποτελέσματα των εξετάσεων' : 'The test results')});
        fill('owner-message-body', ${JSON.stringify(lang === 'el'
          ? 'Καλησπέρα σας,\n\nτα αποτελέσματα ήρθαν και είναι όλα καλά. Περάστε από το ιατρείο όποτε σας βολεύει για να τα δούμε μαζί.'
          : 'Good afternoon,\n\nthe results are in and everything is fine. Drop by whenever it suits you and we will go through them together.')});
      })()`);
      await scrollTo(`document.querySelector('app-owner-message-card')`);
      await sleep(300); await shot(name('owner-message'));
    } else {
      console.log('    (owner O001 has no address to write to: owner-message left out)');
    }
    await go('/records/patients'); await shot(name('patients'));
    // The card as it opens: the photo and every part folded under its headline.
    await go('/records/patients/P024'); await shot(name('patient'));
    // Current medications (a card of its own, never folded) with the files opened under it.
    await openSection(lang === 'el' ? 'Αρχεία' : 'Files');
    await scrollTo(`document.querySelector('app-current-medications')`); await sleep(400); await shot(name('patient-files'));
    // The share button on a file's row, which is the whole of putting a file in
    // the owners' portal. Only the files table, scrolled to and not pressed:
    // pressing it would really show that file to that owner.
    await scrollTo(`document.querySelector('app-attachments .data-table')`);
    await sleep(300); await shot(name('portal-share'));
    // Saving a whole study: the folder arrow on the row of a DICOM study, which
    // is one row and many images. The button is hovered (so it is lit in the
    // shot) and never pressed — pressing it opens the browser's own folder
    // dialog, which nothing here could answer. Close up on the row itself: at
    // the width of the page the arrow this step is about is a few pixels.
    const saving = await evaluate(`(() => {
      // The row's buttons are share (which carries aria-pressed), this one, and delete (.danger).
      const b = [...document.querySelectorAll('app-attachments .row-actions button.icon-btn:not(.danger)')]
        .find(x => !x.hasAttribute('aria-pressed'));
      if (!b) return null;
      const box = b.getBoundingClientRect();
      const row = b.closest('tr').getBoundingClientRect();
      const head = document.querySelector('app-attachments thead').getBoundingClientRect();
      const table = document.querySelector('app-attachments .data-table').getBoundingClientRect();
      // The pointer is aimed in the window's own coordinates, where the button
      // is; the clip is cut out of the **page**, so it has to carry the scroll
      // with it. Without that the strip taken is as far above the row as the
      // page is scrolled down — a picture of the background, which is what
      // this shot had quietly become.
      return { x: box.x + box.width / 2, y: box.y + box.height / 2,
        clip: { x: Math.round(table.x + scrollX) - 8, y: Math.round(head.top + scrollY) - 8,
          width: Math.round(table.width) + 16, height: Math.round(row.bottom - head.top) + 16 } };
    })()`);
    if (saving) {
      await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: saving.x, y: saving.y });
      await sleep(400); await shot(name('save-study'), saving.clip);
      await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 5, y: 5 }); // off the button again
    } else {
      console.log('    (no DICOM study of several images on this patient: save-study left out)');
    }
    // The lists of related records, opened: a folded headline shows nothing of them.
    await openSection(lang === 'el' ? 'Ιατρικό ιστορικό' : 'Clinical History');
    await openAt(lang === 'el' ? 'Ραντεβού' : 'Appointments');
    await shot(name('patient-related'));
    const visit = await aVisit();
    if (visit) {
      await go(`/records/clinical_history/${visit}`);
      await openAt(lang === 'el' ? 'Υλικά που χρησιμοποιήθηκαν' : 'Materials used');
      await shot(name('visit-materials'));
      await go(`/records/clinical_history/${visit}`); await shot(name('visit'));
    } else {
      console.log('    (no visit in this clinic: visit, visit-materials left out)');
    }
    // The ward week [250]: this week and not a fixed one, since the stays the
    // demo seeds are counted from today (DemoCareSeeder) — two animals in now,
    // the days they are expected out drawn lighter after today, and the four
    // colours named and switchable under the toolbar.
    // The stays arrive after the grid here (the grid is drawn first on purpose,
    // so the days never jump), so the bars are waited for and not the page.
    await go('/calendar?tab=ward');
    await waitFor(`document.querySelectorAll('.ward-bar').length > 0`, 10000)
      .catch(() => console.log('    (no stays in the ward this week)'));
    await sleep(500); await shot(name('ward'));
    await go('/records/medications/new?patient_id=P024'); await shot(name('medication-new'));
    await go('/records/reminders'); await shot(name('reminders'));
    await go('/records/reminders/new?patient_id=P024'); await shot(name('reminder-new'));
    // Telling the owners: one email per dashboard list, so the ✓ and «Resend» are
    // in the shot, then the card and the lists under it.
    await go('/');
    // ONLY= something else must not write to an owner on the way past: these two
    // are the one place a shot sends a message, and shot() itself is too late.
    const telling = !only || only.includes('notify') || only.includes('notify-off');
    const toldAbout = telling ? await tellOwner('appointments') : null;
    if (telling) await tellOwner('reminders');
    await sleep(1200);
    await scrollTo(heading(lang === 'el' ? 'Ενημέρωση ιδιοκτητών' : 'Tell the owners')); await sleep(400);
    await shot(name('notify'));
    // Calling one off: the delete question, which offers to tell the owner it is
    // off — and is cancelled, so nothing is deleted.
    if (toldAbout) {
      await go(`/records/appointments/${toldAbout}`);
      await evaluate(`document.querySelector('main .btn-outline-danger:not([disabled])')?.click()`);
      await waitFor(`!!document.querySelector('.dialog-choices')`, 8000)
        .catch(() => console.log('    (no channel on offer for this appointment)'));
      await sleep(400); await shot(name('notify-off'));
      await evaluate(`document.querySelector('.dialog-actions .btn-outline-secondary')?.click()`); await sleep(300);
    } else {
      console.log('    (no owner to tell: notify, notify-off left out)');
    }
    await go('/records/products'); await shot(name('materials'));
    // The Materials group of the menu, open. The menu is the rail down the left
    // now [228] and no longer a row of dropdowns over the page, so the shot is
    // the rail itself and not a strip off the top — a group opens **in place**,
    // pushing the rest of the column down, and that is what there is to show.
    // Which group is found by opening each in turn until the one holding the
    // materials list is the one that is open: the groups are in no order this
    // script should know, and their headings are in whatever language is being
    // shot.
    // Asked before anything is clicked: the group the page itself is in opens
    // by itself, and on the materials list that is this one — so the commonest
    // case is no clicking at all, and a click would **close** it. Each try
    // then waits for the answer rather than sleeping at it: a group opens on
    // the next frame, and this page has a long list and its icons to draw
    // first, which is enough to make a fixed pause miss every group in turn.
    const materialsOpen = `document.querySelector('.nav-group a[href$="/records/products"]')`;
    let materialsMenu = await shows(materialsOpen);
    for (let i = 0; i < 8 && !materialsMenu; i++) {
      if (!await evaluate(`(() => { const b = [...document.querySelectorAll('.main-nav > button.nav-item-link')][${i}];
        if (!b) return false; b.click(); return true; })()`)) break;
      materialsMenu = await shows(materialsOpen);
    }
    if (materialsMenu) {
      const rail = await evaluate(`(() => { const r = document.querySelector('.sidebar').getBoundingClientRect();
        return { x: scrollX, y: Math.round(r.top + scrollY), width: Math.round(r.right) + 16, height: Math.round(r.height) }; })()`);
      await shot(name('menu-materials'), rail);
    } else {
      console.log('    (no group of the menu holds the materials: menu-materials left out)');
    }
    await go('/records/stock_batches?sort=expiry_date'); await shot(name('batches'));
    await go('/stock/register?from=2026-10-01&to=2026-10-31'); await shot(name('register'));
    // Import: the start page, then two sample exports read (only analysed: nothing is imported).
    await go('/import'); await shot(name('import'));
    const files = sampleExports(lang);
    const doc = await send('DOM.getDocument', { depth: -1 });
    const input = await send('DOM.querySelector', { nodeId: doc.root.nodeId, selector: '.import-drop input[type=file]' });
    await send('DOM.setFileInputFiles', { nodeId: input.nodeId, files });
    await waitFor(`document.querySelectorAll('main .card').length === 2`, 20000);
    await evaluate(`document.querySelector('main .card .btn-outline-secondary').click()`); await sleep(500);
    await shot(name('import-matching'));
    // The account: the plans on offer, then the space slider one block up
    // (shown, never saved) so the rate under it follows, then every charging
    // period over the page.
    await go('/profile');
    await waitFor(`!!document.querySelector('#profile-space')`, 10000); // the cards come with their own answers
    // The plans, read and not pressed: pressing one would make an order and
    // leave the page. Waited for on its own — it is a card of its own answer.
    if (await waitFor(`document.querySelectorAll('#plan .plan-card').length > 0`, 8000).then(() => true, () => false)) {
      await scrollTo(`document.querySelector('#plan')`); await sleep(400); await shot(name('plan'));
      // Leaving, under the cards: the day it would end and what is kept until when.
      // Read and not pressed either — the button would end the subscription.
      if (await evaluate(`!!document.querySelector('#plan .plan-leaving')`)) {
        await scrollTo(`document.querySelector('#plan .plan-leaving')`); await sleep(400); await shot(name('cancel'));
      } else {
        console.log('    (this account has nothing to cancel: cancel left out)');
      }
    } else {
      console.log('    (this account is shown no plans: plan left out)');
    }
    await evaluate(`(() => { const r = document.querySelector('#profile-space');
      if (!r || +r.value + +r.step > +r.max) return false;
      r.value = +r.value + +r.step; r.dispatchEvent(new Event('input')); return true; })()`);
    await scrollTo(`document.querySelector('#space')`); await sleep(400); await shot(name('account'));
    if (await evaluate(`!!document.querySelector('#bills a[href="#bills"]')`)) {
      await evaluate(`document.querySelector('#bills a[href="#bills"]').click()`);
      await waitFor(`!!document.querySelector('.bill-panel')`, 8000);
      await sleep(400); await shot(name('bills'));
    } else {
      console.log('    (this account has no charging periods: bills left out)');
    }
    // The owners' portal, which is a session of its own: signed into through its
    // own login form, with an account for an owner this clinic lists. Make one
    // first (the link flow is by email, so the shot can't ask for it):
    //   php artisan tinker --execute="App\Models\PortalUser::create(['name' => 'Μαρία Παπαδοπούλου', 'email' => 'maria@example.com', 'password' => '…', 'password_set_at' => now()]);"
    // then run with PORTAL_EMAIL=… PORTAL_PASSWORD=…. Without them it is left out.
    if (process.env.PORTAL_EMAIL && process.env.PORTAL_PASSWORD) {
      await go('/portal/login');
      await waitFor(`!!document.querySelector('#portal-email')`, 8000);
      await evaluate(`(() => { document.querySelector('#portal-email').value = ${JSON.stringify(process.env.PORTAL_EMAIL)};
        document.querySelector('#portal-password').value = ${JSON.stringify(process.env.PORTAL_PASSWORD)};
        document.querySelector('form').requestSubmit(); })()`);
      // The pets arrive with the page: its own read, not the clinic's metadata.
      if (await waitFor(`location.pathname.startsWith('/vetpal/portal') && !!document.querySelector('.portal-pets')`, 10000)
        .then(() => true, () => false)) {
        await settled(); await shot(name('portal'));
      } else {
        console.log('    (the portal account could not sign in: portal left out)');
      }
      // Back to the clinic's own session for whatever follows: the two are
      // different guards on the one cookie, so signing in here signed nobody out.
      await go('/');
    } else {
      console.log('    (no PORTAL_EMAIL / PORTAL_PASSWORD given: portal left out)');
    }
    if (dicomIds === '-') continue;
    await go(`/viewer?files=${dicomIds}&return=/records/patients/P024`);
    await waitFor(`!document.querySelector('.dv-message')`, 20000); await sleep(800);
    // Show a measurement: drag across the image with the Measure tool.
    await evaluate(`[...document.querySelectorAll('.dv-toolbar .btn')].find(b => b.textContent.trim() === ${JSON.stringify(lang === 'el' ? 'Μέτρηση' : 'Measure')})?.click()`);
    const box = await evaluate(`(() => { const r = document.querySelector('.dv-stage').getBoundingClientRect(); return { x: r.x, y: r.y, w: r.width, h: r.height }; })()`);
    const [x1, y1, x2, y2] = [box.x + box.w * 0.42, box.y + box.h * 0.3, box.x + box.w * 0.58, box.y + box.h * 0.62];
    await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: x1, y: y1, button: 'left', clickCount: 1 });
    for (let k = 1; k <= 8; k++) await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: x1 + (x2 - x1) * k / 8, y: y1 + (y2 - y1) * k / 8, button: 'left', buttons: 1 });
    await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: x2, y: y2, button: 'left', clickCount: 1 });
    await sleep(400); await shot(name('viewer'));
  }
} finally {
  if (originalLocale !== undefined) await setAccountLocale(originalLocale).catch(() => undefined);
  ws?.close();
  edge.kill();
  await sleep(500);
  try { rmSync(profile, { recursive: true, force: true }); } catch { /* still locked */ }
}
