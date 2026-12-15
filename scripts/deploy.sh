#!/usr/bin/env bash
# Deployment pipeline, run by hand from the developer machine:  bash scripts/deploy.sh
#
# Stops at the first failing step. Order: clean tree on main -> JS tests -> build matches what is committed -> PHP tests -> push ->
# (one SSH connection) database backup, pull, migrate, clear caches, health check of the paid shops, login page answers 200.
#
# Server details are not kept in this (public) repository. Set them once in ~/.zaylotix-deploy :
#   DEPLOY_SSH="user@host"   DEPLOY_PORT=65002   DEPLOY_KEY="$HOME/.ssh/your_key"   DEPLOY_PATH="path/to/app"   DEPLOY_URL="https://your.site"
#
# SKIP_PHP_TESTS=1 skips the long PHP suite (only when it has just passed on this exact commit).
set -euo pipefail
cd "$(dirname "$0")/.."

[ -f "$HOME/.zaylotix-deploy" ] && . "$HOME/.zaylotix-deploy"
: "${DEPLOY_SSH:?set DEPLOY_SSH in ~/.zaylotix-deploy}" "${DEPLOY_KEY:?}" "${DEPLOY_PATH:?}" "${DEPLOY_URL:?}"
DEPLOY_PORT="${DEPLOY_PORT:-22}"

step() { printf '\n== %s\n' "$1"; }

step "clean tree on main"
[ "$(git rev-parse --abbrev-ref HEAD)" = "main" ] || { echo "not on main"; exit 1; }
[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "uncommitted changes"; exit 1; }
git fetch -q origin
[ -z "$(git log HEAD..origin/main --oneline)" ] || { echo "origin/main is ahead — pull first"; exit 1; }

step "JavaScript tests"
npx vitest run

step "production build matches the committed one"
npx vite build > /dev/null
[ -z "$(git status --porcelain public/build)" ] || { echo "public/build changed — commit the new build first"; exit 1; }

if [ "${SKIP_PHP_TESTS:-0}" != "1" ]; then
    step "PHP tests"
    php artisan test
fi

step "push"
git push -q origin main

step "server: backup, pull, migrate, health check"
ssh -p "$DEPLOY_PORT" -i "$DEPLOY_KEY" -o BatchMode=yes -o ServerAliveInterval=30 "$DEPLOY_SSH" "set -e
cd '$DEPLOY_PATH'
before=\$(git rev-parse --short HEAD)
php artisan zaylotix:backup
git pull -q origin main
# packages only when the lock file moved; the old vendor folder is kept beside it until the next time, as the way back
if ! git diff --quiet \$before HEAD -- composer.lock; then
    rm -rf vendor.previous && cp -a vendor vendor.previous
    composer install --no-dev --no-scripts --optimize-autoloader --no-interaction
    php artisan package:discover
fi
php artisan migrate --force
php artisan optimize:clear > /dev/null
echo \"deployed \$before -> \$(git rev-parse --short HEAD)\"
php artisan zaylotix:self-check | grep -E 'FAIL|SELF-CHECK' || true"

step "login page"
code=$(curl -s -o /dev/null -w '%{http_code}' "$DEPLOY_URL/login")
echo "$code"
[ "$code" = "200" ] || { echo "LOGIN PAGE IS NOT ANSWERING — check the server now"; exit 1; }
