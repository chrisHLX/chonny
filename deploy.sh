#!/usr/bin/env bash
#
# deploy.sh — the ONLY supported way to ship a code change to production from now on.
#
# Written 2026-08-29 after a real incident: a plain `git pull` on the production server left
# php-fpm serving old OPcache bytecode (opcache.validate_timestamps=Off on this box, confirmed
# 2026-08-28 — restarting php-fpm is the ONLY way already-running workers pick up new PHP code).
# The stale bytecode computed and wrote a Redis-cached array missing a field the current blade
# template required, causing a real 500 for real users on /wow-comps. Bumping the app-level spell
# cache version did NOT fix it, because the stale cache entry was already sitting under the
# CURRENT version number — the version only changes which key a *future* write uses, it does
# nothing to a key that already exists. See DEPLOY.md for the full incident writeup.
#
# This script exists so none of the fix steps depend on a human remembering them under pressure
# with real users seeing errors. Run it in place of a bare `git pull`:
#
#   cd /var/www/mindcollector && ./deploy.sh
#
# Safe to re-run. Exits early (does nothing) if there was nothing new to pull, unless --force is
# passed (use --force if you only need the safety-net steps re-run without a code change, e.g.
# after you've directly edited data/spelldata/*-overrides.txt and re-imported by hand).
#
set -euo pipefail

# Resolve this script absolutely BEFORE the cd, so the stage-2 exec below cannot be broken by a
# relative $0 (e.g. `bash ../mindcollector/deploy.sh`) once the working directory has moved.
SELF="$(cd "$(dirname "$0")" && pwd)/$(basename "$0")"

cd "$(dirname "$SELF")"

FORCE=0
if [[ "${1:-}" == "--force" ]]; then
    FORCE=1
fi

LOG_DIR="storage/logs"
# Reused across the stage-2 exec handoff below so one deploy still produces exactly one log.
LOG_FILE="${LOG_FILE:-${LOG_DIR}/deploy-$(date +%Y%m%d-%H%M%S).log}"
mkdir -p "$LOG_DIR"

# Every echo below also lands in the timestamped log file — this IS the "detailed live run
# breakdown" record: what changed, what ran, and what the post-deploy smoke test found, kept on
# disk instead of only ever existing in a terminal scrollback that's gone the moment it's closed.
exec > >(tee -a "$LOG_FILE") 2>&1

if [[ "${DEPLOY_STAGE:-1}" == "1" ]]; then
    echo "=== Deploy started $(date -u +"%Y-%m-%dT%H:%M:%SZ") ==="
fi

# --- Self-stability guard ------------------------------------------------------------------
#
# Bash reads a script incrementally by byte offset, so a `git pull` that rewrites THIS file
# mid-run leaves execution continuing at the old offset inside the new bytes — silently running
# a spliced mix of both versions, with no error anywhere.
#
# This is not hypothetical. On 2026-09-07 a deploy that changed deploy.sh reported success and
# exited 0 while never running the npm build or the spell import, and used the PREVIOUS smoke-URL
# list. Production was left with new code and a new schema but an empty spell_counters table and
# a stale CSS bundle — the badge-orange fix in that same deploy was not actually live.
#
# Fix: do the pull, then hand off with `exec` to the freshly-pulled file, which bash re-reads
# from byte 0. Stage 2 gets the commit range through the environment.
if [[ "${DEPLOY_STAGE:-1}" == "1" ]]; then
    BEFORE_COMMIT=$(git rev-parse HEAD)
    echo "Current commit: ${BEFORE_COMMIT}"

    # Machine-generated artifacts that this script itself rewrites later in the run (kits embed
    # the deployed-commit fingerprint, so they differ from the committed copies by design). They
    # are tracked, so without this a pull aborts with "local changes would be overwritten" —
    # discarding them is safe precisely because the run regenerates them from scratch.
    git checkout -- data/spell-kits/ 2>/dev/null || true
    git checkout -- data/matchup-profiles/ 2>/dev/null || true
    git checkout -- deploy.sh 2>/dev/null || true

    echo "==> git pull"
    git pull

    AFTER_COMMIT=$(git rev-parse HEAD)

    if [[ "$BEFORE_COMMIT" == "$AFTER_COMMIT" && "$FORCE" -eq 0 ]]; then
        echo "==> Already up to date (${AFTER_COMMIT:0:7}) — nothing to deploy. Use --force to re-run the safety-net steps anyway."
        echo "=== Deploy finished (no-op) $(date -u +"%Y-%m-%dT%H:%M:%SZ") ==="
        exit 0
    fi

    export DEPLOY_STAGE=2 BEFORE_COMMIT AFTER_COMMIT LOG_FILE
    exec bash "$SELF" "$@"
fi


echo "==> Deploying ${BEFORE_COMMIT:0:7} -> ${AFTER_COMMIT:0:7}"

# While this runs, storage/app/deploying exists: a norms rebuild queued meanwhile waits until after
# it (RefreshPopulationNorms), since the import and kit rebuild below take the one vCPU and pushed
# that job past its limit (2026-11-27). Removed however the script ends.
touch storage/app/deploying
trap 'rm -f storage/app/deploying' EXIT

CHANGED_FILES=$(git diff --name-only "$BEFORE_COMMIT" "$AFTER_COMMIT" || true)
echo "--- Changed files ---"
echo "$CHANGED_FILES"
echo "---------------------"

# --- Fast path: nothing the running site executes changed ----------------------------------
#
# Committed norms (data/population/), docs, markdown and the PC-only tools (tools/) are read from
# disk or never run here, so no OPcache, worker or kit can go stale on them. The full run below
# would restart php-fpm, bump the spell cache version (dropping every kit onto the slow path until
# regenerated, rule 17) and rebuild all 40 kits: about two and a half minutes on this one core,
# for a JSON file (2026-10-11). Anything else, or --force, takes the full run.
RUNTIME_CHANGED=$(echo "$CHANGED_FILES" | grep -vE '^(data/population/|docs/|tools/)|\.md$' | grep -v '^$' || true)
if [[ -n "$CHANGED_FILES" && -z "$RUNTIME_CHANGED" && "$FORCE" -eq 0 ]]; then
    echo "==> Only data, docs and PC tools changed: no restart, no cache bump, no kit rebuild."
    echo "==> Rebuilding the live norms (wow:population-refresh)"
    sudo -u "$(stat -c %U storage/app)" nice -n 15 php -d memory_limit=1G artisan wow:population-refresh || echo "    (refresh failed; pages keep the copy they had)"
    echo "==> Spell names still untranslated (wow:translate-spell-names --report)"
    sudo -u "$(stat -c %U storage/app)" php -d memory_limit=1G artisan wow:translate-spell-names --report || echo "    (report failed)"
    echo "==> Post-deploy smoke test"
    for url in "https://mindcollector.com/" "https://mindcollector.com/wow/comps"; do
        code=$(curl -sL -o /dev/null -w '%{http_code}' --max-time 20 "$url" || echo "000")
        echo "    ${code}  ${url}"
    done
    echo "=== Deploy finished (data only) ${AFTER_COMMIT:0:7} $(date -u +"%Y-%m-%dT%H:%M:%SZ") ==="
    exit 0
fi

if echo "$CHANGED_FILES" | grep -q '^composer\.lock$'; then
    echo "==> composer.lock changed — running composer install"
    composer install --no-dev --optimize-autoloader --no-interaction
fi

# The desktop pages (resources/views/desktop) carry their own styles, so they never need the site's
# CSS rebuilt. And the build goes to a folder beside the live one and is swapped in (2026-10-30):
# `npm run build` empties public/build first, and for the minute it ran every page on the site was a
# 500 ("Vite manifest not found"), which players met mid-deploy. The previous build's files are kept
# for pages already open in a browser.
if echo "$CHANGED_FILES" | grep -vE '^resources/views/desktop/' | grep -qE '^(package-lock\.json|package\.json|resources/)'; then
    echo "==> Frontend assets changed — running npm build (into public/build-next, then swapped in)"
    npm ci
    rm -rf public/build-next
    nice -n 15 npx vite build --outDir public/build-next --emptyOutDir
    if [[ -f public/build-next/manifest.json ]]; then
        if [[ -d public/build/assets ]]; then
            grep -o '"file": "assets/[^"]*"' public/build/manifest.json 2>/dev/null | sed 's/"file": "//; s/"$//' \
                | while read -r f; do [[ -f "public/build/$f" ]] && cp -n "public/build/$f" "public/build-next/$f"; done
        fi
        rm -rf public/build-old
        [[ -d public/build ]] && mv public/build public/build-old
        mv public/build-next public/build
        rm -rf public/build-old
    else
        echo "    !! the build wrote no manifest: the live assets are left as they were"
    fi
fi

echo "==> Running migrations (safe no-op if nothing pending)"
php artisan migrate --force

echo "==> Clearing view/route/config caches (cheap, always safe even if nothing was cached)"
php artisan view:clear
php artisan route:clear
php artisan config:clear

# The version the server runs, so this keeps working across a PHP upgrade.
PHP_FPM="php$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-fpm"
echo "==> Restarting ${PHP_FPM} — THE step that actually clears stale OPcache bytecode."
echo "    (opcache.validate_timestamps is Off on this box — without this restart, already-"
echo "    running workers keep executing whatever code was compiled at their last restart,"
echo "    regardless of what git pull just changed on disk.)"
sudo systemctl restart "$PHP_FPM"

echo "==> Restarting queue workers (they hold class definitions in memory for their whole run;"
echo "    same staleness risk as php-fpm, different mechanism — a long-lived CLI process, not"
echo "    OPcache)"
php artisan queue:restart

echo "==> Writing the deployed-commit fingerprint (storage/app/deployed-commit.txt) — read by"
echo "    TalentSelectionService::deployedCodeFingerprint() and folded into every"
echo "    wow_spell_references:* cache key. Written HERE, strictly AFTER the PHP-FPM restart"
echo "    above, on purpose: this guarantees the fingerprint only ever changes to a new value"
echo "    once the process serving requests is actually running the code that value describes —"
echo "    closing the exact race that made bumping spellCacheVersion() alone insufficient during"
echo "    the 2026-08-28 incident (see DEPLOY.md). Do not move this step earlier."
mkdir -p storage/app
git rev-parse --short HEAD > storage/app/deployed-commit.txt
echo "    Fingerprint now: $(cat storage/app/deployed-commit.txt)"

echo "==> Bumping the WoW spell-reference cache version — belt-and-suspenders alongside the"
echo "    fingerprint above; still the right tool for a DATA-only change (import:spelldata, an"
echo "    admin default-build edit) that doesn't involve a code deploy at all."
php artisan tinker --execute="app(App\Http\Services\TalentSelectionService::class)->bumpSpellCacheVersion(); echo 'Spell cache version now: ' . app(App\Http\Services\TalentSelectionService::class)->spellCacheVersion();"

# --- Spell data derivation -----------------------------------------------------------------
#
# Both branches below MUST run after the fingerprint write above, never before: a precomputed
# kit file embeds the fingerprint it was built against, so building kits first would stamp them
# with the OLD value and they would be invalidated seconds later by the write above.
#
# This used to be a printed reminder telling a human to look up the patch version and run the
# import by hand, because a wrong version argument silently forks every patch-scoped table
# rather than failing. That is now impossible to get wrong: `import:spelldata wow` with no patch
# argument reuses the DB's own current patch and refuses to run if there isn't one. Since
# 2026-09-16 a new game build relabels that row in place rather than forking (PatchResolver).
if echo "$CHANGED_FILES" | grep -qE '^data/spelldata/|^database/migrations/.*(spell|talent)'; then
    echo "==> Spell data or a spell/talent migration changed — running the full import."
    echo "    No patch argument is passed on purpose: the command imports into the current"
    echo "    patch row and relabels it to the build the SimC dump headers report, keeping"
    echo "    every relationship (see PatchResolver). Forking a new row needs --new-patch."
    php -d memory_limit=1024M artisan import:spelldata wow
    # import:spelldata regenerates every spec kit itself as its final step, so the standalone
    # precompute below would be redundant work on an already-slow deploy.
else
    echo "==> Regenerating precomputed spell kits (data/spell-kits/{class}/{spec}.json)."
    echo "    This is NOT optional housekeeping. Every kit file embeds the deployed-commit"
    echo "    fingerprint written moments ago, so EVERY deploy invalidates all 40 of them by"
    echo "    definition. Nothing else regenerates them, and a stale kit silently falls back to"
    echo "    a live recompute: profiled at 6,964ms/3,042 queries for a 3-spec WowComps render"
    echo "    versus 970ms/146 with fresh files. Before this step existed, production ran that"
    echo "    slow path after every single deploy."
    # At low priority (2026-10-30): on this one core the kits took the CPU from every page for two
    # minutes, and players met a slow site through every deploy.
    nice -n 15 php -d memory_limit=1024M artisan wow:precompute-spell-kits
fi

echo "==> Rebuilding Matchup Lab profiles (data/matchup-profiles/{class}/{spec}.json)."
echo "    AFTER the kits, never before: a profile is a narrowing of the same kit, so with fresh"
echo "    kits this is a few seconds of JSON reads, and with stale ones it is the full"
echo "    ~7s-per-spec live computation forty times over. /wow/matchup-lab reads these six at a"
echo "    time with no database query at all; a spec whose profile is missing is excluded from"
echo "    the matchup by name rather than simulated with an empty answer pool, which would read"
echo "    as a short pool and silently move the verdict."
nice -n 15 php -d memory_limit=1024M artisan wow:build-matchup-profiles

echo "==> Applying the committed icon manifest (data/spelldata/icon-manifest.json)."
echo "    Fills spells/classes/specs icon_name from the committed manifest wherever it is still"
echo "    NULL. Zero Blizzard API calls, idempotent, and cheap. It lives here because the icon"
echo "    FILES and the manifest travel in git while icon_name is a database column, so a fresh"
echo "    environment — or any spell added since the last run — has the file on disk and no row"
echo "    pointing at it. import:spelldata does NOT do this. Skipping it is invisible until"
echo "    someone notices blank icons: on 2026-09-07 production had 4,914 current-patch spells"
echo "    whose icon was sitting on disk, unreferenced, because this had never been run there."
php artisan wow:apply-icon-manifest

echo "==> Rebuilding the live norms (wow:population-refresh): the archive bundle plus every"
echo "    uploaded round, measured by the code just deployed. About 10 seconds. Run as the owner"
echo "    of storage/ (the queue workers' user): run as root, it left files the workers' own"
echo "    rebuilds could not replace (2026-10-11)."
sudo -u "$(stat -c %U storage/app)" nice -n 15 php -d memory_limit=1G artisan wow:population-refresh || echo "    (refresh failed; pages keep the copy they had)"

echo "==> Spell names still untranslated: the list to add by hand to"
echo "    data/spelldata/spell-name-translations.txt (docs/international.md, \"The name table\")."
sudo -u "$(stat -c %U storage/app)" php -d memory_limit=1G artisan wow:translate-spell-names --report || echo "    (report failed)"

echo "==> Post-deploy smoke test"
# Game-scoped pages moved under /wow on 2026-09-16. The canonical URLs are listed so the check
# verifies the real page; '/' and one old path are kept deliberately, to prove the redirect chain
# still lands somewhere that renders — that is now a thing that can break on its own.
SMOKE_URLS=(
    "https://mindcollector.com/"
    "https://mindcollector.com/wow/comps"
    "https://mindcollector.com/wow/matchup-lab"
    "https://mindcollector.com/wow/pvp-guides"
    "https://mindcollector.com/wow/spells"
    "https://mindcollector.com/browse-guides"
    "https://mindcollector.com/wow-comps"
    # /training shipped on 2026-10-23 with five new tables of its own. It is signed-out readable,
    # so it belongs here: a break in it would otherwise pass every check in this script.
    "https://mindcollector.com/training"
    # The sample is the one page a visitor sees before installing anything, and it serves four
    # committed HTML snapshots rather than rendering them — so it can break without any template
    # changing, which nothing else here would catch.
    "https://mindcollector.com/wow/sample"
    "https://mindcollector.com/wow/app"
)
SMOKE_FAILED=0
for url in "${SMOKE_URLS[@]}"; do
    # -L follows redirects and reports the FINAL status. Without it a route that legitimately
    # redirects reads as a failure: /pvp-guides 302s to a default class/spec by design, which
    # tripped this check on 2026-09-07. Following it is also the better signal — it verifies
    # the destination actually renders, not merely that a redirect was issued.
    code=$(curl -sL -o /dev/null -w '%{http_code}' --max-time 20 "$url" || echo "000")
    echo "    ${code}  ${url}"
    if [[ "$code" != "200" ]]; then
        SMOKE_FAILED=1
    fi
done

echo "==> Checking laravel.log for errors logged during this deploy"
DEPLOY_START_EPOCH=$(date -d "@$(stat -c %Y "$LOG_FILE" 2>/dev/null || echo 0)" +%s 2>/dev/null || echo 0)
NEW_ERRORS=$(awk -v start="$(date -u +"%Y-%m-%d %H:%M")" '$0 >= "[" start { print }' storage/logs/laravel.log 2>/dev/null | grep -c '\.ERROR:' || true)
echo "    ERROR-level log lines around this deploy window: ${NEW_ERRORS:-0}"

echo "=== Deploy finished ${AFTER_COMMIT:0:7} $(date -u +"%Y-%m-%dT%H:%M:%SZ") ==="

if [[ "$SMOKE_FAILED" -eq 1 ]]; then
    echo ""
    echo "!!! SMOKE TEST FAILED — one or more pages did not return 200. Check ${LOG_FILE} and"
    echo "!!! storage/logs/laravel.log immediately. Consider: is this the same OPcache/stale-"
    echo "!!! cache class of bug? Try: sudo systemctl restart ${PHP_FPM}, then bump the spell"
    echo "!!! cache version again, then re-check."
    exit 1
fi

echo "Deploy log saved to: ${LOG_FILE}"
