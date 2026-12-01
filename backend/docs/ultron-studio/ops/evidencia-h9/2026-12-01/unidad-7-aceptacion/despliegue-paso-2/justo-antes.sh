#!/bin/bash
# Unidad 7, PASO 2: JUSTO ANTES de lanzar u7-desplegar.sh (NB-6 y condiciones 5 y 6). SOLO LECTURA.
# Freno de voz ECHADO, 0 llamadas vivas, cola voice vacía, la conversación de prueba #991 en silencio, ningún despliegue
# ni sesión de tmux en el servidor, producción en N1, main en N2 y las previas recientes. Un rojo = NO se lanza.
export LC_ALL=C
source ~/Documents/Dev/IRON_BODY/_checkpoints/entrega-20261129/unidad-7/cierre/despliegue-paso-2/entorno.sh
C=~/Documents/Dev/IRON_BODY/_checkpoints/entrega-20261129/unidad-7/cierre
O=(-o BatchMode=yes -o ConnectTimeout=20)
limpia() { grep -v -E 'perl: warning|LANGUAGE|LC_ALL|LC_CTYPE|LANG =|are supported|Falling back'; }
mal=0
si() { echo "   ✓ $1"; }
no() { echo "   ✗ $1"; mal=1; }
echo "JUSTO ANTES DEL PASO 2 · $(date -u +%H:%M:%S) UTC"
v=$(ssh "${O[@]}" ironbody-vps 'cd /var/www/api/backend && sudo -u www-data php' < "$C/despliegue-paso-1/u7-previa.php" 2>&1 | limpia)
echo "$v" | grep -E 'freno de voz|voz: llamadas|llaves de llamadas|internal-marketing-ai-check registrado|marketing_ai_check en la caché' | sed 's/^/   /'
echo "$v" | grep -q '^freno de voz: ECHADO' && si "freno de voz ECHADO" || no "el freno de voz NO está echado"
echo "$v" | grep -q 'voz: llamadas vivas 0 ' && si "0 llamadas vivas" || no "hay llamadas vivas (o no se pudo leer)"
echo "$v" | grep -q 'trabajos en la cola voice: 0$' && si "cola voice vacía" || no "hay trabajos en la cola voice"
echo "$v" | grep -q 'llaves de llamadas y envíos: CALLS true · SENDS false' && si "llaves: CALLS true · SENDS false (las declaradas)" || no "las llaves no son las declaradas"
s=$(ssh "${O[@]}" ironbody-vps 'export LC_ALL=C; cd /tmp && sudo -u postgres env PGOPTIONS="-c default_transaction_read_only=on -c statement_timeout=20000" psql -X -Atq -d ironbody -f -' < "$C/despliegue-paso-2/silencio-991.sql" 2>&1 | limpia)
echo "$s" | sed 's/^/   /'
echo "$s" | grep -q 'mensajes desde las 02:58: 0$' && si "#991 en silencio (ningún mensaje desde el turno 3)" || no "#991 tiene mensajes nuevos: confirmar con el propietario antes de lanzar"
echo "$s" | grep -q 'acciones de ULTRON de #991 desde las 02:58: 0$' && si "ningún turno de ULTRON en curso en #991" || no "hay acciones de ULTRON nuevas en #991"
t=$(ssh "${O[@]}" ironbody-vps 'export LC_ALL=C; echo "tmux=$(tmux ls 2>/dev/null | wc -l) despliegues=$(pgrep -af "deploy-cierre-lote|hotfix-backend|artisan migrate|composer (install|update)" | grep -v pgrep | wc -l) sirve=$(git -C /var/www/api rev-parse HEAD) workers=$(supervisorctl status | grep -c RUNNING)"' 2>&1 | limpia)
echo "   servidor: $t"
echo "$t" | grep -q 'tmux=0 despliegues=0 ' && si "ningún despliegue ni sesión de tmux en marcha" || no "hay un despliegue o una sesión de tmux en el servidor"
echo "$t" | grep -q "sirve=$U7_N1 " && si "producción sirve N1 ($(echo "$U7_N1" | cut -c1-8))" || no "producción no sirve N1"
echo "$t" | grep -q 'workers=14$' && si "14 workers RUNNING" || no "los workers no están 14 de 14"
m=$(git -C "$U7_REPO" ls-remote origin refs/heads/main | cut -c1-40)
[ "$m" = "$U7_N2" ] && si "main remoto = N2 ($(echo "$U7_N2" | cut -c1-8))" || no "main remoto es $m, no N2"
if [ -s "$U7_TMP/u7-previas.ok" ]; then
  h=$(sed -n 's/.*HORA=\([0-9]*\).*/\1/p' "$U7_TMP/u7-previas.ok"); e=$(( $(date +%s) - ${h:-0} ))
  [ "$e" -le 3300 ] && si "previas en verde hace $e s (máximo 3 600)" || no "las previas tienen $e s: repetirlas"
else
  no "no hay u7-previas.ok"
fi
hm=$(date -u +%H%M)
case "${hm:2:2}" in 0[2-9]|1[0-9]|2[0-3]|3[2-9]|4[0-9]|5[0-3]) si "minuto ${hm:2:2}: dentro de la ventana con margen" ;; *) no "minuto ${hm:2:2}: fuera de ventana o sin margen" ;; esac
[ "$mal" = 0 ] && echo "JUSTO ANTES: EN VERDE → se puede lanzar" || { echo "JUSTO ANTES: HAY ROJOS → NO SE LANZA"; exit 1; }
