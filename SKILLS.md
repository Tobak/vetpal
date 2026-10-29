# VetPal — coding skills and conventions

How this project is built and the rules it follows, gathered from the whole
development history in this folder (102 requests: from a small PHP CRUD app to
the current Laravel 12 + Angular 20 app). Use it as the checklist for any new
change. Request numbers in brackets (e.g. [52]) refer to the history at the
end.

---

## 1. Architecture

| Layer | Where | Rule |
|---|---|---|
| Table metadata | `backend/app/Support/Registry.php` | One source of truth for every table: fields, types, labels, validation, list columns. The Angular forms and lists are built from it (`GET /api/meta`). |
| IDs | all clinic tables | Record IDs and the foreign keys to them are `VARCHAR(30)` (`Registry::ID_LENGTH`, checked in validation); Laravel tables and the numeric `notifications.id` keep their defaults. |
| Repositories | `backend/app/Repositories/` | **All** SQL lives here [27]. Query builder only, values always bound. |
| Services | `backend/app/Services/` | Business logic; call repositories, never the DB directly. |
| Controllers | `backend/app/Http/Controllers/Api/` | Thin: read the request, call a service, return JSON. Services are injected **per action**, not in the constructor (safe under Octane; no stale per-request caches). |
| Events / listeners | `app/Events`, `app/Listeners` | Side effects of saving (e.g. `RecordSaved` → `RegenerateNotifications`). Laravel auto-discovers listeners. |
| Errors | `App\Exceptions\RecordException` (+ `App\Support\DbErrors`) | Validation and DB errors become `{message, errors[]}` JSON with 404/409/422; MySQL error codes (1451, 1452, 1062, 1406) mapped to readable, translated messages naming the field. |
| Frontend | `frontend/src/app/{core,shared,pages}` | Angular 20 standalone components + signals; one global stylesheet `src/styles.css`. |
| Serving | root `.htaccess`, `vetpal.net.conf` | Two deployments from one checkout: **tobak.gr/vetpal/** uses the root `.htaccess` and `frontend/dist/vetpal/browser` (base href `/vetpal/`, `npm run build`); **vetpal.net** uses an Apache vhost and `frontend/dist/vetpal-root/browser` (base href `/`, `npm run build:root`). Only `backend/public` and the built app are served. `core/api.ts` derives the API path from the page's base href, so one codebase serves both. |

### Adding a table (the Registry way)
1. Migration in `backend/database/migrations/` (new file; never edit one already run on `vetpal_next`; no CHECK constraints — see section 2).
2. Entry in `Registry::TABLES` — `pk`, `prefix` (IDs are prefix + number: `R001`), `display`, `fields`.
3. Field keys available: `type` (text, textarea, email, phone, vat, integer, date, datetime, enum, fk), `required`, `ref`, `options`, `label`, `alias`, `depends`, `show` (md/lg/xl — smallest screen showing the column), `show_parent`, `label_with_parent` (list shows "Λούνα — Μαρία Παπαδοπούλου", search by owner), `hours`/`step`/`after` (datetime), `min`/`max`/`default` (integer), `hint` (note under the field), `show_contact` (fk: the chosen record itself under the field — a link to it and its own `contact` columns), `menu` (false: not in the main menu).
4. Cross-field rules: a table-level `'validator'` class with `rowErrors(array $data): string[]` (never sent to the browser).
5. Greek labels in `backend/lang/el.json` and `frontend/src/app/core/lang-el.ts` (including `New X`, `Edit X`, `X Id`).
6. Tests (section 6). Lists, forms, search, sort and child links then work automatically.

---

## 2. Backend skills (Laravel 12, PHP 8.2, MySQL 8 / MariaDB — one schema for both)

- **Prepared statements everywhere** [3][9]: values only as bindings. The only SQL built from strings are identifiers, all from `Registry`, checked by `Registry::checkIdentifiers()` (`/^[a-z][a-z0-9_]{0,63}$/`).
- **IDs are generated** [2], never taken from the client: `insertWithNewId()` computes `prefix + next number` and retries on a primary-key clash.
- **Validation in `RecordService::normalize()`**: strips control characters, max lengths (255 / 10 000), empty → NULL (or the field's `default`), per-type parsing:
  - `date` strict `Y-m-d`; `datetime` accepts ISO with offset or `datetime-local`, stored as local clock time.
  - `enum` stored as code; accepts the code or its label in any UI language, accent-insensitive (`fold()` lowercases and strips Greek tonos).
  - `integer` digits only, within `min`/`max`.
  - `phone` [52]: strips spaces, `-`, `.`, `()`, a leading `+`; then 3–20 digits.
  - `vat` [62]: Greek ΑΦΜ — strips spaces, `.`, `-` and an `EL`/`GR` prefix; 9 digits with a valid check digit (`RecordService::validVatNumber`); unique per owner.
  - `fk` with `depends` must belong to the parent (breed → species); `after` must be later (appointment end after start).
  - The table `validator` sees the stored row merged in, so partial updates can't bypass cross-field rules.
- **Linked records shown by name, not ID** [10]; dropdown labels tell namesakes apart with a `detail` column; patients show their owner ("Λούνα — Μαρία Παπαδοπούλου") [40] and search by owner name [41]. Every form field choosing a patient carries `show_parent => owner_id`, so the owner and their contact details show under the dropdown (appointments, reminders, visits, medications) [108]. A patient's **own** owner field shows the same block through `show_contact => true` — the chosen record itself rather than something it links to, so the patient's page has the owner's card a click away and their phone in front of you [112]. The two fill the same `info` slot of an option (`RecordService::options`, from `parentDetails` or `ownDetails`), so the block is drawn once either way; the name in it is the plain one, the contact details telling namesakes apart on their own.
- **Greek-aware sorting** [42]: linked columns sort by the linked record's name; enum columns by their translated label using `Collator('el_GR')`; MySQL collation `utf8mb4_unicode_ci`.
- **Search**: LIKE with `%`/`_` escaped, across text columns, enum labels in both languages and linked names.
- **Paging / lazy loading** [4]: `offset` + `limit` (max 100), page size 25.
- **Legacy copy** (`vetpal:copy-legacy`): skips tables and columns the original database doesn't have.
- **Import from other software** [72] (`/import`, lazy chunk; `POST /api/import/analyze` then `/api/import/run`): CSV (BOM stripped, Windows-1253 converted with `iconv`, delimiter `,` `;` tab `|` detected) or Excel/ODS via phpoffice/phpspreadsheet (`App\Support\ImportFile`; Excel dates → `Y-m-d`, whole numbers without `.0`); ≤ 20 MB, ≤ 20000 rows, staged as `storage/app/imports/{uuid}.json` for 1 hour. `ImportService::suggest` picks the table and a column → field matching from `SYNONYMS` and the field labels in every language, compared after `fold()` (case, accents, dots and punctuation ignored); a matching saved with «Remember this matching as» (`import_mappings`, keyed by a hash of the column names + table) wins next time. Targets are fields or `field:name` (a linked record found by its name: species/breed via the Registry alias, others via `ImportRepository::idsByName`, «unknown» / «ambiguous» otherwise). Every row goes through `RecordService::normalize` like a form save: rows with a code are merged with the stored record and upserted (added / updated / unchanged), unless the stored record with that code is another one (`IDENTITY`: a different name, or another patient — compared folded) → refused, never overwritten; rows without a code first look for the same record (`SAME_RECORD`: owner = name + any one of phone / VAT / email given, patient = name + owner, appointment = patient + start, visit = patient + date [+ complaint, diagnosis], medication = patient + drug + start) and update it, so a re-import adds nothing; several matches → refused (add codes); else a new code. Namesakes: a linked table with `option_with` (patients) gets a `field:with` target «Ιδιοκτήτης (όνομα)» (its own matching slot, not the field's) and `idsByName` narrows by the owner's name; without it, ambiguous names are refused asking for that column. `RecordSaved` per row. Failed rows are listed as «Line N: …» (first 100) and the rest still import. Several files or a whole folder at once (`webkitdirectory`, or folders dropped: read through with `webkitGetAsEntry`; non-CSV/Excel files skipped and counted): one matching card per file, imported in turn in dependency order (owners, vets, patients, appointments, history, medications — `ORDER` in `import-page.ts`), a failed file doesn't stop the others; the file name also hints the table (`FILE_NAMES` + table labels, +5). Templates: `GET /api/import/template/{table}?lang=el` (`?lang` because a download link sends no X-Locale) → `VetPal - Ιδιοκτήτες.xlsx`, one bold column per field in that language (links by name, a visit/appointment by code; required marked *), enum columns with a choice list; `&example=1` fills in a few made-up rows from `database/data/import_examples.php` (Greek for el, English otherwise; choices as codes → labels, dates as `{-30}` / `{+3 10:00}` from today; written as text so leading zeros stay) — the six example files import in order without an error (tested); target labels in every language are matching words, so a filled template matches back fully in any UI language.
- **Merging duplicates** (species, breeds — `MergeService`, `GET/POST /api/merge/{table}/{id}?into=`): every Registry link to the record is pointed at the other (generic: fields whose `ref` is the table), then it is deleted, in one transaction; a breed only into a breed of its species; a species takes its breeds along — one the other species already has (same Greek or English name) is merged into it, the rest move over. The preview lists what happens; the record page shows a Merge box for `lookup` tables (breeds: only the same species' breeds offered); the dialog's detail heading is set with `detailsTitle`.
- **Deletes cascade** (`ON DELETE CASCADE` on every link): an owner takes their pets, a pet its appointments, history, reminders/notifications and files, a species its breeds and patients, a breed its patients, a vet their appointments. Links marked `on_delete => 'set null'` in the Registry (a history entry's appointment; a file's visit) only lose the link. `RecordService::deletePreview` walks the same links and the delete prompt lists what goes with the record («Θα διαγραφούν επίσης: 2 Ασθενείς, 2 Ραντεβού, 1 αρχείο»); stored files of deleted patients are removed after the delete. The appointment `deletable` rule still applies to deleting an appointment itself.
- **Attachments**: lab results / imaging / letters (PDF, JPEG, PNG, WebP, ≤ 20 MB, type checked by content) per patient, optionally per visit, and one photo per patient (resized to ≤ 800 px JPEG, which also drops EXIF/GPS). Stored under random names in `storage/app/private/attachments`, served only by the logged-in API (`inline`, `nosniff`); deleting a patient deletes its files (rows by cascade, stored files by the `RecordDeleted` listener), a deleted visit leaves its files on the patient. API URLs answer 401 (never a redirect) without a session, also for links opened in a new tab. Backups must include that folder.
- **Where the files live** [113]: `config('filesystems.attachments')` (`ATTACHMENTS_DISK`, default `local`) — `storage/app/private` or the S3 bucket; `AttachmentService::disk()` is the only place that reads it. The paths in `attachments.path` are the same on either disk (`attachments/<uuid>.<ext>`), so switching is that one line and nothing in the database changes. **Nothing is served by an address of its own on S3 either**: `AttachmentController::send` streams the object through the logged-in API with the stored mime and size (`FilesystemAdapter::response`, never `response()->file()`, which wants a local file), so the bucket stays private and the 401, the `inline`/`nosniff` headers and the year-long private cache are unchanged. The s3 disk is `throw => true`: over the network a write fails for reasons a local one can't, and a quietly lost upload would leave a row pointing at a file that was never written. `php artisan vetpal:sync-attachments [--from=local] [--to=s3] [--replace] [--verify]` (`AttachmentSyncService`) copies both ways, row by row rather than by folder, streaming (a DICOM study runs to 100 MB a file), leaving files already there with the right size, and `--verify` hashes the copy back against `attachments.sha256`; one file that can't be copied is reported and the rest still go. It is site-wide maintenance, so `AttachmentRepository::everyFile()` is one of the few queries outside the tenant. The bucket needs an IAM policy allowing `s3:PutObject`, `s3:GetObject`, `s3:DeleteObject` on `arn:…:bucket/*` **and** `s3:ListBucket` on the bucket itself — without the last one even `exists()` answers 403, since HeadObject on a missing key needs it to say "missing" rather than "forbidden".
- **Sample breed photos** (`php artisan vetpal:breed-photos [--replace]`): hand-picked Wikimedia Commons files per "Species|Breed" in `database/data/breed_photos.php` (reviewed by eye: no X-rays, specimens or wrong animals), given in turn to patients of that breed, "Species|Mixed" as fallback. Each licence is re-checked when fetched (CC0 / public domain / CC BY / CC BY-SA only) and the credit + file page are stored (`attachments.source`, `source_url`) and shown under the photo, as the licences require. Be a polite API client: identify in the User-Agent, pause between files, retry 429s honouring Retry-After, and request standard thumbnail widths (960, else 500) — non-standard sizes and original files are rate-limited much harder.
- **Recurring reminders** [52]–[56]: occurrence *n* = first date + n × (years, months, days) using `addYearsNoOverflow`/`addMonthsNoOverflow` (31st → 30th/28th, 29 Feb → 28 Feb, no drift); stop at the end date, the number of times or 50 years — whichever is first; all-zero interval = one-time. Rows regenerated in one transaction, inserted in chunks of 1000. Dashboard shows notifications due in **[date, date + 7]** (a rolling 7 days, not the calendar week), with `days_left` and `number/total` computed by SQL subqueries; past ones stay in the DB for viewing earlier dates.
- **Materials management**: `products` (category, unit, stock edited by hand, `min_stock` → dashboard alert), `stock_batches` (lot, expiry, received / left) and `stock_usage` (a visit's use of a material and lot), menu group `'stock'`. Tables marked `moves_stock` pass the stored row on `RecordSaved`/`RecordDeleted` (`$before`), and `AdjustStock` → `StockService` moves stock by the difference: a new batch adds what is left (empty = all received), a use takes from product and lot, changing or deleting either moves it back; never below 0 (`GREATEST`, signed columns). A deleted visit/product doesn't give its uses back. Lots past expiry by the visit date are refused (table validator). Dashboard: low stock + batches expiring within 60 days (expired too). `GET /api/stock/register?from&to`: the controlled-drugs register (receipts + uses of category `controlled`, this month by default), page `/stock/register`, printable.
- **How to page** (`/how-to`, lazy chunk): content in `frontend/src/app/core/how-to.ts` (same sections in en/el/es/it — keep them in step and use the interface's exact labels); screenshots in `frontend/public/how-to/{el,en}-*.webp` (Greek guide → Greek shots, others → English), taken with `frontend/scripts/how-to-shots.mjs`; after retaking, bump `HOW_TO_SHOTS_VERSION` (the files aren't content-hashed). `ONLY=import,import-matching` retakes just those shots and a `-` for the DICOM IDs leaves the viewer out; brand-new shot names need no version bump. The guide covers **every** feature a clinic can see, telling owners and the account's plan, space, SMS and periods among them — a new feature means a new section or step in all four languages, and the shot that shows it. Two shots work the demo data: `notify`/`notify-off` use a row already told by email (telling one if none is, which only marks it) and cancel the delete dialog they open; `account` drags the space slider without saving.
- **DICOM images**: recognised by content ("DICM" after the 128-byte preamble), not name — export folders often have no extensions; up to 100 MB per file (others 20 MB; both capped by php.ini `upload_max_filesize`/`post_max_size`). `App\Support\DicomHeader` reads only header details (study/series UID, instance number, modality, body part, date, description; never the patient name); kind forced to imaging, title "X-ray · THORAX", date from StudyDate; DICOMDIR refused. Stored as `.dcm` / `application/dicom` with `attachments.study_uid…body_part`; the list shows one row per study; `DELETE /api/patients/{id}/studies/{uid}`. Viewer `/viewer?files=…` (lazy chunk; `core/dicom.ts` with dicom-parser + jpeg-lossless-decoder-js, pure JS because the CSP allows no WebAssembly): uncompressed, RLE, JPEG baseline, JPEG lossless; grey (MONOCHROME1/2), RGB / YBR_FULL and PALETTE COLOR (red/green/blue lookup tables, 8- or 16-bit entries, `firstValueMapped` honoured) [79]; JPEG 2000 / JPEG-LS are reported as not yet supported, with a download. Tools: contrast/brightness drag (grey: a window on the modality values; colour, including PALETTE COLOR: the same window per 0-255 channel, its 127.5 +/- 255 default a no-op, and the file's own WindowCenter/Width ignored there since it describes grey values) [81], move, measure (mm from PixelSpacing or ImagerPixelSpacing, else from the Sequence of Ultrasound Regions' Physical Delta X/Y when its units are cm — ultrasound carries no Pixel Spacing; px when nothing calibrates it) [80], zoom, invert, frames/play; a ? button opens an instructions panel over the image listing every tool, gesture and key (Esc closes the panel first, then the viewer) [82].
- **Medications** (`medications`, prefix T): home treatment per patient (drug, dose, frequency, route, start, until — empty = ongoing), optionally the visit that started it (`depends` patient, `set null`); validator `MedicationService` (no end before start); doesn't touch stock (that is `stock_usage`). Patient card: `shared/current-medications.ts` (started by today, no end or ending today or later). New child records from a visit get its patient too (`childParams`).
- **Plans, space and what they cost** (the figures all come from `plans.txt`; `StorageService`): `PLAN_PRICE_EUR` trial 0 / basic 15 / clinic 29 / pro 49 a month without VAT, `PLAN_GB` 2/5/50/150, extra space in blocks of `BLOCK_GB` 50 at `BLOCK_PRICE_EUR` €4 a month. Two space figures are kept apart on purpose: `users.storage_limit` is the **allowance** (what it may use — an administrator can raise it for nothing) and `users.paid_blocks` is what it is **charged for**. Charging for more raises the allowance to the space sold (nobody pays for room they don't have); charging for less leaves the allowance alone (room is taken back by lowering the allowance). A clinic adds up to `SELF_SERVE_BLOCKS` 20 blocks itself, and `selfServeRange`'s floor is what it is already charged for, so it can never undercut its own rate from its own settings.
- **Charging periods and how a rate is worked out** (`BillingService`; `GET /user/bills`, `GET /admin/accounts/{id}/bills`): a period **starts the day a plan is entered and lasts a month** — not a calendar month — anchored to midnight of that day so periods meet cleanly and no day sits in two. A month is added with `addMonthNoOverflow()`, as everywhere else here (reminders do the same): plain `addMonth()` turns 31 Jan into 3 Mar, and the chain would then drift a few days further every month, away from the day the plan was entered on — it is also the divisor for space and for a period left early, so the drift would move the money too. Entering another plan ends the running period there and then and starts a month of the new plan, so **a period is always on one plan**. What it comes to:
  - the **plan**, whole, never by the day — except a period the clinic left early by entering another plan, which is charged `plan price × seconds the period lasted ÷ a month`;
  - the **space**, by the time it was actually held: `blocks × €4 × seconds held ÷ a month`, so a block ordered on the 3rd day of a 30-day period costs 28/30 of it and nothing for the 2 days before;
  - the **SMS** packages the clinic ordered *itself* inside the period, each at its own price (`SmsService::priceCents`); what an administrator gave it is a gift, never billed.
  The period that is running is charged whole to its end (`estimate: true` — where it is heading, not what it owes so far). **No rate is ever stored**: the history is reconstructed backwards from the account's present state through `account_events`, since every event records what the value was *before* it; before the oldest event, what it was then is taken to have held since the account was opened. Sums are added in cents and rounded once at the end. An administrator's account has no periods at all. Nothing in VetPal actually charges anything — this is what we would invoice.
- **The account log** (`account_events`, `AccountEventRepository`): append-only, one row per change of an account's plan, charged space, allowance or SMS, with who did it (the id **and** their name as text, so a line still reads once an account is gone) and the monthly rate it left behind. Written by `AccountService` (an administrator's change) and `ProfileService` / `SmsService` (the clinic's own purchase); read by the Log and Bills lightboxes in the admin panel. The Log prices an SMS line only when the clinic ordered it itself (`by_self`, the same test `BillingService::smsOrders()` bills by): what an administrator gave is a gift and is never invoiced, so no price is shown against it. It is the only record of what an account used to be, so **billing depends on it**: never rewrite or delete a row. (It only goes back to when it was added, so older months are reconstructed as "what it has now".)
- **SMS** (`SmsService`, `SmsRepository`): packages 100/€6, 500/€27, 1000/€50 (`plans.txt`), they never expire, nothing is charged yet and no provider is connected. Two counters on `users`, each only ever counted forward **in the row itself**: `sms_credits` (given) and `sms_used` (sent); what is left is the difference. A sent message is one statement — `UPDATE users SET sms_used = sms_used + ? WHERE id = ? AND sms_used + ? <= sms_credits` — so two messages at the same moment can't both take the last one and no count is lost; never read a counter, add in PHP and write it back. Both columns are unsigned, so write `a + ? <= b` rather than `b - a >= ?`, and `CAST(col AS SIGNED)` when crediting, or MySQL errors on a negative intermediate. Note `update()` returns rows *changed*, not matched, so don't read "no such row" from a 0. The clinic is told only what it has **left** (`GET /user/sms` → `{left, packages}`); how many it has sent is for the administration pages (`sms_used`, `sms_credits`, `sms_left` per account).
- **Telling an owner** (`NotifyService`, `NotifyRepository`; `POST /notify/sms|email {about, id}`): `appointments` and `notifications` each carry `sms_sent_at` and `email_sent_at` — when the owner was last told through that channel, null until then. The row is looked up first (404), the SMS counted second (422 when there is none left, and then nothing is marked), the stamp written last; email costs nothing, and neither actually leaves yet. These two are **not Registry fields** on purpose — nothing types them into a form — which is the one documented exception to "a Registry table's columns are exactly its fields plus the tenant's", listed in `RegistryTest::APP_COLUMNS`. A reminder's occurrences are thrown away and remade on every save of the reminder, so `replaceForReminder` carries the stamps over **by due date and patient**: the occurrence still falling on that day, for the same pet, is the same occurrence and the same owner — pointed at another pet it is a message to someone who has heard nothing, so nothing is carried. Likewise a row that is **saved into something else** loses its stamps altogether: a table names the fields that do it (Registry `notify => ['retell' => [...]]` — an appointment's `start_time` and `patient_id`), `RecordService` hands the stored row to `App\Listeners\ForgetNotified` for those tables as it does for `moves_stock`, and the listener compares the two and calls `NotifyRepository::forget()`. So a dragged or re-timed appointment is offered to the owner again instead of showing a tick for a message about an hour that has moved.
- **A whole day at once** (`NotifyService::pending` / `sendAll`; `POST /notify/all/{sms|email}`): the dashboard's two buttons tell everyone not told yet — that day's **scheduled** appointments, and the reminders due over `DAYS` = 5 days from it; the checkbox falls back to the other channel for owners this one can't reach. `pending()` counts it into the dashboard payload by the rules that send it, so a button never promises what it won't do. Each message is paid for and stamped on its own: SMS that run out leave the rest unsent, not the lot.
- **Telling an owner it has changed** (`NotifyService::offer` / `before` / `calledOff`; `GET /notify/offer/{table}/{id}?at=`, `DELETE /records/{table}/{id}?notify=sms,email`): cancelling or deleting an appointment offers to tell the owner, but **only one already told about it** some way — there is no point telling them it is off if they never heard it was on — and only through the channels `Notifiable` still allows, so a box is never offered that would then be refused. A table says so itself (Registry `notify => ['about' => …, 'off' => [field => value]]`, the only bridge to `NotifyRepository::ABOUT`, kept honest by `RegistryTest`). A **delete** does it in the one request: `destroy` reads the row while it is still there (`before`), deletes, and tells them **afterwards** (`calledOff`), so nobody is told about a delete that was refused — and nothing is stamped, the row being gone. Nothing is thrown by then either: a channel that was not on offer is passed over and an SMS with nothing left to pay for is reported (`unpaid`), since the record is already deleted. A **cancel** is an ordinary save followed by `POST /notify/{channel}`, which stamps as always (`find()` has no status rule on purpose: that is the moment the owner is told).
- **Telling an owner it has moved**: the same question, before an appointment is saved at another time — by dragging it on the calendar or by changing the field in the form. It is asked of the time it is being **moved to**, not the one being left behind: `offer` takes `?at=` and `channels()` judges what can reach the owner by that time (`NotifyService::when` accepts `Y-m-d H:i(:s)`, a datetime-local `T` and a bare date, and ignores anything else, a made-up date like 2026-02-30 among them), so an appointment dragged out of this morning into this afternoon is still worth writing about where the stored time is already past telling. Only the field the Registry calls `notify.due` (`start_time`, the very field `NotifyRepository::ABOUT` names, kept in step by `RegistryTest`) raises the question — a resize changes the end only, and a change of patient is **another owner**, who is not written to about a time they never heard. The clinic answers, the appointment is saved, and only then is the owner written to (`POST /notify/{channel}`), which stamps the row afresh after `ForgetNotified` has cleared it.
- **Who can be told what** (`App\Support\Notifiable`, asked by `NotifyService` when something is sent **and** by the calendar and dashboard payloads, so a button that would be refused is never offered): nothing goes out about something that **has already passed** — an appointment by the minute, a reminder by the day (its own day still counts) — and nothing goes out where the owner can't be reached that way: no email without an email, and no SMS without a **Greek or Cypriot mobile** number (69 + 8 digits, or 9 + 7, with or without the country code 30 / 357 and a leading 00; a landline is not textable, which is why owners keep a mobile and a landline apart). Both countries are the ones VetPal sells in (`plans.txt`). The order inside `NotifyService::send` matters: find the row (404), refuse the past and the unreachable (422), **then** spend the SMS, then stamp — so nothing is ever counted or marked for a message that didn't go. The two halves of the answer are **sent apart**, because they are shown apart: `can_sms` / `can_email` (`can()`: reachable *and* still ahead) grey a button out, while `reach_sms` / `reach_email` (`reaches()`, the owner's half on its own) decide whether there is a button at all — an owner with no mobile has **no SMS icon**, one with no email no email icon, since an icon that could never do anything for this owner is noise, not information. A row the owner was told about keeps its tick either way: the stamp is history, and their number may have changed since.
- **The trial, once** (`AccountService`): an administrator is permanently on `trial` — `vetpal:admin` puts them there, `update()` refuses to move them off it, and they are never charged. A clinic may be put on the trial only while it has **never changed plan** (`AccountEventRepository::hasChangedPlan`); the accounts payload says so per account with `can_trial`, and the panel stops offering the option once it is spent.
- **Password policy** (`App\Support\PasswordPolicy::rules()`, used by the profile, the register controller and `vetpal:admin` — one place, every password): at least 10 characters with upper and lower case and a number, never one that has turned up in a known breach (`Password::uncompromised()`, which sends only a hash prefix; bound in `AppServiceProvider` with a 3-second wait and failing **open**, so our outage never locks anyone out), nothing built out of the account's own name or email or out of "vetpal", and at most `MAX_BYTES` 72 **bytes** because bcrypt hashes no further — counted with `strlen`, not Laravel's `max:` rule, which counts characters: a Greek letter is two bytes, so 40 Greek letters are already 75 and without this two passwords sharing their first 72 bytes would both open the same account. Checked when a password is **set**, never when one is used: an old password still signs in and is brought up to standard the next time it changes.
- **No CHECK constraints, nothing MariaDB-only**: XAMPP runs MariaDB, but the app must install on plain MySQL 8 too. MySQL refuses a CHECK on a column a foreign key clears or cascades (error 3823), so it skips such tables when a MariaDB dump is restored onto it — which is why the tenant checks were dropped (`2026_10_26_000004_drop_tenant_check_constraints`, not put back). Keep one schema both engines accept: no CHECK, no MariaDB-only syntax, functions or `information_schema` columns in migrations and repository SQL; enforce the rule in PHP instead (`App\Support\Tenant`, a Registry table `validator`) and let the foreign keys do the rest.
- **Time zone** `Europe/Athens` (`APP_TIMEZONE`); never assume UTC for "today".
- **Config, not `env()`** outside `config/` (e.g. `config('app.admin_email')`), so a cached config still works.
- **Auth**: Sanctum SPA cookie login with XSRF token, login throttling, admin created by the seeder from config; passwords stored only hashed — never write a password into a file.
- **Maintenance** [83]: `settings` (site-wide key/value, never tenant-scoped) holds `maintenance`; `SettingService` reads it once per request. `EnsureNotInMaintenance` on the clinic API answers 503 while it is on — but never to an administrator (or nobody could switch it off) and never for /user and /logout (so the app can still tell who it is). Public `GET /api/status` tells the app before anyone signs in; `PATCH /api/admin/maintenance {on}` is the switch. In the app, `maintenanceGuard` runs before `authGuard` and sends everyone but an administrator to `/maintenance`, and a 503 under an open tab takes them there too (core/http.ts). Signing in stays open (an administrator has to get in somehow) but `LoginController` lands a non-administrator on the maintenance page instead of where they were headed, and the login form says so before they type.
- **Public sign-up is closed** [77]: `POST /api/register` has no route and the app has no `sign-up` route or link. `AuthController::register` and `AuthService::register` are left in place, so reopening is restoring the two routes. Accounts are made by the seeder, or in tests with `otherClinic()`.
- **Security headers** as global middleware (`SecurityHeaders`), so even 401/404 responses carry them; locale from the `X-Locale` header (`SetLocale`).

---

## 3. Frontend skills (Angular 20)

- **Standalone components + signals** (`signal`, `computed`, `effect` with `untracked` for loads); OnPush where useful.
- **Everything is metadata-driven**: `core/meta.ts` mirrors the Registry (`FieldMeta` types must match the backend's); `pages/list-page`, `pages/edit-page` and `shared/record-table` render any table.
- **Form inputs by field type**: searchable `app-combobox` for foreign keys [6]; own `app-date-picker` with translated day, month and year views [46][47]; time `<select>` offering only valid times (clinic hours, 15-min steps, end after start) [48]; `integer` → `type=number` with min/max/step and a "From x to y" hint; `phone` → `type=tel inputmode=numeric`, non-digits removed as typed or pasted.
- **i18n** [11]: English, Spanish, Italian and Greek (switcher in that order). Every UI string goes through `i18n.t('English text', ...args)` with `%s`/`%d`; translations in `core/lang-{es,it,el}.ts` (same keys), server messages in `backend/lang/{es,it,el}.json` + `{es,it,el}/validation.php` (a test fails if a language misses a message or a placeholder); language dropdown top right; dates and month names from `Intl`; sorting per language (`es_ES`, `it_IT`, `el_GR` collation); stored data (names, reasons, species) is never translated. Add a language: `SetLocale::LOCALES`, `LANGS` + dictionary in `i18n.ts`, a flag in `icons.ts`, the date-picker locale.
- **What the app has just done** (`core/flash.ts`, drawn in `app.html` inside `.app-top`): a message about saving or deleting **names the kind of record** («Appointment A001 created.», «Owner O012 deleted.») — the server builds it with `Registry::kind($table)`, which translates the table's `singular`, so nothing is called “a record”. The box is **sticky under the header**: the navbar, the impersonation and update bars and the message scroll as one block (`.app-top`, `position: sticky`), so only the wrapper is sticky and nothing inside it needs to be. It is **a bar, not a card**, like the impersonation and update bars above it: edge to edge, square corners, no margin, so it sits flush under the navbar with no gap at the top or the sides — only its bottom edge is drawn, in a darker shade of its own background. It is green with dark green letters when something was done and red with red letters when it was refused (`.flash-success` / `.flash-danger` / `.flash-warning`), the backgrounds deep enough to read as a bar of colour. It **goes away by itself**: `SHOWN_FOR_MS` 6 seconds, then a `FADE_MS` 400 ms fade (`.flash-leaving`, no transition under `prefers-reduced-motion`). That countdown starts when the message is set and **nothing restarts it** — the navigation a save makes right after carries the message onto the page it lands on, as it always did, so a message is never older than its few seconds wherever the reader has gone meanwhile (restarting it on each navigation would park an in-place message — an upload, an SMS, a dragged appointment — on an unrelated page for another six seconds). `Flash.close()` (the × button) takes it away at once; every `next()` stops the timers first, so an old message can't wipe a newer one.
- **Icons instead of words** for edit/delete/show-password [15][49] (`shared/icons.ts`, inline SVG components).
- **Responsive with Bootstrap 5** [16][18][21]: columns hide below their `show` size; text wraps inside cells, column titles never shrink; paging bar above and below tables.
- **Loading behaviour** (user feedback, apply to every page) [31]–[39]:
  - No flash of unformatted content, and no flash of the page before the loader appears.
  - No dimmed/opaque page while loading.
  - While loading, don't render column titles or calendar grid lines — only a spinning circle-arrows icon in the container.
  - Show the loader after a short delay and keep it at least 250 ms (`core/loading.ts`); background requests (prefetch) don't trigger it.
- **Calendar speed** [28][30]: cache weeks and prefetch neighbours on the frontend; render the grid only when its data is ready.
- **Navigation keeps context**: edit pages return to where you came from (`?return=` validated by `safeReturn`), dashboard keeps its `?date=`.
- **Dashboard** [45][54]: date picker drives both lists; notifications on top, upcoming appointments below.
- **One piece, both readers**: anything a clinic and an administrator both look at lives in `shared/` so the two can never drift — `shared/bill-table.ts` (the charging periods, in the clinic's settings and in the admin panel's Bills lightbox, with the `Bill` type and the money/month formatting), `shared/notify-button.ts` (send / «Resend» per channel, in the calendar's cards and both dashboard lists), `shared/plans.ts` (the plan names, once).
- **Lightboxes over the page** (`.dialog-backdrop` + a panel: `.admin-log`, `.bill-panel`): a click outside and `@HostListener('document:keydown.escape')` close them; the trigger is a small button beside its row ("Log in as", "Log", "Bills").

### CSP and static files
- Strict Content-Security-Policy: **no inline styles or scripts**, no component `styles`, `inlineCritical: false`; all CSS in `src/styles.css`.
- Cache busting [50]: the build content-hashes CSS/JS names and `npm run build` adds `?v=N` to their links (`frontend/scripts/version-assets.mjs`; N rises only when the built code changes, kept in `frontend/assets-version.json` — build with `npm run build`, not `npx ng build`); open tabs poll the no-cache `version.json` (`core/updates.ts`): a newer build shows a bar and the next page change does a full reload (never mid-form; one try only, so no reload loop) — an SPA otherwise keeps running old code until a real reload; `.htaccess` caches hashed files for a year (immutable) and makes `index.html` no-cache. Only the icons (`favicon.ico`, `favicon.svg`, `apple-touch-icon.png`, linked with `?v=N`) need a manual bump. The icon is an original two-paw SVG mark (orange `#e8862a`), rendered to PNG/ICO with headless Edge; the same `favicon.svg` is the logo (`img.logo`) in the navbar and on the login page.
- Build: `cd frontend && npm run build` → `frontend/dist/vetpal/browser` (and `npm run build:root` → `frontend/dist/vetpal-root/browser`). **Never `npx ng build`** (nor `--configuration development`): it skips `version-assets.mjs`, so `index.html` keeps unversioned links, no `version.json` is written and open tabs never see the new build — and development leaves `dist/` unoptimized where the served bundle belongs. Run `npm run build` again to put `dist/` right; `frontend/assets-version.json` is a build record, so never revert it by hand — it may be someone else's build.

---

## 4. UI/UX rules learned from feedback

- Show names, never internal IDs or ID prefixes, in views [10].
- Appointments: only **scheduled** ones that **haven't started** can be deleted (Registry `deletable`; calendar trash icon / list button only then); a **future** appointment's status can only be Scheduled or Cancelled (status field `future` rule; the form's dropdown narrows to match). Both rules are enforced by the server too.
- Calendar drag and drop (move the card, or resize by its bottom edge): only scheduled appointments, snapped to the start_time `step` (15 min) within its `hours` (08–20), never into the past, length kept; saved by `PATCH /api/calendar/appointments/{id}` (CalendarService::move), card moves at once and returns if refused. **A card whose owner has been told asks first** («Move the appointment to 2026-11-02 11:00?» with the channel boxes under «The owner has been told about this. Tell them the new time?»): cancelling the question leaves the appointment where it was, and a card nobody was told about asks nothing and waits for nothing — the card itself knows, so no request is made for the common case. The form asks the same question when `start_time` changes (`edit-page.ts`: `askMoved`, beside `askCalledOff`; a save that cancels *and* re-times asks only about the cancelling, since there is no new time to keep). Either way the tick goes, whether or not anything is sent.
- Links are **bold, never underlined** (`a { font-weight: 600; text-decoration: none }`); link-built blocks keep their own weight (buttons, menu, dropdowns, calendar cards, dashboard counters).
- Table rows are striped **grey, white, grey…** (first row grey) in every `.data-table`; neutral option pills (`.tag`) are dark enough to show on both.
- **Deleting** goes through `core/record-delete.ts` (`confirmAndDelete(table, id, label)`): the dialog names the record and lists what cascades with it, offers to tell the owner that it is off where that is allowed (asked for together with the preview, one request each, only for a table whose metadata says so), then the server's reply shows. Used by list rows and by the red-outlined Delete button on every saved record's card, which afterwards returns to `?return=` (else the table's list); disabled with the reason when the table's `deletable` rule forbids it.
- **No browser pop-ups**: confirmations use the app's dialog (`await inject(Dialog).confirm({title, message, details, confirm, danger})`, rendered once by `<app-confirm-dialog>` in app.html; Cancel focused, Esc/outside click cancel, Tab kept inside over its boxes and buttons). A question can carry boxes to tick as well (`choices`, `choicesTitle`): `await dialog.ask({…})` then gives `{ok, picked}` — unticked to begin with, since ticking one spends an SMS. `core/notify-off.ts` is the one place those boxes are built and the words written, so cancelling and deleting read the same wherever they are done (the calendar's cards, a list's rows, a record's card, the form that cancels one); every server reply, error and warning is a Bootstrap `.alert`, restyled globally as a white card with a coloured edge and ✓/! mark (success teal, danger red, warning amber). Record deletes show the server's «Η εγγραφή διαγράφηκε.» too.
- Folded menu (below 1200 px, ☰): when open, a light grey panel (`var(--bg)`) edge to edge; items turn white on hover; the current page is white with a teal left marker.
- Sort arrows: **▼ = ascending** (A→Z, smallest/oldest first), **▲ = descending** — values grow in the arrow's direction.
- Telling an owner: an icon that can never act isn't drawn — no SMS button on a row whose owner has no Greek or Cypriot mobile, no email button without an email (`shared/notify-button.ts`, from the server's `reach_sms` / `reach_email`); only the clock greys one out instead, with the reason in its tooltip. On a calendar card the corner buttons close the gap, so the email icon takes the SMS one's place (`Placed.smsIcon`).
- When editing an appointment, show the patient's owner (with contact details) under the field [19].
- Calendar rows tall enough for their text [20]; weekly view with "jump to any date" [14][17].
- Badges for state: due today (red), within 2 days (amber), later (grey); series position "2/3" next to a reminder [56].
- Wording must match behaviour (e.g. "Nothing due in the next 7 days", not "this week") [55]; the running period's badge says «running», not «so far», because it is charged whole to its end (`shared/bill-table.ts`, and the note under the table says the same).
- When a request is undone ("undo" [24]), restore the previous behaviour exactly.

---

## 5. Security checklist [9]

- SQL: bindings only; identifiers whitelisted via the Registry.
- XSS: Angular interpolation only (no `innerHTML` with data); strict CSP; security headers on every response.
- CSRF: Sanctum XSRF cookie + `X-XSRF-TOKEN` header.
- Mass assignment: input filtered to Registry fields; client-sent IDs ignored on create; IDs immutable on update.
- Uploads: patient files only (PDF, JPEG, PNG, WebP), type checked by content.
- Redirects: only internal `return` paths.
- Server details (class names like a table `validator`) are stripped from `/api/meta`.
- Passwords: one policy for every place one is set (`App\Support\PasswordPolicy`) — 10+ characters, both cases and a number, no breached password, nothing built from the account's own details, a 72-**byte** cap, counted in bytes because that is what bcrypt hashes.
- Secrets: never written to files or docs; admin password only hashed in the DB.

---

## 6. Testing skills [43][44]

- **Layout mirrors `app/`**: `app/Services/X.php` → `tests/Unit/Services/XTest.php` (no database, Mockery) and `tests/Feature/Services/XTest.php` (real test database). Every new app file gets both.
- **Repositories unit-tested in pretend mode** (`Tests\Concerns\CapturesQueries`): assert the SQL shape and that user values are bindings.
- **Helpers** in `tests/Concerns`: `CreatesClinicRecords` (seed species/breeds, `makePatient()`, `api()` as a signed-in user), `UsesLegacyDatabase`.
- **Separate databases** via `backend/.env.testing`: `vetpal_test`, `vetpal_test_legacy` (+ `_N` per parallel worker); `Tests\TestCase` refuses any other database name, so tests can never touch `vetpal_next` or `vetpal`.
- Mocks typed as intersections (`MockInterface&RecordRepository`); `Event::fake()` to assert dispatches.
- **No test touches the network**: `Tests\TestCase` binds an `UncompromisedVerifier` that answers "fine" for every password, so the breached-password check never calls out; the refusal is covered by binding one that answers the opposite (`ProfileControllerTest`).
- **Freeze the clock for anything dated**: `Carbon::setTestNow()` while writing `account_events` and again for "now" when reading bills (`BillingServiceTest` pins exact euro figures that way), and clear it in `tearDown`.
- **The signed-in user is cached in the test's app**: after changing that account's row (`created_at`, `name`, a plan), call `$this->app['auth']->forgetGuards()` or the next request still sees the old values.
- Run: `php artisan test --parallel` (after migration changes: `--recreate-databases`). Current suite: 457 tests.
- **The schema is built one worker at a time** (`Tests\TestCase::migratingAlone`): each `--parallel` worker has its own database but they all run `migrate:fresh` at the same moment, and MariaDB deadlocks on its own dictionary when several `alter table … add constraint … foreign key` run at once (error 1213 on a different table every run, tens to hundreds of errors). The first test of a process holds a lock file (`sys_get_temp_dir()`) while it migrates, so the building takes turns and the tests themselves still run in parallel. A run killed by those deadlocks can leave an orphan `.ibd` behind, and `drop database` then fails with 1010 "Directory not empty": delete the stray file from `C:/xampp/mysql/data/vetpal_test_test_N/` and drop the database again.
- **A test about "today" travels to this morning** (`travelTo(now()->startOfDay()->addHours(8))`) rather than picking an hour: today's appointments are only ever notified while they are still ahead, so a suite run late in the evening would otherwise fail by itself.

---

## 7. Quality tools [59][60]

Run from `backend/`:

```bash
vendor/bin/grumphp run      # all three checks below
vendor/bin/pint             # fix code style (Laravel preset); --test only checks
vendor/bin/phpstan analyse  # level 5 + Larastan + Mockery extension (phpstan.neon)
```

- GrumPHP tasks: `phplint` (php-parallel-lint), `shell` (`pint --test`), `phpstan`. Not a git repo, so it runs by hand, not on commit.
- Fix PHPStan findings at the cause (relation generics `@return BelongsTo<Patient, $this>`, typed accessors such as `Registry::tables()`), not with ignores or baselines.
- **Larastan reads the migrations for a model's columns**: write `Schema::table('users', …)` with literal table names — a loop over a constant leaves it blind to the new columns and it reports "access to an undefined property". After changing a migration, `vendor/bin/phpstan clear-result-cache` before believing the result.
- PHPStan treats two identical calls as the same value: `assertNull($this->stamp(…))` followed by `assertNotNull($this->stamp(…))` is reported as impossible — assign to a variable first.
- Code style: Pint clean; comments explain *why*, in the same terse style as the surrounding code. Pint also turns an inline `\App\…::CONST` into a `use`, so write the import yourself.

---

## 8. Working method

- **Verify for real**: after backend changes run the test suite; after frontend changes run `cd frontend && npm run build` (never `npx ng build` — see §CSP and static files); check behaviour end-to-end with curl against Apache (`http://localhost/vetpal/backend/public/api/...`, CSRF cookie + `X-XSRF-TOKEN` + `Referer`). Say plainly what was and wasn't checked (e.g. UI not seen in a browser).
- **Changes stay local** unless the user asks for a deploy: edit and verify in the local checkout (`C:/xampp/htdocs/vetpal`) and leave the server (`ubuntu@tobak.gr`, `/var/www/html/vetpal`) alone. Deploying means copying the changed files, rebuilding **both** bundles there (`npm run build` **and** `npm run build:root`, never `npx ng build`) and `php artisan optimize:clear`; a half-deploy (backend route gone, old bundle still linking to it) breaks the live site.
- **Migrations**: new migration file per change; run `php artisan migrate --force` on `vetpal_next`; clean up any test records created on the live database.
- **Edits**: use exact-string replacements (Edit tool or a PHP script with "must match once" checks). Avoid inline `php -r`/`sed` regex rewrites and long bash heredocs containing PHP — they have emptied files and broken on quoting before; on Windows `sed` also eats backslashes in replacements.
- Windows/XAMPP: PHP prints an Xdebug connect warning on every CLI run — filter it out of output; Greek JSON for curl goes through a UTF-8 file (`--data-binary @file.json`).
- Prefer frontend fixes when the user says the *frontend* is slow [30]; don't run heavy diagnostics the user declined.

---

## 9. Project history (requests in order)

1. Small PHP app: CSV import + CRUD on MySQL
2. Auto-generated IDs; patient → appointments and clinical history links
3. Are all queries prepared statements?
4. Sort arrows and lazy loading
5. Greek data, +30 records per table
6. Predefined species/breeds with CRUD; searchable dropdowns on patients
7. Vets table with CRUD
8. Import: no vet → first (default) vet
9. Protect against all injections, frontend and backend
10. Remove ID prefixes from views
11. EN/EL flags translating the UI
14. Weekly appointment calendar with "add appointment"
15. Icons instead of "edit"/"delete"
16. Fit columns, Bootstrap for mobile, paging bars on top too
17. Calendar: jump to any date
18. Text wraps, columns fit the page
19. Show the owner when editing an appointment
20. Taller calendar rows
21. Column titles don't shrink
22–24. Lock owner on edit — then undone
25. Rewrite as Laravel backend + standalone Angular (with login, replacing the old app)
26, 33. Login credentials
27. All queries in repositories, called from services
28–30. Calendar frontend loads fast
31. No flash before the calendar is formatted
32, 34–39. Loading screen rules (spinner, no flash, no opaque page, no titles/grid lines)
40. Owner next to patient names in dropdowns
41. Patient search also by owner
42. Correct Greek sorting
43. Unit + feature tests for every backend file, mirroring `app/`
44. Testing database and `.env.testing`
45. Choose the dashboard date
46. Translated mini calendar
47. Year selection in the mini calendar
48. Only valid appointment times
49. Show-password eye icon on login
50. Versioned static files
51. Change the admin email and password
52. Recurring reminders → notifications table, form (days/months/years, max 50 years), dashboard for a week; phone input numeric only
53. Number of times a reminder repeats
54. Notifications above appointments on the dashboard
55. Show notifications 7 days before, regardless of week boundaries
56. Show the notification's number in its series (2/3)
57. Install the frontend-design Claude Code plugin
59. Run GrumPHP
60. GrumPHP: code style, PHP syntax, PHPStan
61. This file
62. ΑΦΜ (VAT number) on owners
63. Pictures open in a lightbox with a download button
64. Materials management: stock, minimum stock on the dashboard, batches with lot and expiry, use in visits, controlled-drugs register
65. Clinical history out of the main menu
66. CSV import removed
67. Materials edited inside the visit form (POST/PUT /api/visits, one transaction)
68. Browser caching of patient files; list labels loaded only for the rows shown
69. Medications: what a patient takes at home (dose, frequency, route, start/until), current ones on the patient's card
70. DICOM upload (files or a whole export folder) and an in-browser viewer
71. How to page: the user guide with screenshots, in all four languages
72. Import from other software: CSV / Excel, suggested and remembered column matching
73. Import: Excel templates per table, several files or a whole folder at once
74. Import: codes of other records refused, re-imports without codes update instead of duplicating, namesake pets told apart by owner
75. Merge duplicate species and breeds
76. Host the app at vetpal.net as well (Apache vhost at the domain root, tobak.gr untouched), raise PHP's upload limits on the server (2M/8M → 128M), free Let's Encrypt certificate with certbot's renewal hook
77. Remove the register link from the login page and disable the sign-up route
78. Appointment card: an "Open in Calendar" button opening the calendar on that appointment's week
79. DICOM viewer: PALETTE COLOR images (lookup tables) shown instead of being refused
80. DICOM viewer: measure in mm on ultrasound images too, calibrated from the ultrasound region deltas
81. DICOM viewer: contrast/brightness on colour images too (per channel), with the W/L readout shown for them
82. DICOM viewer: a ? button showing the instructions as a panel over the image
83. Admin panel: a maintenance switch that closes the site to everyone but administrators, with a maintenance page
84. Admin panel: a second slider per account for the space it is charged for, which sets its monthly rate
85. Buying space: a warning that the clinic can't undo it itself, and a confirmation before it does
86. Build and deploy with `npm run build`, never `npx ng build` (written into these skills)
87. Dashboard: the appointments card (the one wearing the calendar) opens the calendar
88. Navigation menu: hovering looks like the page you are on
89. The email an account signs in with can't be changed, in the app or through the API
90. Medications: the end date must be after the start, checked from both fields
91. Cancel on a new record no longer lands on "Record not found"
92. A log of every plan and space change per account, in a lightbox in the admin panel
93. SMS management: packages, what a clinic has left, what we see, counted so two sends can't collide
94. A small icon in the calendar and the dashboard that sends one SMS and does nothing else
95. "Notified by SMS / by email" per appointment and per reminder occurrence, shown as a tick with a «Resend» button
96. Admin panel: the accounts table laid out again — fewer columns, the working ones given the width
97. What each month comes to, in a popup from the clinic's own settings
98. The same figures per account in the admin panel, as a lightbox link
99. Rates: the plan whole, space by the time it is held, and a charging period that starts the day a plan is entered
100. A period left early (by entering another plan) charged only for the days it was used
101. Administrators are never charged and stay on the trial; a clinic gets a trial only at the start of its subscription
102. A stricter password policy
103. SKILLS.md keeps itself up to date (the rule at the top of §8)
104. No SMS or email about something already past, and none to an owner with no email or no Greek/Cypriot mobile number
105. Dashboard: the owner in notifications and the patient in upcoming appointments are links to their cards
106. Messages about saving or deleting name the kind of record, in a sticky box under the navbar, green for done and red for refused
107. Two dashboard buttons that tell every owner at once — the day’s appointments and five days of reminders, only those not told yet — with a caption, the count on each button, and a box that uses the other channel for the owners one can’t reach
108. Every patient dropdown shows the owner under it, as the appointment form does
109. Cancelling or deleting an appointment asks whether to tell the owner, by SMS or by email — only the channels that can reach them, and only if they were told about it before
110. Dashboard: «Resend» bold rather than underlined, and the two «tell everyone» buttons count themselves again after a single message, without the page loading over
111. Moving an appointment the owner was told about asks whether to tell them the new time, as cancelling and deleting do
112. The patient's page shows the owner under the owner field — a link and their contact details, as the appointment form shows them
112. How to: the guide brought up to date with every feature — telling the owners, and the account’s plan, space, SMS and charging periods — and its screenshots retaken
113. Patients' files kept in an S3 bucket instead of on the server's disk, served the same way, with a command that copies them either way
114. The SMS icon only where the owner has a Greek or Cypriot mobile (and the email icon only with an email): no button at all rather than a disabled one
