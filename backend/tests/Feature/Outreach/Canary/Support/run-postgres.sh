#!/usr/bin/env bash
# QA únicamente. Crea bancos nuevos con datos sintéticos; no borra bancos.
set -euo pipefail
task_backend="$(cd "$(dirname "$0")/../../../../.." && pwd)"
task_run="$(date -u +%Y%m%d_%H%M%S)_$$"
task_output="${CANARY_QA_OUTPUT:-$task_backend/storage/test-results/canary-pg-$task_run}"
if [[ -f "$task_backend/.env" || -f "$task_backend/bootstrap/cache/config.php" ]]; then
    echo "QA exige worktree sin .env ni configuración cacheada" >&2
    exit 2
fi
mkdir -p "$task_output"
export APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55432 DB_USERNAME=ironbody DB_PASSWORD= DB_URL=
export CACHE_STORE=array QUEUE_CONNECTION=sync BROADCAST_CONNECTION=null MAIL_MAILER=array SESSION_DRIVER=array
export FACTUS_ENABLED=false LOG_CHANNEL=single PGGSSENCMODE=disable
cd "$task_backend"
task_cases=("$@")
if [[ ${#task_cases[@]} = 0 ]]; then task_cases=(schema brake off); fi
for task_case in "${task_cases[@]}"; do
    case "$task_case" in schema|brake|off) ;; *) echo 'Caso QA no permitido' >&2; exit 2;; esac
    export DB_DATABASE="subs_bea_qa_canary_${task_case}_${task_run}"
    createdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" "$DB_DATABASE"
    php tests/Concurrency/CobroDelPiso/guardia.php "$task_backend" "$DB_DATABASE" | tee "$task_output/$task_case-guard.log"
    if [[ "$task_case" = schema ]]; then
        php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Outreach/Canary/CanaryAuthorizationPostgresSchemaTest.php --log-junit "$task_output/schema.xml" > "$task_output/schema.log" 2>&1
        # Los dos casos omitidos por SQLite, sin repetir la batería W9.
        php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Outreach/W9/TemplateMetaChecksSchemaTest.php --filter test_en_postgresql_ --log-junit "$task_output/w9-pg.xml" > "$task_output/w9-pg.log" 2>&1
    else
        php artisan migrate:fresh --force > "$task_output/$task_case-migrate.log" 2>&1
        export CANARY_QA_STOP_PATH="$task_case"
        php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Outreach/Canary/CanaryAuthorizationPostgresRaceTest.php --log-junit "$task_output/$task_case.xml" > "$task_output/$task_case.log" 2>&1
    fi
    tail -n 8 "$task_output/$task_case.log"
done
echo "QA terminado; evidencias: $task_output"
