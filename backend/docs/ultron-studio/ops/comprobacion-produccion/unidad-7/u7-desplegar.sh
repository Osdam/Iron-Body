#!/bin/bash
# Despliegue del PASO 2 de la UNIDAD 7 (PT-15, condición 2: ai/check en su propio cubo). Lead, 23-11-2026; en DOS PASOS
# desde el 30-11-2026 (devops). Solo backend, sin migraciones: la clave (config/automation.php) y la ruta
# (routes/marketing.php). El limitador (AppServiceProvider) lo desplegó ya el paso 1 (N1, por hotfix-backend.sh).
# NO SE EJECUTA sin las DOS condiciones: la aceptación de PT-17 (aceptado y cerrado por el propietario el 29-11-2026:
# compilador 9, revisión .8) y la autorización del propietario para el PASO 2, dada en la conversación, que cubra
# también que este lanzador sustituye /root/deploy-cierre-lote.sh aunque luego no se despliegue (condición 1 de
# seguridad). Por eso exige las dos variables: PT17_ACEPTADA=si y AUTORIZADO_U7_PASO_2=si.
# Antes, en este orden: u7-previas.sh en verde (deja u7-previas.ok, que aquí se exige: el mismo N1, el mismo N2, la misma
# lista y de menos de 60 minutos), u7-fase.sh antes y git push origin <N2>:main (avance rápido, en su propia orden).
# Antes de subir NADA: la línea EXACTA de sin-filas.txt (NB-1) y la lista y las declaraciones byte a byte las de N1..N2
# y N2 (otra vez con u7-declaraciones.sh). Después sube el guion de N2 (conserva el anterior al lado), la lista, las
# declaraciones y el lanzador a /root/cierre-pt-15 (600), compara las huellas, ejecuta --solo-comprobar y, SOLO si sale 0
# y el reloj está fuera de las ventanas, lo lanza dentro de tmux y espera. Al terminar, la sonda de ai/check por nginx y
# FPM (NB-3): 422 con el tope 60.
# Las llamadas están ABIERTAS en el código desde A1: va con --llamadas=abiertas y --sin-filas (ninguna llamada viva).
# Códigos: los del guion (0 bien · 1 aborta · 3 desvío · 4 vuelta atrás automática · 5 PARAR) · 6 el guion dio 0 y la
# sonda de ai/check no da 422 con el tope 60 tras tres intentos (LEEME, «Si sale 6») · 1 o 2 si no llega a lanzar.
set -u
export LC_ALL=C
[ "${PT17_ACEPTADA:-}" = "si" ] || { echo "falta PT17_ACEPTADA=si (PT-17 aceptado y cerrado por el propietario: compilador 9, revisión .8): no se hace nada"; exit 2; }
[ "${AUTORIZADO_U7_PASO_2:-}" = "si" ] || { echo "falta AUTORIZADO_U7_PASO_2=si (la autorización del propietario para el paso 2 de la unidad 7, que cubre sustituir /root/deploy-cierre-lote.sh): no se hace nada"; exit 2; }
S=${U7_TMP:?pon U7_TMP con la MISMA carpeta temporal que usaron las previas}
L=${U7_REPO:?pon U7_REPO con el clon que tiene N1 y N2}
N1F=$(git -C "$L" rev-parse -q --verify "${U7_N1:?pon U7_N1 con el MISMO N1 de las previas}^{commit}") || { echo "U7_N1 no es un commit de $L"; exit 2; }
N2F=$(git -C "$L" rev-parse -q --verify "${U7_N2:?pon U7_N2 con el MISMO N2 de las previas}^{commit}") || { echo "U7_N2 no es un commit de $L"; exit 2; }
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
P=$(git -C "$L" rev-parse --short=8 "$N1F")
N=$(git -C "$L" rev-parse --short=8 "$N2F")
AQUI=$(cd "$(dirname "$0")" && pwd -P)
HUELLA_GUION=7a2fc9e3b1c6a497cf22eb93332f7abbdad54fdde8e3d53558da7801368545b0   # la misma de u7-previas.sh y u7-declaraciones.sh
LINEA_VOZ='voice_calls status requested,ambiguous,dialing,active'                # NB-1: la misma de u7-declaraciones.sh
G=backend/docs/ultron-studio/ops/deploy-cierre-lote.sh
util() { tr -d '\r' | sed -e '/^[[:space:]]*#/d' -e 's/[[:space:]]*$//' -e '/^$/d'; }   # = decl() del guion

# Las previas de ESTE N1 y ESTE N2, en verde y recientes (condición 4 de seguridad).
[ -s "$S/u7-previas.ok" ] || { echo "falta $S/u7-previas.ok: u7-previas.sh no ha salido en verde con este U7_TMP: no se hace nada"; exit 1; }
read -r ok1 ok2 ok3 ok4 < "$S/u7-previas.ok"
{ [ "$ok1" = "N1=$N1F" ] && [ "$ok2" = "N2=$N2F" ]; } || { echo "u7-previas.ok es de otro N1 o de otro N2: repetir u7-previas.sh con estos: no se hace nada"; exit 1; }
[ "$ok3" = "LISTA=$(shasum -a 256 "$S/u7-lista.txt" | cut -c1-64)" ] || { echo "la lista de $S cambió desde las previas: no se hace nada"; exit 1; }
t=${ok4#HORA=}; case "$t" in ''|*[!0-9]*) t=0 ;; esac
[ $(( $(date +%s) - t )) -le 3600 ] || { echo "u7-previas.ok tiene más de 60 minutos: repetir u7-previas.sh justo antes: no se hace nada"; exit 1; }
git -C "$L" fetch -q origin
[ "$(git -C "$L" rev-parse origin/main)" = "$N2F" ] || { echo "origin/main no es N2 ($N): falta el push, en su propia orden"; exit 1; }
# NB-1: antes de subir nada, la línea EXACTA de la declaración de las llamadas vivas, y la lista y las cuatro
# declaraciones byte a byte las que salen ahora de N1..N2 y de N2 (lo que se sube es lo que se revisó).
[ "$(util < "$S/decl-sin-filas.txt")" = "$LINEA_VOZ" ] || { echo "NB-1: las líneas útiles de sin-filas.txt no son exactamente «$LINEA_VOZ» [$(util < "$S/decl-sin-filas.txt" | paste -sd '|' -)]: NO SUBO NADA"; exit 1; }
R="$S/u7-redeclaraciones"; rm -rf "$R"; mkdir -p "$R"
bash "$AQUI/u7-declaraciones.sh" validar "$N1F" "$N2F" "$R" > "$R.txt" 2>&1 || { echo "u7-declaraciones.sh validar no da 0 ahora (ver $R.txt): NO SUBO NADA"; exit 1; }
for f in u7-lista.txt decl-config.txt decl-rutas.txt decl-fuera-de-docs.txt decl-sin-filas.txt; do
  cmp -s "$S/$f" "$R/$f" || { echo "$f de $S no es el que sale ahora de N1..N2 y de N2: NO SUBO NADA"; exit 1; }
done
echo "   ✓ NB-1: sin-filas.txt declara exactamente «$LINEA_VOZ» · la lista y las cuatro declaraciones, byte a byte las de $P..$N y $N"
# Las ventanas que no se pisan: las oleadas de avisos, las pasadas de bienestar y la pasada del monitor del H7 (:00 y :30).
ventana() { # 0 si ahora se puede lanzar; deja HM
  HM=$(date -u +%H%M)
  case "$HM" in 182[5-9]|183*|184*|185[0-2]|185[5-9]|190*|191*|192[0-2]|195[5-9]|200*|201*|202[0-2]|235[5-9]|000[0-5]|115[5-9]|120[0-5]|155[5-9]|160[0-5]) return 1 ;; esac
  case "${HM:2:2}" in 0[2-9]|1[0-9]|2[0-5]|3[2-9]|4[0-9]|5[0-5]) return 0 ;; esac
  return 1
}
D=/root/cierre-pt-15
B="--config=$D/config.txt --rutas=$D/rutas.txt --sin-filas=$D/sin-filas.txt --llamadas=abiertas"
cat > "$S/u7-lanzar.sh" <<LANZ
#!/bin/bash
# Lanzador del PASO 2 de la unidad 7 (la clave y la ruta de ai/check): se ejecuta en el servidor, como root, DENTRO de
# tmux. Sin migraciones. El previo es N1 (el paso 1, ya desplegado) y el nuevo, N2.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > $D/salida.log )
bash /root/deploy-cierre-lote.sh $P $N $D/lista.txt $B >> $D/salida.log 2>&1
echo "CÓDIGO DE SALIDA DEL GUION: \$?" >> $D/salida.log
LANZ
ssh "${O[@]}" ironbody-vps "umask 077; mkdir -p $D" || exit 1
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lista.txt" < "$S/u7-lista.txt"
for f in config.txt rutas.txt fuera-de-docs.txt sin-filas.txt; do ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/$f" < "$S/decl-$f"; done
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lanzar.sh" < "$S/u7-lanzar.sh"
mal=0
for par in "u7-lista.txt:lista.txt" "decl-config.txt:config.txt" "decl-rutas.txt:rutas.txt" "decl-fuera-de-docs.txt:fuera-de-docs.txt" "decl-sin-filas.txt:sin-filas.txt" "u7-lanzar.sh:lanzar.sh"; do
  l=${par%%:*}; r=${par##*:}
  hl=$(shasum -a 256 "$S/$l" | cut -c1-64); hs=$(ssh "${O[@]}" ironbody-vps "sha256sum $D/$r | cut -c1-64")
  [ "$hl" = "$hs" ] && echo "   ✓ $r: ${hl:0:16}… igual en local y en el servidor" || { echo "   ✗ $r NO COINCIDE"; mal=1; }
done
[ "$mal" = "0" ] || { echo "ALGÚN FICHERO NO COINCIDE: NO DESPLIEGO"; exit 1; }

# El guion de despliegue: el DE N2, con su huella. Si el servidor tiene otro, se conserva al lado y se sustituye.
[ "$(git -C "$L" show "$N2F:$G" | shasum -a 256 | cut -c1-64)" = "$HUELLA_GUION" ] || { echo "el guion de $N no tiene la huella esperada (${HUELLA_GUION:0:8}…): NO DESPLIEGO"; exit 1; }
hs=$(ssh "${O[@]}" ironbody-vps "sha256sum /root/deploy-cierre-lote.sh 2>/dev/null | cut -c1-64")
if [ "$hs" != "$HUELLA_GUION" ]; then
  git -C "$L" show "$N2F:$G" | ssh "${O[@]}" ironbody-vps "umask 077; if [ -f /root/deploy-cierre-lote.sh ]; then cp -p /root/deploy-cierre-lote.sh /root/deploy-cierre-lote.sh.anterior-${hs:0:8}; fi; cat > /root/deploy-cierre-lote.sh.nuevo && [ \"\$(sha256sum /root/deploy-cierre-lote.sh.nuevo | cut -c1-64)\" = \"$HUELLA_GUION\" ] && chmod 700 /root/deploy-cierre-lote.sh.nuevo && mv -f /root/deploy-cierre-lote.sh.nuevo /root/deploy-cierre-lote.sh || { rm -f /root/deploy-cierre-lote.sh.nuevo; exit 1; }" || { echo "no se pudo subir el guion: NO DESPLIEGO"; exit 1; }
  echo "   · guion del servidor sustituido por el de $N (el anterior, ${hs:0:8}…, queda en /root/deploy-cierre-lote.sh.anterior-${hs:0:8})"
  hs=$(ssh "${O[@]}" ironbody-vps "sha256sum /root/deploy-cierre-lote.sh | cut -c1-64")
fi
[ "$hs" = "$HUELLA_GUION" ] && echo "   ✓ deploy-cierre-lote.sh: ${hs:0:16}… igual en N2 y en el servidor" || { echo "   ✗ el guion del servidor NO es el de N2: NO DESPLIEGO"; exit 1; }

echo "######## antes: el limitador de ai/check · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php artisan route:list -v --path=internal/marketing/ai/check 2>&1 | grep -E 'ai/check|throttle|automation.internal' | cut -c1-160" | tee "$S/u7-ruta-antes.txt"

echo "######## --solo-comprobar · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /root && bash /root/deploy-cierre-lote.sh $P $N $D/lista.txt $B --solo-comprobar" > "$S/u7-solo-comprobar.txt" 2>&1
rc=$?
tail -16 "$S/u7-solo-comprobar.txt" | cut -c1-230
echo "código de --solo-comprobar: $rc"
[ "$rc" = "0" ] || { echo "LA COMPROBACIÓN PREVIA DEL GUION FALLÓ: NO DESPLIEGO"; exit 1; }

ventana || { echo "FUERA DE VENTANA ($HM UTC: oleada de avisos, pasada de bienestar o a menos de 5 minutos de la pasada del monitor de :00 y :30): NO DESPLIEGO. Repetir de :02 a :25 o de :32 a :55, fuera de las franjas"; exit 1; }
echo "   · desde ahora y hasta que el guion termine: NO escribir a la conversación canaria ni soltar el freno de voz (LEEME, condiciones 5 y 6)"
echo "######## despliegue del paso 2 dentro de tmux (sesión u7p2) · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "tmux new-session -d -s u7p2 'bash $D/lanzar.sh'" || { echo "no se pudo abrir tmux"; exit 1; }
# Hasta 12 minutos: el caso más largo del guion (un worker que tarda: 90 + 300 s, con sus márgenes) cabe.
for i in $(seq 1 90); do
  perl -e 'select(undef,undef,undef,8)'
  fin=$(ssh "${O[@]}" ironbody-vps "grep -c 'CÓDIGO DE SALIDA DEL GUION' $D/salida.log 2>/dev/null")
  [ "${fin:-0}" != "0" ] && break
done
ssh "${O[@]}" ironbody-vps "cat $D/salida.log" > "$S/u7-despliegue.txt" 2>/dev/null
echo "líneas de la salida del guion: $(wc -l < "$S/u7-despliegue.txt" | tr -d ' ') · $(date -u +%H:%M:%S) UTC"
grep -nE "^[0-9MCK]\.|LOTE DESPLEGADO|DESV|VUELTA|ABORTA|ERROR|FALL|respaldo|route:list|schedule:list|banderas|vuelta atrás|CÓDIGO DE SALIDA" "$S/u7-despliegue.txt" | cut -c1-240 | tail -26
echo "######## después: el limitador de ai/check y la cobertura de permisos"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php artisan route:list -v --path=internal/marketing/ai/check 2>&1 | grep -E 'ai/check|throttle|automation.internal' | cut -c1-160; echo \"auth:coverage --unmapped → \$(sudo -u www-data php artisan auth:coverage --unmapped 2>&1 | tail -3 | tr '\n' ' ' | cut -c1-200)\"" | tee "$S/u7-ruta-despues.txt"
c=$(grep 'CÓDIGO DE SALIDA DEL GUION' "$S/u7-despliegue.txt" | grep -oE '[0-9]+$')
# NB-3: lo que el FPM sirve de verdad, por el camino de n8n. Con producción en N2 (0 o 3), 422 con el tope 60; tras una
# vuelta atrás automática (4), 422 con el tope 120 otra vez. Hasta tres intentos a 5 s (OPcache revalida la caché de rutas).
case "${c:-}" in 0|3) tope=60 ;; 4) tope=120 ;; *) tope="" ;; esac
s=0
if [ -n "$tope" ]; then
  echo "######## después: POST ai/check CON el secreto y cuerpo vacío, por nginx y FPM (NB-3): esperado 422 y tope $tope"
  for i in 1 2 3; do
    ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /tmp && sudo -u www-data php -- $tope" < "$AQUI/u7-sonda-ai-check.php" > "$S/u7-sonda-ai-check-despues.txt" 2>&1; s=$?
    cut -c1-220 "$S/u7-sonda-ai-check-despues.txt"
    [ "$s" = 0 ] && break
    [ "$i" = 3 ] || perl -e 'select(undef,undef,undef,5)'
  done
fi
[ "${c:-}" = 0 ] && [ "$s" != 0 ] && { echo "EL GUION DIO 0 Y ai/check NO DA 422 CON EL TOPE 60 POR EL FPM: código 6 (LEEME, «Si sale 6»)"; exit 6; }
exit "${c:-99}"
