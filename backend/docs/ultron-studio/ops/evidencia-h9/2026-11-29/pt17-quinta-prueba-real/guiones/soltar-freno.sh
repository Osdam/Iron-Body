#!/bin/bash
# SUELTA EL FRENO DE ULTRON (la parada abierta de `ultron_aborts`) con el mando existente `ultron:abort --release`,
# con la firma y la nota que el propietario aprobó expresamente el 29-11-2026:
#   «Autorizo expresamente soltar el freno de seguridad de ULTRON STUDIO, exclusivamente para mi conversación canaria
#    #978. Firma: [firma del propietario]. Apruebo la nota de recuperación propuesta.»
# Se ejecuta EN EL SERVIDOR (bash -s < soltar-freno.sh). Aborta sin tocar nada si la parada abierta no es exactamente
# la 3 o si la canaria configurada no es la 978. No borra ni reescribe la parada: el mando solo añade quién, cuándo y por qué.
set -u
export LC_ALL=C
cd /var/www/api/backend || exit 3
q() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -F ' | ' -d ironbody -c "$1" 2>&1 | head -20 ); }
clave() { sudo -u www-data php artisan config:show "$1" --no-ansi 2>/dev/null | grep -F "$1" | sed -E "s/^[[:space:]]*$1[[:space:].]*//" | tr -d '[:space:]'; }
FIRMA='<nombre y apellidos de quien firma>'  # sustituido en la copia del repositorio
NOTA='Turno canario del 29-11 sin respuesta por un defecto del flujo S3 de n8n (la condición «Critic aprueba?» no era evaluable). Corregido en 8af28534 (main 8c56a868), verificado dentro de n8n y publicado como PT17C9S3C1e01463. Conversación #931 cerrada; canaria en la #978.'

echo "── ANTES · $(date -u '+%Y-%m-%d %H:%M:%S') UTC · código $(git -C /var/www/api rev-parse --short=8 HEAD)"
ABIERTAS=$(q "select count(*) from ultron_aborts where released_at is null"); CUAL=$(q "select id from ultron_aborts where released_at is null")
CANARIA=$(clave marketing.ultron.canary_conversation_id); PAGO=$(clave marketing.ultron.payment_canary_conversation_id); ENC=$(clave marketing.ultron.enabled)
H_ANTES=$(q "select md5((to_jsonb(u) - 'released_at' - 'released_by' - 'release_note' - 'updated_at')::text) from ultron_aborts u where id = 3")
H12_ANTES=$(q "select md5(string_agg(md5(u::text), ',' order by id)) from ultron_aborts u where id in (1, 2)")
echo "   paradas abiertas: $ABIERTAS (id $CUAL) · canaria configurada: $CANARIA · canaria de pago: $PAGO · ULTRON: $ENC"
echo "   huella de la parada 3 sin los campos de la liberación: $H_ANTES · huella de las paradas 1 y 2: $H12_ANTES"
[ "$ABIERTAS" = "1" ] && [ "$CUAL" = "3" ] || { echo "ABORTA (no se ha tocado nada): la parada abierta no es exactamente la 3"; exit 1; }
[ "$CANARIA" = "978" ] && [ "$PAGO" = "978" ] || { echo "ABORTA (no se ha tocado nada): la canaria configurada no es la 978"; exit 1; }

echo "── SOLTAR · $(date -u '+%Y-%m-%d %H:%M:%S') UTC"
sudo -u www-data php artisan ultron:abort --release --by="$FIRMA" --note="$NOTA"; RC=$?
echo "   código del mando: $RC"

echo "── DESPUÉS · $(date -u '+%Y-%m-%d %H:%M:%S') UTC"
sudo -u www-data php artisan ultron:abort; echo "   código del estado: $? (0 = freno suelto)"
echo "   la parada 3 ahora (id | motivo | lo accionó | puesta | soltada | la soltó):"
q "select id, reason, engaged_by, to_char(engaged_at, 'MM-DD HH24:MI:SS'), to_char(released_at, 'MM-DD HH24:MI:SS'), released_by from ultron_aborts where id = 3" | sed 's/^/      /'
echo "   nota registrada: $(q "select release_note from ultron_aborts where id = 3")"
echo "   evidencia que conserva: $(q "select evidence::text from ultron_aborts where id = 3")"
H_DESP=$(q "select md5((to_jsonb(u) - 'released_at' - 'released_by' - 'release_note' - 'updated_at')::text) from ultron_aborts u where id = 3")
H12_DESP=$(q "select md5(string_agg(md5(u::text), ',' order by id)) from ultron_aborts u where id in (1, 2)")
echo "   la parada 3 conserva motivo, hora, quién la accionó y evidencia: $([ "$H_ANTES" = "$H_DESP" ] && echo sí || echo NO) · paradas 1 y 2 sin cambios: $([ "$H12_ANTES" = "$H12_DESP" ] && echo sí || echo NO) · paradas en total: $(q "select count(*) from ultron_aborts") · abiertas: $(q "select count(*) from ultron_aborts where released_at is null")"
echo "   la nota registrada es la aprobada: $([ "$(q "select release_note from ultron_aborts where id = 3")" = "$NOTA" ] && echo sí || echo NO) · la firma es la aprobada: $([ "$(q "select released_by from ultron_aborts where id = 3")" = "$FIRMA" ] && echo sí || echo NO)"
exit "$RC"
