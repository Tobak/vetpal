# VetPal — coding skills and conventions

How this project is built and the rules it follows, gathered from the whole
development history in this folder (192 requests: from a small PHP CRUD app to
the current Laravel 12 + Angular 20 app). Use it as the checklist for any new
change. Request numbers in brackets (e.g. [52]) refer to the history, which is
`skills/history.md`.

---

## What is where

This file holds what is true of every change — the architecture, the security
checklist, the testing layout, the quality tools and the working method. The
four long sections live beside it and are **not** loaded with it: read the one
your change touches, before you make it, exactly as this file is read.

| File | What is in it | Read it before |
|---|---|---|
| `skills/backend.md` | **§2 Backend skills**: the Registry, repositories, services, prepared statements, and the rules of every feature on the server — notifications and telling an owner, the plans, periods, orders and billing, the owners' portal, a clinic's people, the books, prescriptions, imports, attachments and DICOM, stock, merging, the password policy | any change under `backend/` |
| `skills/frontend.md` | **§3 Frontend skills**: Angular 20 standalone components and signals, the metadata-driven list/card pages, i18n and the three dictionaries, the loading rules, the flash bar, scroll memory, folding card sections, the portal's own area, the navbar's measuring, dark mode, CSP, fonts and the build | any change under `frontend/` |
| `skills/ui.md` | **§4 UI/UX rules learned from feedback**: what a list column is for, the dialogs, the calendar's rules, the badges and pills, the sort arrows, the striping and the grid, and that wording must match behaviour | any change a clinic sees |
| `skills/history.md` | **§9 Project history**: all 192 requests in order — what every `[NN]` in these files points at | a `[NN]` matters, or you need why something is the way it is |

The sections keep the numbers they have always had, so a cross-reference
written anywhere — "(section 6)", "§2", "§CSP and static files" — still means
the same thing. Keeping them up to date is part of the change that touches
them, in whichever file they now live.

---

## 1. Architecture

| Layer | Where | Rule |
|---|---|---|
| Table metadata | `backend/app/Support/Registry.php` | One source of truth for every table: fields, types, labels, validation, list columns. The Angular forms and lists are built from it (`GET /api/meta`). |
| IDs | all clinic tables | Record IDs and the foreign keys to them are `VARCHAR(30)` (`Registry::ID_LENGTH`, checked in validation); Laravel tables and the numeric `notifications.id` keep their defaults. |
| Whose clinic | `backend/app/Support/Tenant.php`, `users.clinic_id` | A clinic is a `users` row; every clinic table is keyed `(user_id, code)`. `clinic_id` is null for the account holder and the owner's id for a colleague invited in, and `App\Http\Middleware\UseTenant` hands the tenant `User::clinicId()` — **the one seam** by which a clinic's people share its records. |
| What an owner reads | `backend/app/Support/PortalOwner.php`, `portal_users` | The owners' portal is the other seam, and the only thing that crosses clinics: an animal's owner signs in on the `portal` guard and reads the (clinic, owner) pairs whose `owners.email` is their address — worked out on every request, never stored. `App\Repositories\PortalRepository` is the only cross-clinic SQL and narrows **both** halves of every key; nothing of the portal goes through `Tenant`, and nothing of it writes. |
| Repositories | `backend/app/Repositories/` | **All** SQL lives here [27]. Query builder only, values always bound. |
| Services | `backend/app/Services/` | Business logic; call repositories, never the DB directly. |
| Controllers | `backend/app/Http/Controllers/Api/` | Thin: read the request, call a service, return JSON. Services are injected **per action**, not in the constructor (safe under Octane; no stale per-request caches). |
| Events / listeners | `app/Events`, `app/Listeners` | Side effects of saving (e.g. `RecordSaved` → `RegenerateNotifications`). Laravel auto-discovers listeners. |
| Errors | `App\Exceptions\RecordException` (+ `App\Support\DbErrors`) | Validation and DB errors become `{message, errors[]}` JSON with 404/409/422; MySQL error codes (1451, 1452, 1062, 1406) mapped to readable, translated messages naming the field. |
| Frontend | `frontend/src/app/{core,shared,pages}` | Angular 20 standalone components + signals; one global stylesheet `src/styles.css`. |
| Serving | `vetpal.net.conf`, root `.htaccess` | The live site is **vetpal.net** and nothing else [128]: an Apache vhost serving `frontend/dist/vetpal-root/browser` (base href `/`, `npm run build:root`). The root `.htaccess` serves the **local** checkout at `http://localhost/vetpal/` from `frontend/dist/vetpal/browser` (base href `/vetpal/`, `npm run build`) — tobak.gr/vetpal/ served it the same way until [128], and that host now only answers `301` to vetpal.net (`RedirectMatch` in `default-ssl.conf`) and refuses the checkout it still holds under its DocumentRoot (`AllowOverride None`, `Require all denied`, so the project's own `.htaccess` is ignored there). Only `backend/public` and the built app are served. `core/api.ts` derives the API path from the page's base href, so the one codebase serves either layout. **The owners' portal has a name of its own, `portal.vetpal.net`** [154]: a `ServerAlias` of those same two blocks rather than a site of its own — the rewrite rules, the caching, the CSP and the TLS settings are then shared by construction and cannot drift, and `vetpal.net` stays the first vhost and so the one an unknown `Host` reaches. **At that name the portal is served at the root and nothing is redirected to it**: `portal.vetpal.net/settings`, not `.../portal/settings`. Apache's whole part in it is the two aliases and keeping that name over `http` (where `www` is folded into the canonical one instead) — every path of it gets `index.html` by the same rules as any other page of the app, and the **reading** of the address is the app's own: `core/portal-host.ts`'s `UrlSerializer`, provided in `app.config.ts` only where the host's first label is `portal`, puts the `portal` segment back when an address is read and takes it off when one is written. So the route table, every `routerLink`, every guard and every `?return=` carry on in terms of `/portal` and only the address is shorter; a guard's own `createUrlTree(['/maintenance'])` is untouched by it, which is how the maintenance page stays reachable there. It can be neither Apache's doing nor a base href's: a base href only ever **prefixes** an address the router writes, and here the address is the shorter of the two. `parse` takes both forms, so the backend's redirect after a sign-in (`LoginController::portal` lands on `/portal`), the link in an owner's message and a bookmark of either shape all open, and the address then corrects itself — the router writes back whatever `serialize` gives it. Two things sit outside the router and so take the rule by hand (`portalPage`, `portalRoute` in the same file): the sign-out's real page load, and the `?return=` that travels through the form post, which has to be the route table's form because the backend checks it is below `portal`. `SANCTUM_STATEFUL_DOMAINS` has to name the host too, or every `/api/portal/*` call from it is read as a token request and answers 401; the session cookie carries no `Domain` (`SESSION_DOMAIN=null`), so the two names keep separate sessions, which is what keeps a clinic's cookie off the portal's name. `PORTAL_URL` (`AppUrl::portal`) is where an owner is emailed to, the one address no request can be read for. |

### Adding a table (the Registry way)
1. Migration in `backend/database/migrations/` (new file; never edit one already run on `vetpal_next`; no CHECK constraints — see section 2 in `skills/backend.md`).
2. Entry in `Registry::TABLES` — `pk`, `prefix` (IDs are prefix + number: `R001`), `display`, `fields`.
3. Field keys available: `type` (text, textarea, email, phone, vat, integer, date, datetime, enum, fk), `required`, `ref`, `options`, `label`, `alias`, `depends`, `show` (md/lg/xl — smallest screen showing the column), `show_parent`, `label_with_parent` (list shows "Λούνα — Μαρία Παπαδοπούλου", search by owner), `hours`/`step`/`after` (datetime), `min`/`max`/`default` (integer), `decimals`/`money` (decimal: digits after the point, and whether a list shows it as euro), `hint` (note under the field), `show_contact` (fk: the chosen record itself under the field — a link to it and its own `contact` columns), `menu` (false: not in the main menu), `section` (the form puts the field under that folding headline instead of the ones a card always shows), `default_first` (fk: left empty it takes the table's first record — an appointment's room; a stored value is never replaced and an import never has to match a column for it), `readonly` (true: the clinic reads it and cannot type into it — the card draws the value where the box would be, and `RecordService::normalize` takes the field out of every save, the row keeping what it had and a new record taking its `default`: an entry's paid amount and status [170]), `list` (false: in the form only, never a column of a list — every `textarea` says it [153]), `nowrap` (true: its list column is never broken across lines, so it is as wide as the value — a microchip's 15 digits), `on_delete` ('set null': deleting the linked record only clears the link, instead of deleting this record with it) and `keeps_name` (fk, with `set null`: the row keeps the **name** of the record the link pointed at, in `{thing}_name` beside it, written the moment that record is deleted and read wherever the link's name would be — so what was done and what was charged outlive the pet, the vet or the material they were about and still say what they were about [186]). `subtitle` (the fields the **card's** heading is followed by: «Σκύλος · Ημίαιμο · Θηλυκό · 5 ετών · Μαρία Παπαδοπούλου». `'age'` among them is not a field — the browser works it out from `date_of_birth` (`shared/age-text.ts`) — and a linked record is named **plainly** there, since `shown()` reads the *dropdown's* label and an owner's carries their phone [162]). Table-level: `describer` (a class with `descriptions(?array $ids)`: what the rows are **called**, worked out on every read, for a display column no stored value can answer for every reader — the books' entries, named in the reader's own language), `order` ([column, direction]: how its list is sorted when the URL asks for nothing — and, where that column is a **date**, the column the list can be narrowed by, «από … έως …» (`?from=&to=`, `Registry::periodColumn()`): a list of events is read by its day, which is the one question the calendar and the cards cannot answer), `computed` (a list column the browser writes out of the row instead of reading off it), `related` (which children a **list row** links to in its «Σχετικά» column, with a count: all of them by default, `false` for none, or a list naming those worth the jump — the column is for a list of *things* and not of *events*; see §4 in `skills/ui.md`, and `Registry::relatedChildren()`) and the three flags that say a save has a consequence elsewhere — `moves_stock`, `ledger` and `validity` (saving or deleting one works a prescription's `valid_until` out again, by `App\Listeners\StampValidity`, so a date the law and not the clinic sets is right whether the card, the generic API or an import wrote the row).
4. Cross-field rules: a table-level `'validator'` class with `rowErrors(array $data): string[]` (never sent to the browser). A `'warner'` class with `rowWarnings(array $row): string[]` is the other half of that: what is worth saying about a row that **was** saved, never a refusal (`RecordService::warnings`, asked of the written row by `RecordController::store`/`update` and `CalendarController::move`, answered as `warnings[]` beside the message, and shown as an amber flash). Also table-level: `'keep_first' => ['message' => …]`, which refuses to delete the **first** record of a list — the one a `default_first` field falls back to (rooms) — by the delete and by a merge away from it alike.
5. Greek labels in `backend/lang/el.json` and `frontend/src/app/core/lang-el.ts` (including `New X`, `Edit X`, `X Id`). **The metadata is translated by the browser's dictionaries, not the server's**: `/api/meta` hands the Registry over in English, so every table label and singular, every field label, every `hint` and every enum option has to be in `lang-{el,es,it}.ts` as well — `backend/lang/*.json` only covers what the server itself says. `RegistryTest::test_every_registry_string_is_in_the_browsers_dictionaries` compares the two halves and names what is missing [129]. A table's **delete dialog** is a key of its own in that comparison [135]: `core/record-delete.ts` builds the title out of the singular itself (`Delete the ${singular.toLowerCase()} «%s»?`), so «Delete the room «W002»?» has to be a line in all three dictionaries like any other — which the books' four tables shipped without.
6. Tests (section 6). Lists, forms, search, sort and child links then work automatically.

---

## 5. Security checklist [9]

- SQL: bindings only; identifiers whitelisted via the Registry.
- XSS: Angular interpolation only (no `innerHTML` with data); strict CSP; security headers on every response.
- CSRF: Sanctum XSRF cookie + `X-XSRF-TOKEN` header.
- Mass assignment: input filtered to Registry fields; client-sent IDs ignored on create; IDs immutable on update.
- Uploads: patient files only (PDF, JPEG, PNG, WebP), type checked by content.
- Redirects: only internal `return` paths.
- What an owner reads in the portal: never a code alone, always the (clinic, owner) pair `App\Support\PortalOwner` worked out from their address — and `PortalRepository::theirs()` makes an empty set of pairs match **nothing** rather than everything, which is the one mistake that class could make. A table that hangs off neither (a prescription's medicines) is read by the (clinic, record) keys of rows **already** narrowed that way, both halves bound, and an empty set of keys asks nothing at all. A closed or deactivated clinic shows nothing; a portal session reaches no clinic route and a clinic session no portal one (`config/sanctum.php`'s `['web']`, `auth:portal`).
- Asking for a portal link answers the same for an address we have and one we have not: anything else would say who is a vet's client.
- Who sees which clinic: never the signed-in row's id, always `User::clinicId()` through `UseTenant` — the one place that decides it. `clinic_id` is not mass assignable, for the same reason IDs aren't: it is what an account can see.
- One-time links (an owner's confirmation, a clinic's invitation): only `sha256` of the token is stored and it is unique; the token lives in the message alone; the message goes before the hash is kept; spending is a single `UPDATE` so a link works exactly once; the public routes are throttled and their token is pinned to `[0-9a-f]{64}` in the route, so anything else is a 404 that never reaches a controller.
- Server details (class names like a table `validator`) are stripped from `/api/meta`.
- Passwords: one policy for every place one is set (`App\Support\PasswordPolicy`) — 10+ characters, both cases and a number, no breached password, nothing built from the account's own details, a 72-**byte** cap, counted in bytes because that is what bcrypt hashes.
- Secrets: never written to files or docs; admin password only hashed in the DB.

---

## 6. Testing skills [43][44]

- **Layout mirrors `app/`**: `app/Services/X.php` → `tests/Unit/Services/XTest.php` (no database, Mockery) and `tests/Feature/Services/XTest.php` (real test database). Every new app file gets both.
- **Repositories unit-tested in pretend mode** (`Tests\Concerns\CapturesQueries`): assert the SQL shape and that user values are bindings.
- **Helpers** in `tests/Concerns`: `CreatesClinicRecords` (seed species/breeds, `makePatient()`, `api()` as a signed-in user), `UsesLegacyDatabase`, `ReadsDictionaries` (the keys of `frontend/src/app/core/lang-{el,es,it}.ts`, read by the two tests that check nothing is left in English).
- **Separate databases** via `backend/.env.testing`: `vetpal_test`, `vetpal_test_legacy` (+ `_N` per parallel worker); `Tests\TestCase` refuses any other database name, so tests can never touch `vetpal_next` or `vetpal`.
- Mocks typed as intersections (`MockInterface&RecordRepository`); `Event::fake()` to assert dispatches.
- **No test touches the network**: `Tests\TestCase` binds an `UncompromisedVerifier` that answers "fine" for every password, so the breached-password check never calls out; the refusal is covered by binding one that answers the opposite (`ProfileControllerTest`).
- **Freeze the clock for anything dated**: `Carbon::setTestNow()` while writing `account_events` and again for "now" when reading bills (`BillingServiceTest` pins exact euro figures that way), and clear it in `tearDown`.
- **The signed-in user is cached in the test's app**: after changing that account's row (`created_at`, `name`, a plan), call `$this->app['auth']->forgetGuards()` or the next request still sees the old values.
- Run: the tests covering the change (`php artisan test --filter=NotifyService`, or the test files' paths). The **whole** suite — `php artisan test --parallel` (after migration changes: `--recreate-databases`), currently 1311 tests — **only when the user asks for it**; see §8.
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

- **Run the whole suite only when told to**: after backend changes run the tests that cover the change (`--filter`, or the files that were touched and the ones testing them); `php artisan test --parallel` over everything takes minutes, so it is run when the user asks for it, not after each small change. Tests are still *written* for every new app file as always (§6) — they are simply not all run every time. Say which ones were run.
- **Verify for real**: after frontend changes run `cd frontend && npm run build` (never `npx ng build` — see §CSP and static files in `skills/frontend.md`); check behaviour end-to-end with curl against Apache (`http://localhost/vetpal/backend/public/api/...`, CSRF cookie + `X-XSRF-TOKEN` + `Referer`). Say plainly what was and wasn't checked (e.g. UI not seen in a browser).
- **Changes stay local** unless the user asks for a deploy: edit and verify in the local checkout (`C:/xampp/htdocs/vetpal`) and leave the server (`ubuntu@tobak.gr`, `/var/www/html/vetpal`) alone. Deploying is `bash scripts/deploy.sh` on the server (`--check` first says what it would do; `--verify` only asks whether the running site answers, which is also what to run after a certificate or vhost change): it pulls `origin/main` — the user pushes — installs what the lock files changed **or is missing altogether**, migrates, rebuilds the one bundle the live site needs (`npm run build:root`, never `npx ng build`), clears Laravel's caches and then checks both names. It lives in the repo so it is reviewed and versioned like everything else, which is why it re-execs itself from a copy in `/tmp`: bash reads a script as it runs, and the pull rewrites this one. The checks are made **without** `-k` and a failed one fails the script, so an expired or wrongly-named certificate is caught here rather than by an owner — `portal.vetpal.net` was served a certificate naming only `vetpal.net` for days without anything noticing. It refuses to run with tracked files modified on the server, so a build can't ship an uncommitted edit; a half-deploy (backend route gone, old bundle still linking to it) breaks the live site.
- **Migrations**: new migration file per change; run `php artisan migrate --force` on `vetpal_next`; clean up any test records created on the live database.
- **Edits**: use exact-string replacements (Edit tool or a PHP script with "must match once" checks). Avoid inline `php -r`/`sed` regex rewrites and long bash heredocs containing PHP — they have emptied files and broken on quoting before; on Windows `sed` also eats backslashes in replacements.
- Windows/XAMPP: PHP prints an Xdebug connect warning on every CLI run — filter it out of output; Greek JSON for curl goes through a UTF-8 file (`--data-binary @file.json`).
- Prefer frontend fixes when the user says the *frontend* is slow [30]; don't run heavy diagnostics the user declined.
