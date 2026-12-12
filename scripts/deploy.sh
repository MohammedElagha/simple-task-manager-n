#!/usr/bin/env bash
# Fast deploy: commit -> push -> (wait for CI image) -> ssh -> git pull -> docker compose up.
# Usage: scripts/deploy.sh ["commit message"]   (no message = skip commit, just push + deploy)
# Config: scripts/deploy.env (gitignored) or env vars. See scripts/deploy.env.example.
set -euo pipefail
cd "$(dirname "$0")/.."

[ -f scripts/deploy.env ] && . scripts/deploy.env
: "${DEPLOY_HOST:?Set DEPLOY_HOST in scripts/deploy.env}"
: "${DEPLOY_USER:?Set DEPLOY_USER in scripts/deploy.env}"
DEPLOY_KEY="${DEPLOY_KEY:-}"
REMOTE_DIR="${REMOTE_DIR:-~/stm}"
BRANCH="${BRANCH:-main}"
WAIT_CI="${WAIT_CI:-1}"

say() { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }

# 1. Commit (only if a message was given and there is something to commit)
if [ -n "${1:-}" ]; then
  git add -A
  if git diff --cached --quiet; then say "Nothing to commit"; else say "Commit"; git commit -q -m "$1"; fi
fi
[ -z "$(git status --porcelain)" ] || { echo "Uncommitted changes — pass a commit message."; exit 1; }

# 2. Push
say "Push $BRANCH"
git push origin "HEAD:$BRANCH"

# 3. Wait for CI to build + publish the image (the server pulls it from GHCR)
if [ "$WAIT_CI" = "1" ] && command -v gh >/dev/null; then
  say "Waiting for CI image build"
  sleep 5
  RUN_ID=$(gh run list --workflow deploy.yml --branch "$BRANCH" --commit "$(git rev-parse HEAD)" --limit 1 --json databaseId -q '.[0].databaseId' || true)
  [ -n "$RUN_ID" ] && gh run watch "$RUN_ID" --exit-status >/dev/null || say "CI watch skipped/failed — continuing"
fi

# 4. Server: git pull, refresh compose, pull image, restart, verify
say "Deploy on $DEPLOY_USER@$DEPLOY_HOST"
SSH_OPTS=(-o StrictHostKeyChecking=accept-new -o IdentitiesOnly=yes)
[ -n "$DEPLOY_KEY" ] && SSH_OPTS+=(-i "$DEPLOY_KEY")

ssh "${SSH_OPTS[@]}" "$DEPLOY_USER@$DEPLOY_HOST" REMOTE_DIR="$REMOTE_DIR" BRANCH="$BRANCH" 'bash -s' <<'REMOTE'
set -euo pipefail
cd "${REMOTE_DIR/#\~/$HOME}"
[ -f .env ] || { echo "Missing .env in $PWD — create it from .env.production.example"; exit 1; }

if [ -d .git ]; then
  echo "-- git pull"; git fetch -q origin "$BRANCH" && git reset -q --hard "origin/$BRANCH"
  COMPOSE=docker-compose.ec2.yml
else
  COMPOSE=docker-compose.yml   # placed here by CI; no git checkout on this host
fi

echo "-- pull image + restart ($COMPOSE)"
docker compose -f "$COMPOSE" pull app
docker compose -f "$COMPOSE" up -d --remove-orphans
docker image prune -f >/dev/null

echo "-- waiting for app"
for i in $(seq 1 30); do
  code=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/login || true)
  [ "$code" = "200" ] && { echo "healthy (HTTP 200)"; docker compose -f "$COMPOSE" ps; exit 0; }
  sleep 2
done
echo "App did not become healthy; recent logs:"; docker compose -f "$COMPOSE" logs --tail=40 app; exit 1
REMOTE

say "Deployed ✔"
