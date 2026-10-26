// Screenshots for the How to page (public/how-to), taken with headless Edge over the
// DevTools protocol — no packages needed. Against the running app (Apache) with the
// demo data; sign-in from the environment, never written here:
//   VETPAL_EMAIL=… VETPAL_PASSWORD=… node scripts/how-to-shots.mjs public/how-to <dicomIds> el en
// <dicomIds>: attachment IDs of a DICOM study on patient P024 for the viewer shot (upload one
// first, in the language being shot, so its title is in that language). Afterwards bump
// HOW_TO_SHOTS_VERSION in src/app/core/how-to.ts and run npm run build.
// <dicomIds> '-' leaves the viewer out; ONLY=import,import-matching retakes just those shots
// (new shots need no version bump: their names are new).
import { spawn } from 'node:child_process';
import { mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [outDir, dicomIds, ...langs] = process.argv.slice(2);
const BASE = 'http://localhost/vetpal';
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe';
const PORT = 9333;
const profile = join(process.env.TEMP ?? '.', 'vetpal-shots-profile');
const sleep = ms => new Promise(r => setTimeout(r, ms));

const edge = spawn(EDGE, ['--headless=new', `--remote-debugging-port=${PORT}`, `--user-data-dir=${profile}`, '--no-first-run',
  '--hide-scrollbars', '--window-size=1366,860', '--force-device-scale-factor=1', 'about:blank'], { stdio: 'ignore' });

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
async function waitFor(expression, timeout = 15000) {
  const start = Date.now();
  while (Date.now() - start < timeout) {
    try { if (await evaluate(expression)) return; } catch { /* page navigating */ }
    await sleep(200);
  }
  throw new Error('timeout waiting for ' + expression);
}
/** The page is ready: Angular rendered, no loading screen, nothing pending for a moment. */
async function settled() {
  await waitFor(`document.querySelector('app-root main') && !document.querySelector('.loading-screen')`);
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
const scrollTo = selectorJs => evaluate(`(() => { const el = ${selectorJs}; if (!el) return false;
  window.scrollTo(0, el.getBoundingClientRect().top + window.scrollY - 70); return true; })()`);
/** The account's language wins over the browser's, so each language is set on the account (null: none). */
const API = '/vetpal/backend/public/api/';
const accountLocale = () => evaluate(`fetch('${API}user', { headers: { Accept: 'application/json' } }).then(r => r.json()).then(d => d.user.locale ?? null)`);
const setAccountLocale = locale => evaluate(`(() => {
  const xsrf = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
  return fetch('${API}user/locale', { method: 'PUT', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf },
    body: JSON.stringify({ locale: ${JSON.stringify(locale)} }) }).then(r => r.status);
})()`);
const heading = text =>`[...document.querySelectorAll('h2')].find(h => h.textContent.trim().startsWith(${JSON.stringify(text)}))`;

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
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 860, deviceScaleFactor: 1, mobile: false });

  // Sign in once (the session cookie is shared by both languages).
  await send('Page.navigate', { url: BASE + '/login' });
  await waitFor(`!!document.querySelector('#login-email')`);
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
    await evaluate(`localStorage.setItem('vetpal.lang', '${lang}')`);
    await go('/'); await shot(name('dashboard'));
    await scrollTo(heading(lang === 'el' ? 'Χαμηλό απόθεμα' : 'Low stock')); await sleep(300); await shot(name('dashboard-stock'));
    await go('/calendar?week=2026-10-21'); await shot(name('calendar'));
    await go('/records/appointments/new?start_time=2026-10-27T10:00'); await shot(name('appointment-new'));
    await go('/records/patients'); await shot(name('patients'));
    await go('/records/patients/P024'); await shot(name('patient'));
    await scrollTo(`document.querySelector('app-current-medications')`); await sleep(300); await shot(name('patient-files'));
    await scrollTo(heading(lang === 'el' ? 'Ραντεβού' : 'Appointments')); await sleep(300); await shot(name('patient-related'));
    await go('/records/clinical_history/H004'); await scrollTo(`document.querySelector('app-visit-materials')`); await sleep(300); await shot(name('visit-materials'));
    await go('/records/clinical_history/H004'); await shot(name('visit'));
    await go('/records/medications/new?patient_id=P024'); await shot(name('medication-new'));
    await go('/records/reminders'); await shot(name('reminders'));
    await go('/records/reminders/new?patient_id=P024'); await shot(name('reminder-new'));
    await go('/records/products'); await shot(name('materials'));
    await evaluate(`document.querySelector('.nav-dropdown > .nav-link').click()`); await sleep(400);
    await shot(name('menu-materials'), { x: 0, y: 0, width: 1366, height: 330 });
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
