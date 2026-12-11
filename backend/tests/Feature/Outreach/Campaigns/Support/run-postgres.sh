#!/usr/bin/env bash
# Isolated local PostgreSQL QA; does not delete previous test banks.
set -euo pipefail
task_backend="$(cd "$(dirname "$0")/../../../../.." && pwd)"
task_run="$(date -u +%Y%m%d_%H%M%S)_$$"
task_output="${CAMPAIGN_SEND_QA_OUTPUT:-$task_backend/storage/test-results/campaign-send-pg-$task_run}"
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
task_cases=("$@")
if [[ ${#task_cases[@]} -eq 0 ]]; then task_cases=(schema acceptance race); fi
for task_case in "${task_cases[@]}"; do
    if [[ "$task_case" != schema && "$task_case" != acceptance && "$task_case" != race ]]; then echo 'Unknown QA case' >&2; exit 2; fi
    export DB_DATABASE="subs_bea_qa_campaign_send_${task_case}_${task_run}"
    createdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" "$DB_DATABASE"
    php tests/Concurrency/CobroDelPiso/guardia.php "$task_backend" "$DB_DATABASE" > "$task_output/$task_case-guard.log"
    if [[ "$task_case" = schema ]]; then
        task_test=tests/Feature/Outreach/Campaigns/CampaignSendPostgresSchemaTest.php
    elif [[ "$task_case" = acceptance ]]; then
        task_test=tests/Feature/Outreach/Campaigns/CampaignSendAuthorizationTest.php
    else
        task_test=tests/Feature/Outreach/Campaigns/CampaignSendPostgresRaceTest.php
        php artisan migrate:fresh --force > "$task_output/race-migrate.log" 2>&1
    fi
    php -d memory_limit=768M vendor/bin/phpunit "$task_test" --log-junit "$task_output/$task_case.xml" > "$task_output/$task_case.log" 2>&1
    tail -n 8 "$task_output/$task_case.log"
done
echo "QA completed: $task_output"
