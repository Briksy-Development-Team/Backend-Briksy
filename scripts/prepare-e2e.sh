#!/usr/bin/env bash
set -euo pipefail

e2e_db_path="${E2E_DB_PATH:-$PWD/storage/e2e.sqlite}"
case "$e2e_db_path" in
  *e2e*.sqlite) ;;
  *) echo "Refusing: E2E_DB_PATH must contain 'e2e' and end in .sqlite" >&2; exit 1 ;;
esac
mkdir -p "$(dirname "$e2e_db_path")"
touch "$e2e_db_path"
E2E_TEST_PASSWORD="${E2E_TEST_PASSWORD:?Set E2E_TEST_PASSWORD in the shell; never commit it}" \
APP_ENV=e2e DB_CONNECTION=sqlite DB_DATABASE="$e2e_db_path" MAIL_MAILER=array QUEUE_CONNECTION=sync \
  php artisan migrate:fresh --database=sqlite --seed --seeder=BriksyE2ETestSeeder --force
echo "E2E fixtures ready: $e2e_db_path"
echo "Fixture manifest: storage/app/e2e/fixtures.json"
