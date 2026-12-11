#!/usr/bin/env bash
# Local synthetic QA only: new isolated banks, never delete existing banks.
set -euo pipefail
task_backend="$(cd "$(dirname "$0")/../../../../.." && pwd)"
task_run="$(date -u +%Y%m%d_%H%M%S)_$$"
task_output="${R02_QA_OUTPUT:-$task_backend/storage/test-results/r02-pg-$task_run}"
if [[ -f "$task_backend/.env" || -f "$task_backend/bootstrap/cache/config.php" ]]; then
    echo 'QA requires worktree without .env/config cache' >&2
    exit 2
fi
mkdir -p "$task_output"
export APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_USERNAME=ironbody DB_PASSWORD= DB_URL=
export CACHE_STORE=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array SESSION_DRIVER=array
export FACTUS_ENABLED=false LOG_CHANNEL=single PGGSSENCMODE=disable
cd "$task_backend"
for task_case in schema race; do
    export DB_DATABASE="subs_bea_qa_r02_${task_case}_${task_run}"
    createdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" "$DB_DATABASE"
    php tests/Concurrency/CobroDelPiso/guardia.php "$task_backend" "$DB_DATABASE" > "$task_output/$task_case-guard.log"
    if [[ "$task_case" = schema ]]; then
        php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Outreach/Offers/ApprovedOfferPostgresSchemaTest.php --log-junit "$task_output/schema.xml" > "$task_output/schema.log" 2>&1
    else
        php artisan migrate:fresh --force > "$task_output/race-migrate.log" 2>&1
        php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Outreach/Offers/ApprovedOfferPostgresRaceTest.php --log-junit "$task_output/race.xml" > "$task_output/race.log" 2>&1
    fi
    tail -n 8 "$task_output/$task_case.log"
done
echo "QA completed: $task_output"
