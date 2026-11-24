-- SOLO LECTURA. Estado de la base de producción y huellas de lo que la unidad 6 NO debe cambiar: los datos de los
-- planes (sin contar las dos columnas nuevas), los permisos por rol y las cuentas del CRM. Solo recuentos y huellas:
-- ningún nombre, importe por persona ni secreto. Se toma antes y después del despliegue y se comparan.
-- Uso: sudo -u postgres env PGOPTIONS="-c default_transaction_read_only=on" psql -X -Atq -d ironbody -f -
select 'servidor: PostgreSQL ' || current_setting('server_version') || ' · en recuperación: ' || pg_is_in_recovery() || ' · arrancado: ' || to_char(pg_postmaster_start_time() at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS') || ' UTC';
select 'tamaño de la base: ' || pg_size_pretty(pg_database_size('ironbody'));
select 'sesiones: ' || count(*) || ' · activas: ' || count(*) filter (where state = 'active') || ' · en transacción sin actividad: ' || count(*) filter (where state like 'idle in transaction%') || ' · la más antigua así (s): ' || coalesce(max(extract(epoch from now() - xact_start)) filter (where state like 'idle in transaction%'), 0)::int from pg_stat_activity where datname = 'ironbody';
select 'esperas de bloqueo ahora: ' || count(*) from pg_locks where not granted;
select 'bloqueos de escritura sobre plans, admins o voice_calls ahora: ' || count(*) from pg_locks l join pg_class c on c.oid = l.relation where c.relname in ('plans', 'admins', 'voice_calls') and l.mode not in ('AccessShareLock', 'RowShareLock');
select 'bloqueos mortales acumulados: ' || deadlocks || ' · conflictos: ' || conflicts from pg_stat_database where datname = 'ironbody';
select 'dueño de plans: ' || tableowner || ' · dueño de voice_calls: ' || (select tableowner from pg_tables where schemaname = 'public' and tablename = 'voice_calls') from pg_tables where schemaname = 'public' and tablename = 'plans';
select 'filas: plans ' || (select count(*) from plans) || ' · admins ' || (select count(*) from admins) || ' · voice_calls ' || (select count(*) from voice_calls) || ' · role_permissions ' || (select count(*) from role_permissions);
select 'HUELLA de los datos de plans (todas sus columnas menos las dos nuevas): ' || md5(string_agg(md5((to_jsonb(p) - 'commercial_text_by' - 'commercial_sale_by')::text), ',' order by p.id)) from plans p;
select 'HUELLA de las cuentas del CRM (id, rol y estado): ' || md5(string_agg(id || ':' || coalesce(role, '-') || ':' || coalesce(status, '-'), ',' order by id)) from admins;
select 'cuentas del CRM por rol y estado: ' || string_agg(r || '/' || s || '=' || n, ' · ' order by r, s) from (select coalesce(role, '-') as r, coalesce(status, '-') as s, count(*) as n from admins group by 1, 2) x;
select format('select %L || count(*) || '' filas · '' || coalesce(md5(string_agg(md5(to_jsonb(t)::text), '','' order by md5(to_jsonb(t)::text))), ''-'') from public.%I t', 'HUELLA de la tabla ' || table_name || ': ', table_name) from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE' and (table_name like '%permission%' or table_name like '%role%') order by table_name \gexec
select 'migraciones registradas: ' || count(*) || ' · lote máximo: ' || max(batch) from migrations;
