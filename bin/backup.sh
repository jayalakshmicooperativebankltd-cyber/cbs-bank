#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
set -a; source "$ROOT/.env"; set +a
OUT="${1:-$ROOT/storage/backup-$(date +%Y%m%d-%H%M%S).sql.gz}"
MYSQL_PWD="$DB_PASSWORD" mysqldump --single-transaction --routines --triggers -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" "$DB_NAME" | gzip -9 > "$OUT"
chmod 600 "$OUT"
echo "$OUT"
