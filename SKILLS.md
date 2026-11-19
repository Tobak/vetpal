# VetPal — coding skills and conventions

How this project is built and the rules it follows, gathered from its whole
development history (228 requests, from a small PHP CRUD app to the current
Laravel 12 + Angular 20 app). The checklist for any change. A `[52]` points at
that request in `skills/history.md`.

---

## What is where

This file holds what is true of every change — architecture, security, testing,
quality tools, working method. The four long sections sit beside it and are
**not** loaded with it: read the one your change touches, before you make it.

- `skills/backend.md` — §2, any change under `backend/`
- `skills/frontend.md` — §3, any change under `frontend/`
- `skills/ui.md` — §4, any change a clinic sees
- `skills/history.md` — §9, what a `[NN]` points at

Sections keep the numbers they have always had, so "(section 6)", "§2",
"§CSP and static files" still mean the same thing wherever they live. Keeping
them up to date is part of the change that touches them.

---

## 1. Architecture

| Layer | Where | Rule |
|---|---|---|
| Table metadata | `backend/app/Support/Registry.php` | One source of truth per table: fields, types, labels, validation, list columns. Angular forms and lists are built from it (`GET /api/meta`). |
| IDs | all clinic tables | Record IDs and their foreign keys are `VARCHAR(30)` (`Registry::ID_LENGTH`, checked in validation); Laravel tables and the numeric `notifications.id` keep their defaults. |
| Whose clinic | `backend/app/Support/Tenant.php`, `users.clinic_id` | A clinic is a `users` row; every clinic table is keyed `(user_id, code)`. `clinic_id` is null for the account holder, the owner's id for an invited colleague; `App\Http\Middleware\UseTenant` hands the tenant `User::clinicId()` — **the one seam** by which a clinic's people share records. |
| What an owner reads | `backend/app/Support/PortalOwner.php`, `portal_users` | The portal is the other seam and the only thing crossing clinics: an owner signs in on the `portal` guard and reads the (clinic, owner) pairs whose `owners.email` is their address, worked out per request, never stored. `App\Repositories\PortalRepository` is the only cross-clinic SQL, narrows **both** halves of every key, goes through no `Tenant` and **writes nothing into a clinic's records**. An owner may create two rows only: an **appointment request** [198] (`appointment_requests`, `AppointmentRequestService`, `AppointmentRequestRepository` — a separate repository so `PortalRepository` stays write-free; the shared pair-narrowing is `App\Repositories\Concerns\NarrowsToOwner`) and a **device to be told on** [201] (`portal_push_subscriptions`, `PushSubscriptionRepository` — hangs off the portal account, not a clinic, and cascades with it). |
| Repositories | `backend/app/Repositories/` | **All** SQL lives here [27]. Query builder only, values always bound. |
| Services | `backend/app/Services/` | Business logic; call repositories, never the DB directly. |
| Controllers | `backend/app/Http/Controllers/Api/` | Thin: read the request, call a service, return JSON. Services injected **per action**, not in the constructor (Octane-safe; no stale per-request caches). |
| Events / listeners | `app/Events`, `app/Listeners` | Side effects of saving (`RecordSaved` → `RegenerateNotifications`). Listeners are auto-discovered. |
| Errors | `App\Exceptions\RecordException` (+ `App\Support\DbErrors`) | Validation and DB errors become `{message, errors[]}` JSON with 404/409/422; MySQL 1451, 1452, 1062, 1406 mapped to translated messages naming the field. |
| Frontend | `frontend/src/app/{core,shared,pages}` | Angular 20 standalone components + signals; one global stylesheet `src/styles.css`. |
| Serving | `vetpal.net.conf`, root `.htaccess` | Live: **vetpal.net** only [128], an Apache vhost over `frontend/dist/vetpal-root/browser` (base href `/`, `npm run build:root`). Local: `http://localhost/vetpal/` from `frontend/dist/vetpal/browser` (base href `/vetpal/`, `npm run build`), via the root `.htaccess`. tobak.gr only `301`s to vetpal.net (`RedirectMatch` in `default-ssl.conf`) and denies the checkout under its DocumentRoot (`AllowOverride None`, `Require all denied`). Only `backend/public` and the built app are served; `core/api.ts` derives the API path from the base href, so one codebase serves either layout. |
| The portal's own name | `portal.vetpal.net` [154], `core/portal-host.ts` | A `ServerAlias` of the same vhost blocks, never a site of its own, so rewrites, caching, CSP and TLS cannot drift. There the portal is served at the root (`portal.vetpal.net/settings`, not `.../portal/settings`) and nothing is redirected to it. Only the address is shorter: a `UrlSerializer` provided in `app.config.ts` where the host's first label is `portal` puts `/portal` back on read and strips it on write, so routes, `routerLink`s, guards and `?return=` stay in terms of `/portal` (a guard's own `createUrlTree(['/maintenance'])` is untouched, which is how the maintenance page stays reachable); `parse` takes both forms, so backend redirects (`LoginController::portal` → `/portal`), emailed links and old bookmarks all open. Outside the router, `portalPage`/`portalRoute` apply the rule by hand: the sign-out's real page load, and the `?return=` through the form post (route-table form — the backend checks it is below `portal`). `SANCTUM_STATEFUL_DOMAINS` must name the host or `/api/portal/*` answers 401; `SESSION_DOMAIN=null` keeps the two names' sessions apart. `PORTAL_URL` (`AppUrl::portal`) is where owners are emailed. |

### Adding a table (the Registry way)
1. Migration in `backend/database/migrations/` (new file; never edit one already run on `vetpal_next`; no CHECK constraints — §2 in `skills/backend.md`).
2. Entry in `Registry::TABLES` — `pk`, `prefix` (IDs are prefix + number: `R001`), `display`, `fields`.
3. Field keys: `type` (text, textarea, email, phone, vat, integer, date, datetime, enum, fk), `required`, `ref`, `options`, `label`, `alias`, `depends`, `hint`, `show` (md/lg/xl: smallest screen showing the column), `show_parent`, `label_with_parent` (list shows "Λούνα — Μαρία Παπαδοπούλου", search by owner), `hours`/`step`/`after` (datetime), `min`/`max`/`default` (integer), `decimals`/`money` (decimal), `show_contact` (fk: the chosen record and its `contact` columns under the field), `menu` (false: not in the main menu), `section` (folding headline the form puts the field under), `default_first` (fk: empty takes the table's first record; a stored value is never replaced), `readonly` (read, never typed: the card draws the value and `RecordService::normalize` drops the field from every save, new rows taking its `default` [170]), `list` (false: form only — every `textarea` says it [153]), `nowrap` (column never wrapped), `on_delete` (`set null`: deleting the link's target only clears the link), `keeps_name` (fk + `set null`: keeps the deleted target's name in `{thing}_name` beside the link, read wherever the link's name would be [186]), `subtitle` (fields after the **card's** heading; `age` is computed from `date_of_birth` by `shared/age-text.ts`, and links are named plainly there [162]).
   Table-level: `display_en` (how a row is named to an English reader, falling back to `display`; only where the row is named **on another record** — its own list and card show what is stored, `Registry::nameSql` [294]), `describer` (class with `descriptions(?array $ids)`: names worked out per read, for a display no stored value can give every reader), `occupant` (`['by' => class with occupants(array $ids), 'label' => title]`: what is in each record now, read per list and drawn in its own column — the animals in a cage [254]; the class stays server-side), `order` (`[column, direction]` default sort; where that column is a date it is also what `?from=&to=` narrows, `Registry::periodColumn()`), `period_end` (the column a row stops at — a stay's `discharged_at` [284]: the period is then an overlap, an empty end still going; `Registry::periodEnd()`, `RecordRepository::paginate`), `computed` (list column the browser derives), `queue` (`['column','value','rest']`: the list is drawn in two — that enum code above in the table's order, the rest below newest first [282]; the upper heading is the status's own word, `rest` is a metadata string and so in all three dictionaries; `pages/list-page.html`, `RecordService::listOptions`, and `order` must be a date), `related` (which children a list row links to in «Σχετικά», with a count: all by default, `false` for none, or a named few — §4 in `skills/ui.md`, `Registry::relatedChildren()`), and `moves_stock`, `ledger`, `validity` — a save has a consequence elsewhere (`validity`: `App\Listeners\StampValidity` reworks a prescription's `valid_until`, whether card, API or import wrote the row).
4. Cross-field rules, table-level: a `validator` class with `rowErrors(array $data): string[]` (never sent to the browser); a `warner` class with `rowWarnings(array $row): string[]` — what is worth saying about a row that **was** saved, never a refusal (`RecordService::warnings`, asked by `RecordController::store`/`update` and `CalendarController::move`, returned as `warnings[]`, shown as an amber flash); `'keep_first' => ['message' => …]`, refusing to delete the **first** record of a list (what a `default_first` falls back to), by delete and by merge alike.
5. Labels in `backend/lang/el.json` and `frontend/src/app/core/lang-el.ts` (including `New X`, `Edit X`, `X Id`). `/api/meta` hands the Registry over in English, so **every** table label and singular, field label, `hint`, `section` and enum option must be in `lang-{el,es,it}.ts` [250][129] (`RegistryTest::test_every_registry_string_is_in_the_browsers_dictionaries` names what is missing). The server also **refuses** with those strings (`Registry::fieldLabel`, `Registry::enumLabel`), so they must be in `backend/lang/*.json` too (`test_every_registry_string_the_server_prints_is_in_its_own_dictionaries`) or a refusal arrives half-translated. A table's delete dialog is its own key [135]: `core/record-delete.ts` builds the title from the singular, so `Delete the ${singular.toLowerCase()} «%s»?` needs a line in all three dictionaries.
6. Tests (§6). Lists, forms, search, sort and child links then work automatically.

---

## 5. Security checklist [9]

- SQL: bindings only; identifiers whitelisted via the Registry.
- XSS: Angular interpolation only (no `innerHTML` with data); strict CSP; security headers on every response.
- CSRF: Sanctum XSRF cookie + `X-XSRF-TOKEN` header; `ValidateCsrfToken` in front of every write.
- A request is **ours**, and gets a session read at all, on a `Referer`/`Origin` of ours **or** our session cookie (`App\Http\Middleware\StatefulApi` [270]) — Sanctum reads the headers alone, and a file opened in a new tab sends neither while still being the reader's own tab. The cookie is `SameSite=Lax`.
- Mass assignment: input filtered to Registry fields; client-sent IDs ignored on create; IDs immutable on update. `clinic_id` is not mass assignable either — it is what an account can see.
- Uploads: patient files only (PDF, JPEG, PNG, WebP), type checked by content.
- Redirects: only internal `return` paths.
- What an owner reads: never a code alone, always the (clinic, owner) pair (`App\Support\PortalOwner`). `PortalRepository::theirs()` makes an empty set of pairs match **nothing** rather than everything. A table hanging off neither (a prescription's medicines) is read by the (clinic, record) keys of rows **already** narrowed that way, both halves bound, an empty set asking nothing. A closed or deactivated clinic shows nothing; a portal session reaches no clinic route and a clinic session no portal one (`config/sanctum.php`'s `['web']`, `auth:portal`). `theirs()` lives in `NarrowsToOwner` — one copy for the reads and the one write.
- What an owner may **write** [198]: an appointment request, nothing else, behind `throttle:20,1`. The clinic is never taken from the body (it is the pair) and the pet must be that pair's, so another practice's or client's animal is a 404. The write goes through `Tenant::act`, so the row is numbered and keyed as one the clinic typed. Withdraw and answer are each one conditional `UPDATE` with the old state in the `where`, so each happens exactly once however many times a button is pressed, and neither joins. `AppointmentRequestService::MAX_PENDING` 5 per pair and `HORIZON_DAYS` 180 keep a listed address from being a way to fill a queue. The clinic's `note` is in no payload either side reads.
- **Telling an owner on their device** [201] (`App\Services\PortalPushService`, `App\Listeners\PushToOwner`, `config/webpush.php`): a push reaches exactly who the portal would show the row to — devices found by the (clinic, owner) pair joined to the address on the owner's row (`PushSubscriptionRepository::forOwner`, both halves bound, with the clinic-open test `PortalRepository::ownersByEmail` makes). **It may carry the pet's name, the clinic's name, a day and an hour, nothing else**: never a diagnosis, medicine, reminder title, file name or kind, or the clinic's note — it is decrypted by a service worker with no session behind it and drawn on a lock screen. `POST /portal/push` and `/portal/push/off` file the device under the **signed-in** account, never anything in the body, and the endpoint is kept by the `sha256` of itself, unique, as one-time links are. Devices cascade with the account, and a password set or reset drops them all as it signs the other sessions out — one still in the owner's hands re-registers silently (`core/push.ts`'s `sync`). With no VAPID pair configured the feature is off: nothing sent, no key from `/portal/me`, a 404 on `POST /portal/push`, no card on the settings page.
- Asking for a portal link answers the same for an address we have and one we have not: anything else would say who is a vet's client.
- Which clinic an account sees: never the signed-in row's id, always `User::clinicId()` through `UseTenant` — the one place that decides it.
- One-time links (an owner's confirmation, a clinic's invitation): only the token's `sha256` is stored and it is unique; the token lives in the message alone; the message goes before the hash is kept; spending is a single `UPDATE`, so a link works exactly once; the public routes are throttled and the token pinned to `[0-9a-f]{64}` in the route, so anything else is a 404 before a controller.
- Server details (class names like a table `validator`) are stripped from `/api/meta`.
- **One login per account** where the site is switched to it [285] (`SettingService::SINGLE_SESSION`, `App\Http\Middleware\EnsureSingleSession`): signing in stamps `users.session_id` (`AuthService::markSession`) and every other session of that account is turned away at its next request with a 401 carrying `reason` «elsewhere», which the login page says in words. Always the **older** session goes — a login is never refused, so nobody is locked out by a browser they no longer have. Outside it: administrators (as with maintenance, whoever switches it on must not be able to lock themselves out) and impersonation. A null stamp means «nothing to compare», so switching it on puts nobody out.
- Passwords: one policy everywhere one is set (`App\Support\PasswordPolicy`) — 10+ characters, both cases and a number, no breached password, nothing built from the account's own details, a 72-**byte** cap (bytes, because that is what bcrypt hashes).
- Secrets: never written to files or docs; admin password only hashed in the DB.

---

## 6. Testing skills [43][44]

- **Layout mirrors `app/`**: `app/Services/X.php` → `tests/Unit/Services/XTest.php` (no database, Mockery) and `tests/Feature/Services/XTest.php` (real test database). Every new app file gets both.
- **Repositories unit-tested in pretend mode** (`Tests\Concerns\CapturesQueries`): assert the SQL shape and that user values are bindings.
- **Helpers** in `tests/Concerns`: `CreatesClinicRecords` (seed species/breeds, `makePatient()`, `api()` as a signed-in user), `UsesLegacyDatabase`, `ReadsDictionaries` (the keys of `core/lang-{el,es,it}.ts`, read by the two tests that check nothing is left in English).
- **Separate databases** via `backend/.env.testing`: `vetpal_test`, `vetpal_test_legacy` (+ `_N` per parallel worker); `Tests\TestCase` refuses any other database name, so tests can never touch `vetpal_next` or `vetpal`.
- Mocks typed as intersections (`MockInterface&RecordRepository`); `Event::fake()` to assert dispatches.
- **No test touches the network**: `Tests\TestCase` binds an `UncompromisedVerifier` answering "fine" for every password; the refusal is covered by binding one that answers the opposite (`ProfileControllerTest`).
- **Freeze the clock for anything dated**: `Carbon::setTestNow()` while writing `account_events`, and again for "now" when reading bills (`BillingServiceTest` pins exact euro figures that way); clear it in `tearDown`.
- **The signed-in user is cached in the test's app**: after changing that account's row (`created_at`, `name`, a plan), call `$this->app['auth']->forgetGuards()` or the next request sees the old values.
- Run the tests covering the change (`php artisan test --filter=NotifyService`, or the test files' paths). The **whole** suite — `php artisan test --parallel` (after migration changes: `--recreate-databases`), 1640 tests as this is written — **only when the user asks for it**; see §8.
- **The schema is built one worker at a time** (`Tests\TestCase::migratingAlone`): workers all `migrate:fresh` at once and MariaDB deadlocks on its own dictionary over concurrent `alter table … add constraint … foreign key` (error 1213, a different table every run), so the first test of a process holds a lock file (`sys_get_temp_dir()`) while it migrates; the tests themselves still run in parallel. After such a run an orphan `.ibd` can make `drop database` fail with 1010 "Directory not empty": delete the stray file from `C:/xampp/mysql/data/vetpal_test_test_N/` and drop it again.
- **A test about "today" travels to this morning** (`travelTo(now()->startOfDay()->addHours(8))`) rather than picking an hour: today's appointments are only notified while still ahead, so an evening run would otherwise fail by itself.

---

## 7. Quality tools [59][60]

Run from `backend/`:

```bash
vendor/bin/grumphp run      # all three checks below
vendor/bin/pint             # fix code style (Laravel preset); --test only checks
vendor/bin/phpstan analyse  # level 5 + Larastan + Mockery extension (phpstan.neon)
```

- GrumPHP tasks: `phplint` (php-parallel-lint), `shell` (`pint --test`), `phpstan`. Run by hand, not on commit.
- Fix PHPStan findings at the cause (relation generics `@return BelongsTo<Patient, $this>`, typed accessors such as `Registry::tables()`), not with ignores or baselines.
- **Larastan reads the migrations for a model's columns**: write `Schema::table('users', …)` with literal table names — a loop over a constant leaves it blind and it reports "access to an undefined property". After changing a migration, `vendor/bin/phpstan clear-result-cache` before believing the result.
- PHPStan treats two identical calls as the same value: `assertNull($this->stamp(…))` then `assertNotNull($this->stamp(…))` is reported as impossible — assign to a variable first.
- Code style: Pint clean; comments explain *why*, in the same terse style as the surrounding code. Pint turns an inline `\App\…::CONST` into a `use`, so write the import yourself.

---

## 8. Working method

- **Run the whole suite only when told to**: after backend changes run the tests covering it (`--filter`, or the touched files and the ones testing them); `--parallel` over everything takes minutes. Tests are still *written* for every new app file (§6). Say which ones were run.
- **Verify for real**: after frontend changes run `cd frontend && npm run build` (never `npx ng build` — §CSP and static files in `skills/frontend.md`); check behaviour end-to-end with curl against Apache (`http://localhost/vetpal/backend/public/api/...`, CSRF cookie + `X-XSRF-TOKEN` + `Referer`). Say plainly what was and wasn't checked (e.g. UI not seen in a browser).
- **Changes stay local** unless the user asks for a deploy: edit and verify in `C:/xampp/htdocs/vetpal` and leave the server (`ubuntu@tobak.gr`, `/var/www/html/vetpal`) alone. Deploying is `bash scripts/deploy.sh` on the server (`--check` first says what it would do; `--verify` only asks whether the running site answers — also what to run after a certificate or vhost change): it pulls `origin/main` (the user pushes), installs what the lock files changed **or is missing altogether**, migrates, rebuilds the live bundle (`npm run build:root`, never `npx ng build`), clears Laravel's caches and checks both names. It re-execs from a copy in `/tmp`, because bash reads a script as it runs and the pull rewrites this one. The checks run **without** `-k` and a failure fails the script, so a wrong or expired certificate is caught here and not by an owner. It refuses to run with tracked files modified on the server, so a build can't ship an uncommitted edit; a half-deploy breaks the live site.
- **Migrations**: new migration file per change; `php artisan migrate --force` on `vetpal_next`; clean up any test records left on the live database.
- **Edits**: exact-string replacements (Edit tool or a PHP script with "must match once" checks). Avoid inline `php -r`/`sed` regex rewrites and long bash heredocs containing PHP — they have emptied files and broken on quoting before; on Windows `sed` also eats backslashes in replacements.
- Windows/XAMPP: filter the Xdebug connect warning out of CLI output; Greek JSON for curl goes through a UTF-8 file (`--data-binary @file.json`). `php artisan tinker <script>` needs a **Windows** path (`C:/…`) — handed `/c/…` it cannot find the file, opens its interactive shell and hangs with nothing on screen, and a script that ran before the hang has still run, so check the table before running it again.
- Prefer frontend fixes when the user says the *frontend* is slow [30]; don't run heavy diagnostics the user declined.
