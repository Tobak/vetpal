#!/usr/bin/env bash
# Deploy VetPal on a server: pull, install what actually changed, migrate,
# build the app, clear the caches, then check both names answer.
#
#   bash scripts/deploy.sh           deploy
#   bash scripts/deploy.sh --check   say what would happen, change nothing
#   bash scripts/deploy.sh --verify  only check the running site, deploy nothing
#
# It lives in the repo rather than in ~ so it is reviewed, versioned and
# deployed by the very pull it performs. That costs one precaution: bash reads
# a script as it runs, so a pull that rewrites this file under the running
# shell would make it jump mid-deploy. So it re-execs itself from a copy
# before it touches anything.
#
# One bundle, two names:
#   frontend/dist/vetpal-root   base href "/"   -> vetpal.net, portal.vetpal.net
# The portal is the same build at a second name (SKILLS [154]); what makes it
# the portal is the app's own reading of the address, so there is nothing
# separate to build or deploy for it. The /vetpal/ build (npm run build) is the
# developer's own XAMPP layout and is never built here.
set -euo pipefail

APP=${VETPAL_DIR:-/var/www/html/vetpal}
MODE=${1:-}

# Run from a copy, so `git merge` cannot rewrite this script under the shell.
if [ "${VETPAL_DEPLOY_COPY:-}" != "1" ]; then
  copy=$(mktemp /tmp/deploy-vetpal.XXXXXX)
  cp "$0" "$copy"
  VETPAL_DEPLOY_COPY=1 exec bash "$copy" "$@"
fi
trap 'rm -f "$0"' EXIT

say() { printf '\n== %s ==\n' "$1"; }
die() { printf '\n!! %s\n' "$1" >&2; exit 1; }
ver() { cat "$1/version.json" 2>/dev/null || echo '(never built)'; }

fails=0

# Everything in here only reads. The names are resolved to this machine, so a
# deploy is checked here even when DNS points somewhere else - and without -k,
# so an expired or wrongly-named certificate fails the deploy instead of
# passing quietly, which is how a broken portal name went unnoticed once.
site_checks() {
  local R="--resolve vetpal.net:443:127.0.0.1 --resolve portal.vetpal.net:443:127.0.0.1 --resolve tobak.gr:443:127.0.0.1"
  local R80="--resolve portal.vetpal.net:80:127.0.0.1"

  check() { # what, url, expected code (regex), [extra curl args]
    local code
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 $R ${4:-} "$2" 2>/dev/null || echo 000)
    if printf '%s' "$code" | grep -qE "^($3)$"; then
      printf '  %-46s %s\n' "$1" "$code"
    else
      printf '  %-46s %s  FAILED (wanted %s)\n' "$1" "$code" "$3"
      fails=$((fails + 1))
    fi
  }

  say "Checking the sites"
  check "https://vetpal.net/"                        https://vetpal.net/                        200
  check "https://vetpal.net/records/patients/P001"   https://vetpal.net/records/patients/P001   200
  check "api/meta (401 without a session)"           https://vetpal.net/backend/public/api/meta 401
  check "https://portal.vetpal.net/"                 https://portal.vetpal.net/                 200
  check "https://portal.vetpal.net/settings"         https://portal.vetpal.net/settings         200
  check "http -> https, portal keeps its name"       http://portal.vetpal.net/settings          301 "$R80"
  check "https://tobak.gr/vetpal/ (301 away)"        https://tobak.gr/vetpal/                   301
  check "https://tobak.gr/ (the other site)"         https://tobak.gr/                          200

  echo "  status:  $(curl -s --max-time 20 $R https://vetpal.net/backend/public/api/status)"
  echo "  version: $(curl -s --max-time 20 $R https://vetpal.net/version.json)"

  # One certificate names both (SKILLS [154]); print what is actually served,
  # so a name missing from it is seen here rather than by an owner.
  say "Certificate served"
  local name
  for name in vetpal.net portal.vetpal.net; do
    printf '  %-20s %s\n' "$name" \
      "$(echo | openssl s_client -connect 127.0.0.1:443 -servername "$name" 2>/dev/null \
         | openssl x509 -noout -enddate -ext subjectAltName 2>/dev/null \
         | tr '\n' ' ' | sed 's/X509v3 Subject Alternative Name://; s/  */ /g')"
  done
}

cd "$APP" 2>/dev/null || die "No checkout at $APP. Set VETPAL_DIR if it lives elsewhere."
[ -d .git ] || die "$APP is not a git checkout."

say "Where this server is now"
hostname | sed 's/^/  host:  /'
git --no-pager log --oneline -1 | sed 's/^/  /'
echo "  built: $(ver frontend/dist/vetpal-root/browser)"

if [ "$MODE" = "--verify" ]; then
  site_checks
  say "Verify only - nothing was deployed"
  [ "$fails" -eq 0 ] || die "$fails check(s) failed."
  exit 0
fi

# A build would quietly ship uncommitted edits; stop instead.
dirty=$(git status --porcelain --untracked-files=no)
[ -z "$dirty" ] || { echo "$dirty" | sed 's/^/  /'; die "Tracked files are modified here. Commit, stash or restore them first."; }

say "What is waiting on origin"
git fetch --quiet origin
before=$(git rev-parse HEAD)
after=$(git rev-parse origin/main)
if [ "$before" = "$after" ]; then
  echo "  nothing new - already at origin/main"
else
  git --no-pager log --oneline "$before..$after" | sed 's/^/  /'
fi

if [ "$MODE" = "--check" ]; then
  say "Check only - nothing was changed"
  exit 0
fi

if [ "$before" != "$after" ]; then
  say "Pulling"
  git merge --ff-only origin/main | sed 's/^/  /'
fi

# A lock file that did not change needs no install - but a missing vendor or
# node_modules does, which is what makes this safe on a fresh checkout.
changed() { [ "$before" != "$after" ] && ! git diff --quiet "$before" "$after" -- "$1"; }

say "Dependencies"
if [ ! -d backend/vendor ] || changed backend/composer.lock; then
  ( cd backend && composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader ) | tail -3 | sed 's/^/  /'
else
  echo "  backend: composer.lock unchanged, skipped"
fi
if [ ! -d frontend/node_modules ] || changed frontend/package-lock.json; then
  ( cd frontend && npm ci ) | tail -3 | sed 's/^/  /'
else
  echo "  frontend: package-lock.json unchanged, skipped"
fi

say "Database"
( cd backend && php artisan migrate --force ) | sed 's/^/  /'

say "Building (base href /)"
# npm run build:root, never `npx ng build`: that one skips version-assets.mjs,
# so index.html keeps unversioned links and open tabs never see the new build.
( cd frontend && npm run build:root ) | grep -E "version-assets|bundle generation|ERROR|error" | sed 's/^/  /'

say "Clearing Laravel's caches"
( cd backend && php artisan optimize:clear ) | tail -2 | sed 's/^/  /'

site_checks

say "Done"
git --no-pager log --oneline -1 | sed 's/^/  /'
[ "$fails" -eq 0 ] || die "$fails check(s) failed - the deploy went out, but the site is not answering as it should."
