#!/usr/bin/env bash
set -euo pipefail
[ $# -eq 1 ] || { echo "Usage: $0 backup.sql.gz"; exit 2; }
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
set -a; source "$ROOT/.env"; set +a
MYSQL_PWD="$DB_PASSWORD" gunzip -c "$1" | mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" "$DB_NAME"
