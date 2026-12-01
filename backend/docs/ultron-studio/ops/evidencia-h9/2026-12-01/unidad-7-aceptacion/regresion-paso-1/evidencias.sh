export LC_ALL=C
lq() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -d ironbody -c "$1" 2>&1 | head -8 ); }
echo "── evidencias de PT-17 (solo lectura, $(date -u '+%H:%M:%S') UTC):"
lq "select '#' || c.id || ' · ' || c.status || ' · mensajes ' || count(m.id) || ' · huella de los mensajes ' || coalesce(md5(string_agg(m.id::text || ':' || m.direction || ':' || md5(coalesce(m.body, '')), ',' order by m.id)), '-') from marketing_conversations c left join marketing_messages m on m.conversation_id = c.id where c.id in (980, 981) group by c.id, c.status order by c.id"
lq "select 'acciones del asesor en #980 y #981: ' || count(*) || ' · huella: ' || coalesce(md5(string_agg(id::text || ':' || md5(coalesce(metadata::text, '')), ',' order by id)), '-') from marketing_ai_actions where conversation_id in (980, 981)"
