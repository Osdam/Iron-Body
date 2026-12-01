#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): lo que piden los criterios A1–A7 de la prueba real, turno a turno, leído de la fila
# de la acción y del saliente. Se ejecuta EN EL SERVIDOR: ssh ironbody-vps 'bash -s <conversación> "<desde UTC>"' < leer-criterios.sh
# No imprime teléfonos (se enmascara cualquier serie de 10 o más cifras) ni textos de instrucciones.
export LC_ALL=C
CONV="${1:?id de la conversación}"; DESDE="${2:?desde, UTC}"
[[ "$CONV" =~ ^[0-9]+$ ]] || { echo "id no válido"; exit 2; }
[[ "$DESDE" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}\ [0-9]{2}:[0-9]{2}:[0-9]{2}$ ]] || { echo "fecha no válida"; exit 2; }
cd /var/www/api/backend || exit 3
q() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -F ' | ' -d ironbody -c "$1" 2>&1 | head -40 ) | sed -E 's/[0-9]{10,}/…/g'; }
ISO="${DESDE/ /T}"
echo "── $(date -u '+%Y-%m-%d %H:%M:%S') UTC · conversación #$CONV desde $DESDE UTC"
echo "── turnos (entrante | hora | saliente | hora | segundos | caracteres | estado del saliente | intentos del evento | estado del evento)"
q "select i.id, to_char(i.created_at, 'HH24:MI:SS'), coalesce(o.id::text, '-'), coalesce(to_char(o.created_at, 'HH24:MI:SS'), '-'), coalesce(round(extract(epoch from (o.created_at - i.created_at)))::text, '-'), coalesce(char_length(o.body)::text, '-'), coalesce(o.status, '-'), coalesce(e.attempts::text, '-'), coalesce(e.status, '-') from marketing_messages i left join marketing_ai_actions a on a.source_event_id = i.id and a.conversation_id = i.conversation_id left join marketing_messages o on o.id = (a.metadata::jsonb #>> '{outbound,message_id}')::bigint left join marketing_automation_events e on e.message_id = i.id where i.conversation_id = $CONV and i.direction = 'inbound' and i.created_at >= '$DESDE' order by i.id" | sed 's/^/   /'
for A in $(q "select a.id from marketing_ai_actions a where a.conversation_id = $CONV and a.created_at >= '$DESDE' order by a.id"); do
  [[ "$A" =~ ^[0-9]+$ ]] || continue
  echo "── acción $A · $(q "select 'entrante ' || source_event_id || ' · ' || coalesce(action_type, '-') || ' · ' || status || ' · ' || to_char(created_at, 'HH24:MI:SS') from marketing_ai_actions where id = $A")"
  echo "   claves de los metadatos: $(q "select string_agg(k, ',' order by k) from jsonb_object_keys((select metadata::jsonb from marketing_ai_actions where id = $A)) k")"
  for K in studio studio_prompts origin source intent strategy length register regeneration critic plans_overview commercial_catalog commercial_evidence commercial_delivery_context commercial_delivery_receipt fallback recovery price_enriched plans_mentioned risk_flags tools_requested tools_rejected blocked_reason policy; do
    V=$(q "select left((metadata::jsonb -> '$K')::text, 1400) from marketing_ai_actions where id = $A")
    [ -n "$V" ] && echo "   $K: $V"
  done
  echo "   saliente: $(q "select 'id ' || (metadata::jsonb #>> '{outbound,message_id}') || ' · ' || left(((metadata::jsonb -> 'outbound') - 'recipient' - 'phone' - 'to' - 'wa_id')::text, 300) from marketing_ai_actions where id = $A")"
done
echo "── memoria de la conversación (claves con contenido y precios entregados)"
q "select 'claves: ' || coalesce((select string_agg(kv.key, ',' order by kv.key) from jsonb_each(c.memory::jsonb) kv where kv.value not in ('null'::jsonb, '[]'::jsonb, '{}'::jsonb) and kv.key <> 'version'), 'ninguna') || ' · fase ' || coalesce(c.commercial_phase, '-') from marketing_conversations c where c.id = $CONV" | sed 's/^/   /'
q "select 'precios entregados: ' || left(coalesce((memory::jsonb -> 'prices_delivered')::text, '[]'), 400) || ' · planes tratados: ' || left(coalesce((memory::jsonb -> 'plans_discussed')::text, '[]'), 120) || ' · hechos entregados: ' || left(coalesce((memory::jsonb -> 'facts_delivered')::text, '[]'), 300) from marketing_conversations where id = $CONV" | sed 's/^/   /'
echo "── contadores mecánicos del canario desde esa hora (A2)"
sudo -u www-data php artisan ultron:canary-report "$CONV" --since="$ISO" 2>&1 | sed -E 's/[0-9]{10,}/…/g' | head -40 | sed 's/^/   /'
