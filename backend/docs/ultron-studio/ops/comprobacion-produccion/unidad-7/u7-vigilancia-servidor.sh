#!/usr/bin/env bash
# Se ejecuta EN EL SERVIDOR, como root. SOLO LECTURA. Vigilancia de la unidad 7: tráfico por grupo de rutas desde el
# despliegue, las llamadas internas del asesor (decide, commit y ai/check) con sus 429 aparte, y las respuestas 4xx una
# por una. Sin IP, parámetros ni datos de personas.
# Uso: ssh ironbody-vps 'bash -s "<hora del despliegue, UTC>"' < u7-vigilancia-servidor.sh
export LC_ALL=C
DESDE="${1:?hora del despliegue en UTC}"
A=/var/log/nginx/access.log
D="[$(date -u -d "$DESDE" '+%d/%b/%Y:%H:%M:%S')"
DIA=$(date -u -d "$DESDE" '+%d/%b/%Y')
echo "hora: $(date -u '+%F %T') UTC · en marcha desde $(uptime -s) · workers: $(supervisorctl status | awk '{print $2}' | sort | uniq -c | tr '\n' ' ')· el que menos lleva: $(supervisorctl status | awk '$2 == "RUNNING" {print $NF}' | sort | head -1) · tmux: $(tmux ls 2>/dev/null | wc -l)"
echo "respuestas desde el despliegue, por grupo de rutas:"
awk -v d="$D" '$4 >= d' "$A" | awk '{ g = "otras"; if ($7 ~ /^\/api\/internal\/marketing\/ai\/check/) g = "asesor · ai/check (su cubo propio)"; else if ($7 ~ /^\/api\/internal\/marketing/) g = "asesor · decide, commit y resto"; else if ($7 ~ /^\/api\/internal\/automation/) g = "avisos (internal/automation)"; else if ($7 ~ /^\/api\/webhooks\/meta/) g = "WhatsApp (webhooks/meta)"; else if ($7 ~ /^\/api\/(admin\/)?plans/) g = "planes"; else if ($7 ~ /wompi|payments|\/caja|receivables|invoices|factus/) g = "pagos, caja y facturación"; else if ($7 ~ /otp|\/auth\//) g = "acceso y OTP"; else if ($7 ~ /^\/api\/admin/) g = "CRM (api/admin)"; else if ($7 ~ /^\/api\//) g = "app de socios y resto"; print g " · " substr($9, 1, 1) "xx" }' | sort | uniq -c | awk '{printf "   %s\n", $0}'
echo "respuestas 5xx desde el despliegue: $(awk -v d="$D" '$4 >= d && $9 ~ /^5/' "$A" | wc -l) · 429 en total: $(awk -v d="$D" '$4 >= d && $9 == 429' "$A" | wc -l) · 429 en rutas internas del asesor: $(awk -v d="$D" '$4 >= d && $9 == 429 && $7 ~ /^\/api\/internal\/marketing/' "$A" | wc -l)"
echo "las respuestas 4xx desde el despliegue, una por una (hora, método, ruta sin identificadores, código, cliente):"
awk -v d="$D" '$4 >= d && $9 ~ /^4[0-9][0-9]$/' "$A" | awk '{
  ruta = $7; sub(/\?.*/, "", ruta); gsub(/\/[0-9]+(\/|$)/, "/{n}/", ruta); gsub(/\/[0-9a-f]{8}-[0-9a-f-]{27,}/, "/{uuid}", ruta);
  cliente = ($0 ~ /"curl\//) ? "curl (sonda del lead)" : "otro cliente";
  print "   " substr($4, 14, 8), $6, ruta, $9, "·", cliente
}' | tr -d '"' | sort | head -60
cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -d ironbody -v desde="$DESDE" <<'SQL'
select 'turnos del asesor emitidos desde el despliegue: ' || count(*) || ' · enviados: ' || count(*) filter (where status = 'sent') from marketing_automation_events where created_at >= :'desde';
select 'entregas de Meta desde el despliegue: ' || count(*) || ' · sin procesar: ' || count(*) filter (where status <> 'processed') from meta_webhook_events where created_at >= :'desde';
select 'pagos registrados desde el despliegue: ' || count(*) from payments where created_at >= :'desde';
select 'trabajos en espera: ' || count(*) || ' · fallidos desde el despliegue: ' || (select count(*) from failed_jobs where failed_at >= :'desde') from jobs;
SQL
echo "avisos del registro de la aplicación desde el despliegue (nivel y mensaje, sin datos):"
awk -v d="[$DESDE]" 'substr($0,1,21) >= d' /var/www/api/backend/storage/logs/laravel*.log 2>/dev/null | grep -E "^\[20" | sed -E 's/\{.*//' | cut -c23-120 | sort | uniq -c | sort -rn | head -6 | awk '{printf "   %s\n", $0}'
echo "   (fin)"
