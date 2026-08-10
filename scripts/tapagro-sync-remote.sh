#!/usr/bin/env bash
#
# Run tapagro:sync from THIS machine against the PRODUCTION database.
#
# Why this exists: tapagro.az refuses connections from the production server's
# IP range (Hetzner/FI times out at the TCP level on both their hosts, on 80 and
# 443, while a laptop connects fine). So the server can fetch the catalogue only
# through a proxy, and until TAPAGRO_PROXY is set the import has to be driven
# from a machine they do answer.
#
# It opens an SSH tunnel to the server's Postgres, then runs the ordinary
# artisan command with the DB pointed down that tunnel. Same mapping, same
# upserts, same "hide what vanished" logic as the scheduled run: nothing here
# knows it is remote except the database host.
#
# Usage:
#   scripts/tapagro-sync-remote.sh --check          # is tapagro reachable from here?
#   scripts/tapagro-sync-remote.sh --dry-run        # map everything, write nothing
#   scripts/tapagro-sync-remote.sh                  # the real import (~2 min)
#   scripts/tapagro-sync-remote.sh --details --chunk=500
#
# Server connection comes from .env.server (gitignored). Database credentials
# are read from the server's own .env at run time and never stored here.
set -euo pipefail

cd "$(dirname "$0")/.."

[ -f .env.server ] || { echo "Missing .env.server (IP_ADDRESS, PORT, SSH_PATH)."; exit 1; }

envval() { grep -E "^$1=" .env.server | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }

SERVER_IP=$(envval IP_ADDRESS)
SERVER_PORT=$(envval PORT); SERVER_PORT=${SERVER_PORT:-22}
SSH_KEY=$(envval SSH_PATH); SSH_KEY=${SSH_KEY/#\~/$HOME}
SSH_USER=${SSH_USER:-forge}
SITE=${SITE:-/home/forge/fermachi-backend-byzif2pl.on-forge.com}

SSH=(ssh -i "$SSH_KEY" -p "$SERVER_PORT" -o BatchMode=yes -o ConnectTimeout=20 "$SSH_USER@$SERVER_IP")

echo "==> Reading database credentials from the server"
# One SSH round trip; prints KEY=VALUE lines for the five DB_* we need.
CREDS=$("${SSH[@]}" "cd '$SITE' && for k in DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD; do
  v=\$(grep -E \"^\$k=\" .env | head -1 | cut -d= -f2- | sed -e 's/^\\\"//' -e 's/\\\"\$//' -e \"s/^'//\" -e \"s/'\$//\")
  echo \"\$k=\$v\"
done")

get() { printf '%s\n' "$CREDS" | grep -E "^$1=" | head -1 | cut -d= -f2-; }
REMOTE_DB_HOST=$(get DB_HOST); REMOTE_DB_PORT=$(get DB_PORT); REMOTE_DB_PORT=${REMOTE_DB_PORT:-5432}
DB_NAME=$(get DB_DATABASE); DB_USER=$(get DB_USERNAME); DB_PASS=$(get DB_PASSWORD)
[ -n "$DB_NAME" ] || { echo "Could not read DB_DATABASE from the server .env"; exit 1; }
echo "    database '$DB_NAME' as '$DB_USER' (remote $REMOTE_DB_HOST:$REMOTE_DB_PORT)"

# A high local port, so this never collides with a local Postgres on 5432.
LOCAL_PORT=${LOCAL_PORT:-55432}
CONTROL=$(mktemp -u /tmp/tapagro-tunnel-XXXXXX)

cleanup() {
  if [ -S "$CONTROL" ]; then
    ssh -S "$CONTROL" -O exit "$SSH_USER@$SERVER_IP" 2>/dev/null || true
    echo "==> Tunnel closed"
  fi
}
trap cleanup EXIT INT TERM

echo "==> Opening tunnel localhost:$LOCAL_PORT -> $REMOTE_DB_HOST:$REMOTE_DB_PORT"
ssh -i "$SSH_KEY" -p "$SERVER_PORT" -o BatchMode=yes -o ConnectTimeout=20 \
    -o ServerAliveInterval=15 -o ServerAliveCountMax=6 -o ExitOnForwardFailure=yes \
    -M -S "$CONTROL" -fN -L "$LOCAL_PORT:$REMOTE_DB_HOST:$REMOTE_DB_PORT" "$SSH_USER@$SERVER_IP"

# Wait for the forwarded port to actually accept a connection.
for _ in $(seq 1 20); do
  (exec 3<>"/dev/tcp/127.0.0.1/$LOCAL_PORT") 2>/dev/null && { exec 3>&-; break; }
  sleep 0.3
done

echo "==> Running: php artisan tapagro:sync $*"
echo "    (writes go to PRODUCTION)"
# Exported vars win over .env: Dotenv does not overwrite the real environment.
DB_CONNECTION=pgsql \
DB_HOST=127.0.0.1 \
DB_PORT="$LOCAL_PORT" \
DB_DATABASE="$DB_NAME" \
DB_USERNAME="$DB_USER" \
DB_PASSWORD="$DB_PASS" \
php artisan tapagro:sync "$@"

echo "==> Done"
