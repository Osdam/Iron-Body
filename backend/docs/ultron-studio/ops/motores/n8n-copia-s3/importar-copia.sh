#!/bin/bash
# IMPORTA EN n8n, INACTIVA, UNA COPIA DEL FLUJO S3 CORREGIDO (lead, 29-11-2026), con la autorización del propietario
# «autorizo el arreglo y su cadena» (ensayo dentro de n8n con datos fijados e importación de la copia corregida).
# Derivado de importar-s3-r8.sh. NO publica ni despublica nada y NO toca el flujo publicado: lo fotografía antes y
# después y aborta si algo se mueve. Usa el importador oficial (n8n import:workflow). No imprime parámetros ni credenciales.
#   bash importar-copia.sh <ensayo|publicable> <id> <fichero en /root/n8n-s3-r8> <sha256> "<nombre>" [--solo-comprobar]
#     ensayo      copia SIN nodos HTTP salientes (datos fijos), disponible para el MCP y sin flujo de errores
#     publicable  la copia que se publicará: 11 nodos HTTP, 12 credenciales, fuera del MCP, con su flujo de errores
set -euo pipefail
export LC_ALL=C
cd /tmp
CLASE="${1:?ensayo|publicable}"; ID="${2:?id}"; FICHERO="${3:?fichero}"; SUMA="${4:?sha256}"; NOMBRE="${5:?nombre}"; MODO="${6:-}"
[[ "$ID" =~ ^[A-Za-z0-9]{16}$ ]] || { echo "id no válido"; exit 2; }
VIVO=PT17C9S3R833ad2c
VIVO_ACTIVA=96b9d9e1-0f48-479b-9bd4-5ed5ff0c9823
PROYECTO=TEt5qxIcC0S7DedW
D=/root/n8n-s3-r8
F="$D/$FICHERO"
aborta() { echo "ABORTA (no se ha importado nada): $*"; exit 1; }
q() { docker exec -e PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=15000' n8n-postgres-1 psql -U n8n -d n8n -X -Atq -F ' | ' -v ON_ERROR_STOP=1 -c "$1"; }
foto() { q "select active, \"versionId\", coalesce(\"activeVersionId\",'(sin publicar)'), \"updatedAt\", json_array_length(nodes), md5(nodes::text), md5(connections::text), md5(settings::text) from workflow_entity where id='$1'"; }
COMPRUEBA='let s = ""; process.stdin.on("data", d => { s += d; }).on("end", () => {
  let f; try { f = JSON.parse(s); } catch (e) { console.log("MAL json"); return; }
  const [clase, id, nombre] = process.argv.slice(1);
  const mal = [];
  if (f.id !== id) mal.push("id");
  if (f.active !== false) mal.push("active");
  if (f.name !== nombre) mal.push("name");
  if (typeof f.versionId !== "string" || !/^[0-9a-f-]{36}$/.test(f.versionId)) mal.push("versionId");
  if ("_generado" in f || "pinData" in f) mal.push("campos de más");
  if ((f.nodes || []).length !== 53 || new Set(f.nodes.map(x => x.name)).size !== 53) mal.push("nodos");
  const cred = f.nodes.filter(x => x.credentials).length, http = f.nodes.filter(x => x.type.endsWith(".httpRequest")).length;
  const wh = f.nodes.filter(x => x.type.endsWith(".webhook")).map(x => x.parameters.httpMethod + " " + x.parameters.path).join(",");
  if (wh !== "POST iron-body-ultron") mal.push("webhook");
  const s2 = f.settings || {};
  if (clase === "ensayo") {
    if (cred !== 1 || http !== 0) mal.push("la copia de ensayo lleva nodos que pueden llamar fuera (" + cred + " credenciales, " + http + " HTTP)");
    if (s2.availableInMCP !== true || "errorWorkflow" in s2) mal.push("ajustes");
  } else {
    if (cred !== 12 || http !== 11) mal.push("credenciales o nodos HTTP (" + cred + ", " + http + ")");
    const refs = [...new Set(f.nodes.flatMap(x => Object.values(x.credentials || {}).map(c => c.id)))].sort().join(",");
    if (refs !== "Fca1nnwqtiIQuLr4,ImN3J481BGS69993,oX9RM8IowbbDrYb2") mal.push("referencias de credenciales");
    if (s2.availableInMCP !== false || s2.errorWorkflow !== "DaJ0v1QWTASuxmWH") mal.push("ajustes");
  }
  console.log(mal.length ? "MAL " + mal.join(", ") : "OK " + cred + " " + http);
});'

echo "── $(date -u '+%Y-%m-%d %H:%M:%S') UTC · n8n $(docker exec n8n-n8n-1 n8n --version 2>/dev/null | tail -1) · copia de clase «$CLASE»"
[ -s "$F" ] || aborta "falta $F"
[ "$(stat -c '%U %a' "$F")" = "root 600" ] || aborta "$F no es de root en 600"
[ "$(sha256sum "$F" | cut -c1-64)" = "$SUMA" ] || aborta "la suma de $F no es la preparada"
R=$(docker exec -i n8n-n8n-1 node -e "$COMPRUEBA" "$CLASE" "$ID" "$NOMBRE" < "$F")
case "$R" in "OK "*) ;; *) aborta "el fichero no es el preparado: $R" ;; esac
CRED_ESPERADAS=$(echo "$R" | cut -d' ' -f2)
echo "0. fichero de $ID: OK (suma, id, nombre, inactivo, 53 nodos, $CRED_ESPERADAS con credencial, $(echo "$R" | cut -d' ' -f3) HTTP salientes, webhook y ajustes de su clase)"
ANTES_VIVO=$(foto "$VIVO")
case "$ANTES_VIVO" in "t | "*"| $VIVO_ACTIVA |"*) ;; *) aborta "el flujo publicado no está como se espera: $ANTES_VIVO" ;; esac
WH_ANTES=$(q "select method||' '||\"webhookPath\"||' '||\"workflowId\" from webhook_entity where \"webhookPath\"='iron-body-ultron'")
[ "$WH_ANTES" = "POST iron-body-ultron $VIVO" ] || aborta "el webhook vivo no es el esperado: $WH_ANTES"
echo "   flujo publicado ($VIVO): versión activa $VIVO_ACTIVA · webhook vivo: $WH_ANTES"
EX=$(q "select count(*) from workflow_entity where id='$ID'")
if [ "$EX" != 0 ]; then
  [ "$(q "select active::text || ' ' || coalesce(\"activeVersionId\",'-') from workflow_entity where id='$ID'")" = "false -" ] || aborta "$ID ya existe y está publicado: no se reimporta encima"
  echo "   $ID ya existe, inactivo: se reimporta encima"
else
  echo "   $ID no existe todavía"
fi
if [ "$MODO" = "--solo-comprobar" ]; then echo "SOLO COMPROBADO: nada importado"; exit 0; fi

MAL=0
docker cp "$F" "n8n-n8n-1:/tmp/$FICHERO"
docker exec -u root n8n-n8n-1 chown node:node "/tmp/$FICHERO"
set +e
SALIDA=$(docker exec n8n-n8n-1 n8n import:workflow --input="/tmp/$FICHERO" --projectId="$PROYECTO" 2>&1)
RC=$?
set -e
docker exec -u root n8n-n8n-1 rm -f "/tmp/$FICHERO"
echo "1. importador de $ID (código $RC): $(printf '%s' "$SALIDA" | tail -2 | tr '\n' ' ' | cut -c1-240)"
[ "$RC" = 0 ] || { echo "   ✗ IMPORTACIÓN FALLIDA (el flujo publicado no se toca en ningún caso)"; MAL=$((MAL + 1)); }

DESPUES_VIVO=$(foto "$VIVO")
WH_DESPUES=$(q "select method||' '||\"webhookPath\"||' '||\"workflowId\" from webhook_entity where \"webhookPath\"='iron-body-ultron'")
if [ "$ANTES_VIVO" = "$DESPUES_VIVO" ]; then echo "2. flujo publicado INTACTO (misma versión activa, borrador, nodos, conexiones y ajustes)"; else echo "2. ✗ EL FLUJO PUBLICADO CAMBIÓ: antes [$ANTES_VIVO] después [$DESPUES_VIVO]"; MAL=$((MAL + 1)); fi
if [ "$WH_ANTES" = "$WH_DESPUES" ]; then echo "   webhook vivo intacto: $WH_DESPUES · webhooks con esa ruta: $(q "select count(*) from webhook_entity where \"webhookPath\"='iron-body-ultron'")"; else echo "   ✗ EL WEBHOOK CAMBIÓ: $WH_DESPUES"; MAL=$((MAL + 1)); fi
echo "3. $ID:"
q "select '   ' || id, left(name, 110), 'activo=' || active, 'publicada=' || coalesce(\"activeVersionId\",'(sin publicar)'), 'guardada=' || left(\"versionId\",8), 'nodos=' || json_array_length(nodes), 'archivado=' || \"isArchived\" from workflow_entity where id='$ID'"
[ "$(q "select name from workflow_entity where id='$ID'")" = "$NOMBRE" ] || { echo "   ✗ el nombre no es el preparado"; MAL=$((MAL + 1)); }
[ "$(q "select active from workflow_entity where id='$ID'")" = f ] || { echo "   ✗ NO está inactivo"; MAL=$((MAL + 1)); }
[ "$(q "select coalesce(\"activeVersionId\",'-') from workflow_entity where id='$ID'")" = - ] || { echo "   ✗ tiene versión publicada"; MAL=$((MAL + 1)); }
[ "$(q "select json_array_length(nodes) from workflow_entity where id='$ID'")" = 53 ] || { echo "   ✗ no tiene 53 nodos"; MAL=$((MAL + 1)); }
CRED=$(q "select count(*) from (select json_array_elements(nodes) as nodo from workflow_entity where id='$ID') n where n.nodo->'credentials' is not null")
[ "$CRED" = "$CRED_ESPERADAS" ] && echo "   credenciales por nodo: $CRED" || { echo "   ✗ credenciales por nodo: $CRED (esperadas $CRED_ESPERADAS)"; MAL=$((MAL + 1)); }
echo "   disponible en MCP: $(q "select settings::json->>'availableInMCP' from workflow_entity where id='$ID'") · proyecto: $(q "select sw.\"projectId\" || ' ' || sw.role from shared_workflow sw where sw.\"workflowId\"='$ID'") · historial: $(q "select count(*) from workflow_history where \"workflowId\"='$ID'") · webhooks a su nombre: $(q "select count(*) from webhook_entity where \"workflowId\"='$ID'")"
[ "$(q "select count(*) from webhook_entity where \"workflowId\"='$ID'")" = 0 ] || { echo "   ✗ tiene un webhook registrado"; MAL=$((MAL + 1)); }
( umask 077; q "select json_build_object('id', id, 'name', name, 'active', active, 'nodes', nodes, 'connections', connections, 'settings', settings, 'versionId', \"versionId\") from workflow_entity where id='$ID'" > "$D/exportado-$ID.json" )
echo "   exportado tal como quedó: $D/exportado-$ID.json ($(stat -c '%s' "$D/exportado-$ID.json") bytes)"
if [ "$MAL" = 0 ]; then echo "COPIA IMPORTADA, INACTIVA Y COMPROBADA"; else echo "IMPORTACIÓN CON $MAL PROBLEMAS: no seguir hasta aclararlos"; exit 1; fi
