#!/usr/bin/env bash
set -euo pipefail
umask 077

if [[ "${APP_ENV:-}" != testing || "${UNIPASS_DISPOSABLE_MYSQL_REHEARSAL:-}" != 1 || ! "${1:-}" =~ ^[0-9a-f]{12,64}$ || -z "${DB_PASSWORD:-}" ]]; then
  echo 'Use only the disposable Docker MySQL CI service in a Laravel testing environment.' >&2
  exit 2
fi
container=$1
suffix="${RANDOM}_${RANDOM}"
source_db="unipass_rehearsal_src_${suffix}"
restore_db="unipass_rehearsal_dst_${suffix}"
tmp=$(mktemp -d)
export MYSQL_PWD="$DB_PASSWORD"
mysql() { docker exec -i -e MYSQL_PWD "$container" mysql -uroot "$@"; }
source_created=0
restore_created=0
cleanup() {
  set +e
  [[ $source_created == 0 ]] || mysql -e "DROP DATABASE \`$source_db\`"
  [[ $restore_created == 0 ]] || mysql -e "DROP DATABASE \`$restore_db\`"
  rm -rf -- "$tmp"
}
trap cleanup EXIT
mysql -e "CREATE DATABASE \`$source_db\`"
source_created=1
mysql -e "CREATE DATABASE \`$restore_db\`"
restore_created=1
export UNIPASS_DEMO_SEED=true UNIPASS_PAYMENT_MODE=sandbox UNIPASS_SANDBOX_ASYNC_TICKETS=false MAIL_MAILER=array
DB_DATABASE="$source_db" php artisan migrate --seed --force
DB_DATABASE="$source_db" php tests/Acceptance/mysql-backup-restore.php seed "$tmp/fixture-hash"
docker exec -e MYSQL_PWD "$container" mysqldump -uroot --single-transaction --no-tablespaces --set-gtid-purged=OFF --triggers "$source_db" > "$tmp/backup.sql"
test -s "$tmp/backup.sql"
sha256sum "$tmp/backup.sql" > "$tmp/checksum"
sha256sum --check "$tmp/checksum"
started=$SECONDS
mysql "$restore_db" < "$tmp/backup.sql"
DB_DATABASE="$restore_db" php tests/Acceptance/mysql-backup-restore.php verify "$tmp/fixture-hash"
DB_DATABASE="$restore_db" php artisan unipass:ledger-verify --organization=coict
DB_DATABASE="$restore_db" php artisan unipass:payments-verify coict
printf 'Synthetic MySQL restore and verification took %s seconds.\n' "$((SECONDS - started))"
