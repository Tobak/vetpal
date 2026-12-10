# VetPal

Veterinary clinic management: owners, patients, vets, appointments (with a
weekly calendar), clinical history, materials and stock, species/breed lists, in
English, Spanish, Italian and Greek.

- `backend/` — Laravel 13 JSON API (Sanctum cookie login), MySQL database `vetpal_next`
- `frontend/` — Angular 20 app (standalone components, Bootstrap 5)

Served by XAMPP's Apache at **http://localhost/vetpal/** (see `.htaccess`: only
the built app and `backend/public` are reachable).

## Accounts

Each account is a clinic of its own: people sign up on the login page (**Create an account**)
and get an empty clinic with the standard species and breeds. Every clinic table has a
`user_id`; records are keyed by (user, code), so each clinic numbers from O001, P001…, and every
link includes the user, so the database itself refuses a link to another account's record. All
queries go through `App\Support\Tenant` (set per request by the `UseTenant` middleware); with no
user set they fail instead of reading everyone's data. `tests/Feature/Http/TenantIsolationTest.php`
checks two clinics with the same codes never mix.

## Everyday commands

```bash
# Rebuild the app after changing frontend/src
cd frontend && npm run build

# Develop with live reload: two terminals, then open http://localhost:4200
cd backend  && php artisan serve --host=127.0.0.1 --port=8000
cd frontend && npx ng serve        # proxies /vetpal/backend/public to :8000

# Backend tests
cd backend && php artisan test                 # all (tests/Unit + tests/Feature)
cd backend && php artisan test --testsuite=Unit   # database-free tests only
cd backend && php artisan test --parallel         # faster, one database per worker
```

### Testing environment

Tests use `backend/.env.testing` (loaded because `phpunit.xml` sets `APP_ENV=testing`):
their own app key, in-memory session/cache/mail, and two MySQL databases that the tests
empty and rebuild:

| Database | Used for |
|---|---|
| `vetpal_test` | everything (`_test_test_1`, `_2`… per worker with `--parallel`) |
| `vetpal_test_legacy` | stand-in for the original `vetpal` database in the `vetpal:copy-legacy` tests |

`tests/bootstrap.php` creates them if missing (MySQL must be running), and the tests refuse to
start if the configured databases aren't `*_test` / `*_test_legacy` — so they can never wipe
`vetpal_next` or `vetpal`. If parallel worker databases get out of step with the migrations,
run once with `php artisan test --parallel --recreate-databases`.

Tests mirror `backend/app`: `app/Services/RecordService.php` is tested by
`tests/Unit/Services/RecordServiceTest.php` and `tests/Feature/Services/RecordServiceTest.php`.

## Versioned static files (cache busting)

`npm run build` versions the app's JavaScript and CSS (compiled from the TypeScript sources) in
two ways:

- the build names each file after its content (`main-VTSNHQ6U.js`, `styles-SXFU7C7P.css`), and
- `frontend/scripts/version-assets.mjs` then adds a release number to their links in `index.html`:
  `main-VTSNHQ6U.js?v=7`. The number goes up by one whenever the built code changes and stays the
  same otherwise; the current one is in `frontend/assets-version.json` (`assets-version-root.json`
  for `build:root`), each checkout's own and ignored by git.
- the same number goes into the page and `version.json`: an open tab checks it (every 5 minutes,
  on returning to the tab and on page changes), shows a "new version" bar and loads the new build
  at the next page change (`frontend/src/app/core/updates.ts`), so nobody needs to clear caches.

Use `npm run build`, not `npx ng build` (which skips the ?v= step). `.htaccess` lets browsers cache
those files for a year and makes them recheck `index.html` (which links to them) every time, so a
new build is seen immediately. The icons the build copies unrenamed (`favicon.ico`, `favicon.svg`,
`apple-touch-icon.png`) are linked with a manual `?v=N` in `frontend/src/index.html` — bump it when
you change them.

## Setting up from scratch

```bash
cd backend
composer install
cp .env.example .env && php artisan key:generate   # then set DB_* (MySQL) in .env
php artisan migrate --seed       # tables, species/breeds, first login (password printed)
php artisan vetpal:copy-legacy   # optional: copy records from the original `vetpal` database
php artisan vetpal:breed-photos  # optional: sample photos of each patient's breed (Wikimedia Commons, credited)
# Both work on one user's clinic: the first user's, or --user=email

cd ../frontend
npm install && npm run build
```

## Where things are

| What | Where |
|---|---|
| Table definitions (fields, labels, validation, column visibility) | `backend/app/Support/Registry.php` — the app's forms and lists are built from it |
| Generic list/search/validation logic | `backend/app/Services/Records.php` |
| API routes | `backend/routes/api.php` |
| Patient files (lab results, imaging, letters) and photos | `backend/storage/app/private/attachments/` (not web-reachable; served only through the logged-in API, `App\Services\AttachmentService`) |
| Translations (Spanish, Italian, Greek) | `backend/lang/{es,it,el}.json` (server messages), `frontend/src/app/core/lang-{es,it,el}.ts` (interface) |
| Materials (stock, batches, use in visits, controlled-drugs register) | `backend/app/Services/StockService.php`, `frontend/src/app/pages/register-page.ts` |
| Import from other software (CSV / Excel files or a whole folder, column matching, Excel templates) | `backend/app/Services/ImportService.php`, `backend/app/Support/ImportFile.php`, `frontend/src/app/pages/import-page.ts`; uploaded files wait in `backend/storage/app/imports/` for 1 hour |
| Pages | `frontend/src/app/pages/` |

## Backups

Back up **both** the `vetpal_next` database (`mysqldump vetpal_next`) **and** the folder
`backend/storage/app/private/attachments/`, which holds patients' files and photos (the
database only records them). Restoring one without the other leaves files without records, or
records without files.
