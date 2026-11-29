#!/bin/bash
# SOLO LECTURA (lead, 29-11-2026): verificación de cada clic del propietario en n8n durante el cambio a la CORRECCIÓN 1.
# VIEJO = la revisión .8 hoy publicada (PT17C9S3R833ad2c, con el defecto) · NUEVO = la corrección 1 (PT17C9S3C1e01463).
#   bash verificar-n8n.sh despublicado     tras «Unpublish» del flujo actual: inactivo, sin versión publicada y SIN webhook
#   bash verificar-n8n.sh publicado        tras «Publish» del flujo de la revisión .8: activo, dueño único del webhook y
#                                          la versión PUBLICADA comparada nodo a nodo con el fichero corregido (e0146356…)
#   bash verificar-n8n.sh vuelta-atras     tras publicar la gemela de RESPALDO: lo mismo, contra el fichero inicial
set -u
FASE="${1:?despublicado|publicado|vuelta-atras}"
P=$(cd "$(dirname "$0")" && pwd -P)
VIEJO=PT17C9S3R833ad2c; NUEVO=PT17C9S3C1e01463; GEMELA=PT17C9S3RB0943da
SSH=(ssh -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=12 ironbody-vps)
limpia() { grep -v -E "perl: warning|LANGUAGE|LC_ALL|LC_CTYPE|LANG =|are supported|Falling back"; }
"${SSH[@]}" 'export LC_ALL=C; nq() { docker exec -e PGOPTIONS="-c default_transaction_read_only=on -c statement_timeout=8000" n8n-postgres-1 psql -U n8n -d n8n -XAtq -F " | " -v ON_ERROR_STOP=1 -c "$1" 2>&1 | head -8; }
echo "── $(date -u "+%H:%M:%S") UTC · $(TZ=America/Bogota date "+%H:%M:%S") en Bogotá · n8n sano: $(curl -s -o /dev/null -m 8 -w "%{http_code}" https://n8n.ironbodyneiva.cloud/healthz)"
nq "select id, left(name, 84), \$\$activo=\$\$ || active, \$\$publicada=\$\$ || coalesce(left(\"activeVersionId\"::text, 8), \$\$-\$\$), \$\$guardada=\$\$ || left(\"versionId\"::text, 8), to_char(\"updatedAt\", \$\$HH24:MI:SS\$\$) from workflow_entity where id in (\$\$PT17C9S3cebafe46\$\$, \$\$PT17C9S3R833ad2c\$\$, \$\$PT17C9S3RB0943da\$\$, \$\$PT17C9S3C1e01463\$\$, \$\$PT17C9S3ENe01463\$\$) order by id" | sed "s/^/   /"
echo "   webhooks de la ruta iron-body-ultron: $(nq "select count(*) from webhook_entity where \"webhookPath\" = \$\$iron-body-ultron\$\$") · dueño: $(nq "select coalesce(string_agg(method || \$\$ → \$\$ || \"workflowId\", \$\$, \$\$), \$\$(ninguno)\$\$) from webhook_entity where \"webhookPath\" = \$\$iron-body-ultron\$\$")"
echo "   ejecuciones en vuelo de los tres flujos: $(nq "select count(*) from execution_entity e where e.\"workflowId\" in (\$\$PT17C9S3cebafe46\$\$, \$\$PT17C9S3R833ad2c\$\$, \$\$PT17C9S3RB0943da\$\$, \$\$PT17C9S3C1e01463\$\$, \$\$PT17C9S3ENe01463\$\$) and (e.status in (\$\$new\$\$, \$\$running\$\$, \$\$waiting\$\$) or e.\"stoppedAt\" is null)") · cola de Laravel: $(cd /tmp && sudo -u postgres env PGOPTIONS="-c default_transaction_read_only=on" psql -X -Atq -d ironbody -c "select coalesce(string_agg(queue || chr(61) || n, chr(32)), \$\$vacía\$\$) from (select queue, count(*) n from jobs group by queue) t" 2>/dev/null) · failed_jobs: $(cd /tmp && sudo -u postgres env PGOPTIONS="-c default_transaction_read_only=on" psql -X -Atq -d ironbody -c "select count(*) from failed_jobs" 2>/dev/null)"' 2>&1 | limpia | tee "$P/n8n-c1-$FASE.txt"
estado() { "${SSH[@]}" "docker exec -e PGOPTIONS='-c default_transaction_read_only=on' n8n-postgres-1 psql -U n8n -d n8n -XAtq -c \"select active::text || '|' || coalesce(\\\"activeVersionId\\\"::text, '-') from workflow_entity where id = '\$1'\"" 2>/dev/null; }
V=$("${SSH[@]}" "docker exec -e PGOPTIONS='-c default_transaction_read_only=on' n8n-postgres-1 psql -U n8n -d n8n -XAtq -c \"select active::text || '|' || coalesce(\\\"activeVersionId\\\"::text, '-') from workflow_entity where id = '$VIEJO'\"" 2>/dev/null)
N=$("${SSH[@]}" "docker exec -e PGOPTIONS='-c default_transaction_read_only=on' n8n-postgres-1 psql -U n8n -d n8n -XAtq -c \"select active::text || '|' || coalesce(\\\"activeVersionId\\\"::text, '-') from workflow_entity where id = '$NUEVO'\"" 2>/dev/null)
G=$("${SSH[@]}" "docker exec -e PGOPTIONS='-c default_transaction_read_only=on' n8n-postgres-1 psql -U n8n -d n8n -XAtq -c \"select active::text || '|' || coalesce(\\\"activeVersionId\\\"::text, '-') from workflow_entity where id = '$GEMELA'\"" 2>/dev/null)
W=$("${SSH[@]}" "docker exec -e PGOPTIONS='-c default_transaction_read_only=on' n8n-postgres-1 psql -U n8n -d n8n -XAtq -c \"select coalesce(string_agg(\\\"workflowId\\\", ','), '-') from webhook_entity where \\\"webhookPath\\\" = 'iron-body-ultron'\"" 2>/dev/null)
case "$FASE" in
  despublicado)
    if [ "$V" = "false|-" ] && [ "$W" = "-" ] && [ "$N" = "false|-" ] && [ "$G" = "false|-" ]; then echo "VERIFICADO: el flujo actual está despublicado, la ruta no tiene webhook y los otros dos siguen inactivos";
    else echo "NO COINCIDE con lo esperado tras despublicar: actual [$V] · nuevo [$N] · gemela [$G] · webhook [$W]"; exit 1; fi ;;
  publicado|vuelta-atras)
    if [ "$FASE" = publicado ]; then ID=$NUEVO; REPO="$P/repo-flujo-s3-r8b.json"; OTRO=$G; else ID=$GEMELA; REPO="$P/repo-flujo-s3-inicial.json"; OTRO=$N; fi
    "${SSH[@]}" "docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=15000' n8n-postgres-1 psql -U n8n -d n8n -XAtq -c \"select json_build_object('active', w.active, 'activeVersionId', w.\\\"activeVersionId\\\", 'draftVersionId', w.\\\"versionId\\\", 'nodes', h.nodes, 'connections', h.connections, 'settings', w.settings) from workflow_entity w join workflow_history h on h.\\\"workflowId\\\" = w.id and h.\\\"versionId\\\" = w.\\\"activeVersionId\\\" where w.id = '$ID'\"" 2>/dev/null > "$P/publicado-$ID.json"
    chmod 600 "$P/publicado-$ID.json"
    python3 -I - "$P/publicado-$ID.json" "$REPO" <<'PY' || exit 1
import hashlib, json, sys
canon = lambda o: hashlib.sha256(json.dumps(o, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
try:
    pub = json.load(open(sys.argv[1], encoding='utf-8'))
except Exception:
    print('NO HAY VERSIÓN PUBLICADA que leer en ese flujo'); sys.exit(1)
rep = json.load(open(sys.argv[2], encoding='utf-8'))
A, B = {n['name']: n for n in pub['nodes']}, {n['name']: n for n in rep['nodes']}
dif = [(k, sorted(x for x in set(A[k]) | set(B[k]) if canon(A[k].get(x)) != canon(B[k].get(x)))) for k in sorted(set(A) & set(B)) if canon(A[k]) != canon(B[k])]
print('   versión PUBLICADA', pub['activeVersionId'][:8], '(borrador', pub['draftVersionId'][:8] + ') frente al fichero del repositorio → nodos', len(pub['nodes']), '· faltan o sobran:', sorted(set(A) ^ set(B)), '· distintos:', len(dif), '· conexiones iguales:', canon(pub['connections']) == canon(rep['connections']), '· ajustes iguales:', canon(pub['settings']) == canon(rep['settings']))
for k, c in dif[:15]: print('      ·', k, '→ difiere en', c)
solo_posicion = all(c == ['position'] for _, c in dif)
if set(A) ^ set(B) or canon(pub['connections']) != canon(rep['connections']) or (dif and not solo_posicion):
    print('   LO PUBLICADO NO ES IDÉNTICO AL FICHERO: hay que mirarlo antes de seguir'); sys.exit(1)
print('   lo publicado es el fichero preparado' + (' (solo cambia la posición de algún nodo en el lienzo)' if dif else ', nodo a nodo'))
PY
    if { [ "$FASE" = publicado ] && [ "${N%%|*}" = true ] && [ "$W" = "$NUEVO" ] && [ "$V" = "false|-" ] && [ "$G" = "false|-" ]; } || { [ "$FASE" = vuelta-atras ] && [ "${G%%|*}" = true ] && [ "$W" = "$GEMELA" ] && [ "$V" = "false|-" ]; }; then echo "VERIFICADO: el flujo publicado es el esperado y es el único dueño del webhook";
    else echo "NO COINCIDE con lo esperado: actual [$V] · nuevo [$N] · gemela [$G] · webhook [$W]"; exit 1; fi ;;
  *) echo "fase desconocida"; exit 2 ;;
esac
