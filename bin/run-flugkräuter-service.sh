#!/usr/bin/env bash
# Runs the upgrade pipeline against the keboola/flugkräuter-service repo.
#
set -euo pipefail

FLUGKRAUTER_REPO='/d/work/flugkräuter-service'
UPGRADE_WORKTREE='/d/work/flugkräuter-service-upgrade'
UPGRADE_BRANCH="upgrade-$(date +%Y-%m-%d)"
TARGET_PHP_VERSION='8.4'
SKELETON='/d/work/symfony-skeleton'
APP_UPDATER="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

echo "==> Fetching origin"
git -C "$FLUGKRAUTER_REPO" fetch origin

# Starting commit: pinned to a specific commit on main for reproducible runs.
# abcd1234 = Merge pull request #123, 2026-10-10 (origin/main tip).
PINNED_COMMIT='abcd1234'

echo "WARNING: this DESTROYS the existing upgrade worktree at:"
echo "    $UPGRADE_WORKTREE"
echo "and recreates it on the '$UPGRADE_BRANCH' branch reset to $PINNED_COMMIT,"
echo "discarding all upgrade progress."
echo "To rerun a single step against the current worktree instead, use --only/--from."
read -r -p "Continue? [y/N] " reply
case "$reply" in
    [Yy]*) ;;
    *) echo "Aborted." >&2; exit 1 ;;
esac

echo "==> (Re)creating upgrade worktree at $UPGRADE_WORKTREE on '$UPGRADE_BRANCH' ($PINNED_COMMIT)"
git -C "$FLUGKRAUTER_REPO" worktree remove --force "$UPGRADE_WORKTREE" 2>/dev/null || true
rm -rf "$UPGRADE_WORKTREE"
git -C "$FLUGKRAUTER_REPO" worktree prune
git -C "$FLUGKRAUTER_REPO" worktree add -B "$UPGRADE_BRANCH" "$UPGRADE_WORKTREE" "$PINNED_COMMIT"

echo "==> Carrying over local env files and gitignored test fixtures from the main checkout"
# .env.local is gitignored and holds the cloud credentials, tokens and
# other envs the dev container reads (it mounts the repo at /code). var/ is gitignored too;
for rel in .env.local; do
    src="$FLUGKRAUTER_REPO/$rel"
    if [[ -e "$src" ]]; then
        mkdir -p "$(dirname "$UPGRADE_WORKTREE/$rel")"
        cp -r "$src" "$UPGRADE_WORKTREE/$rel"
        echo "    copied $rel"
    else
        echo "    ($rel not present in main checkout — skipped)"
    fi
done

echo "==> Exporting secrets for the 'ci' service pass-through"
# The docker-compose `ci` service lists these under `environment:` with NO value — Compose then
# passes them through from the HOST env, and an unset host var is injected as EMPTY, overriding
# `env_file`. `ci` never reads .env.local, so export them here from the main checkout's env files
# into the environment the pipeline's `docker compose run --rm ci` inherits. Harmless when the
# pipeline uses `dev` instead.
read_env_var() {
    # $1 = var name; echoes its value from .env then .env.local (later file wins, matching
    # dotenv precedence), surrounding quotes stripped.
    local name="$1" val="" f line
    for f in "$FLUGKRAUTER_REPO/.env" "$FLUGKRAUTER_REPO/.env.local"; do
        [[ -f "$f" ]] || continue
        line="$(grep -E "^${name}=" "$f" | tail -n1 || true)"
        [[ -n "$line" ]] && val="${line#*=}"
    done
    val="${val%\"}"; val="${val#\"}"; val="${val%\'}"; val="${val#\'}"
    printf '%s' "$val"
}
for name in FLUGKRAUTER_ENV_1 FLUGKRAUTER_ENV_2 FLUGKRAUTER_ENV_3 FLUGKRAUTER_ENV_4; do
    value="$(read_env_var "$name")"
    if [[ -n "$value" ]]; then
        export "$name=$value"
        echo "    exported $name"
    else
        echo "    WARNING: $name not found in .env/.env.local — 'ci' functional tests may fail" >&2
    fi
done

echo "==> Exporting COMPOSER_AUTH from gh"
# composer.json declares GitHub `vcs` repositories; without a token composer hits the GitHub API
# anonymously, runs out of its hourly limit mid-run and falls back to an SSH clone the dev
# container has no key for (rector-fix was skipped that way). DockerComposeRuntime forwards
# COMPOSER_AUTH into the keepalive container by name, so the token stays out of the logs.
if gh_token="$(gh auth token 2>/dev/null)" && [[ -n "$gh_token" ]]; then
    export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$gh_token\"}}"
    echo "    exported COMPOSER_AUTH"
else
    echo "    WARNING: no gh token (run 'gh auth login') — composer may hit GitHub's anonymous rate limit" >&2
fi

echo "==> Running app:upgrade"
# No host `composer install`: flugkräuter-service is dockerised (and requires ext-pcntl), so the
# pipeline installs deps inside the keepalive dev container for the container's PHP.
cd "$APP_UPDATER"
php bin/console app:upgrade \
    --path="$UPGRADE_WORKTREE" \
    --target-php-version="$TARGET_PHP_VERSION" \
    --skeleton-path="$SKELETON"
