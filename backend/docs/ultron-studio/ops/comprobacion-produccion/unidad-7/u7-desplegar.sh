#!/bin/bash
# Despliegue de la UNIDAD 7 (PT-15 con la Enmienda A4-8; lead, 23-11-2026). Solo backend, sin migraciones.
# NO SE EJECUTA sin las DOS condiciones: la aceptación de PT-17 (el compilador 7 medido en el laboratorio) y la
# autorización del propietario para esta unidad. Por eso exige las dos variables: PT17_ACEPTADA=si y AUTORIZADO_U7=si.
# Antes, en su propia orden: git push origin despliegue/u7-pt15:main (avance rápido), y u7-previas.sh en verde.
# Sube la lista, las declaraciones del commit y el lanzador a /root/cierre-pt-15 (600), comprueba las huellas, ejecuta
# --solo-comprobar y, SOLO si sale 0, lanza el guion revisado dentro de tmux y espera a que termine.
set -u
export LC_ALL=C
[ "${PT17_ACEPTADA:-}" = "si" ] || { echo "falta PT17_ACEPTADA=si (la aceptación del compilador 7): no se hace nada"; exit 2; }
[ "${AUTORIZADO_U7:-}" = "si" ] || { echo "falta AUTORIZADO_U7=si (la autorización del propietario para la unidad 7): no se hace nada"; exit 2; }
S=${U7_TMP:?pon U7_TMP con la MISMA carpeta temporal que usaron las previas}
L=${U7_REPO:-/Users/alejodev/Documents/Dev/IRON_BODY/_worktrees/lote-2/Iron-Body}
O=(-o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=5 -o ServerAliveCountMax=24)
P=1a64ed08
N=$(git -C "$L" rev-parse --short=8 despliegue/u7-pt15)
[ "$(git -C "$L" rev-parse origin/main)" = "$(git -C "$L" rev-parse despliegue/u7-pt15)" ] || { echo "origin/main no es la punta de la unidad 7 ($N): falta el push, en su propia orden"; exit 1; }
D=/root/cierre-pt-15
B="--config=$D/config.txt --rutas=$D/rutas.txt"
cat > "$S/u7-lanzar.sh" <<LANZ
#!/bin/bash
# Lanzador de la unidad 7 (PT-15 + A4-8): se ejecuta en el servidor, como root, DENTRO de tmux. Sin migraciones.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > $D/salida.log )
bash /root/deploy-cierre-lote.sh $P $N $D/lista.txt $B >> $D/salida.log 2>&1
echo "CÓDIGO DE SALIDA DEL GUION: \$?" >> $D/salida.log
LANZ
ssh "${O[@]}" ironbody-vps "umask 077; mkdir -p $D" || exit 1
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lista.txt" < "$S/u7-lista.txt"
for f in config.txt rutas.txt fuera-de-docs.txt; do ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/$f" < "$S/decl-$f"; done
ssh "${O[@]}" ironbody-vps "umask 077; cat > $D/lanzar.sh" < "$S/u7-lanzar.sh"
mal=0
for par in "u7-lista.txt:lista.txt" "decl-config.txt:config.txt" "decl-rutas.txt:rutas.txt" "decl-fuera-de-docs.txt:fuera-de-docs.txt" "u7-lanzar.sh:lanzar.sh"; do
  l=${par%%:*}; r=${par##*:}
  hl=$(shasum -a 256 "$S/$l" | cut -c1-64); hs=$(ssh "${O[@]}" ironbody-vps "sha256sum $D/$r | cut -c1-64")
  [ "$hl" = "$hs" ] && echo "   ✓ $r: ${hl:0:16}… igual en local y en el servidor" || { echo "   ✗ $r NO COINCIDE"; mal=1; }
done
[ "$mal" = "0" ] || { echo "ALGÚN FICHERO NO COINCIDE: NO DESPLIEGO"; exit 1; }

echo "######## antes: el limitador de ai/check · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /var/www/api/backend && sudo -u www-data php artisan route:list -v --path=internal/marketing/ai/check 2>&1 | grep -E 'ai/check|throttle|automation.internal' | cut -c1-160" | tee "$S/u7-ruta-antes.txt"

echo "######## --solo-comprobar · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "export LC_ALL=C; cd /root && bash /root/deploy-cierre-lote.sh $P $N $D/lista.txt $B --solo-comprobar" > "$S/u7-solo-comprobar.txt" 2>&1
rc=$?
tail -16 "$S/u7-solo-comprobar.txt" | cut -c1-230
echo "código de --solo-comprobar: $rc"
[ "$rc" = "0" ] || { echo "LA COMPROBACIÓN PREVIA DEL GUION FALLÓ: NO DESPLIEGO"; exit 1; }

echo "######## despliegue dentro de tmux · $(date -u +%H:%M:%S) UTC"
ssh "${O[@]}" ironbody-vps "tmux new-session -d -s u7 'bash $D/lanzar.sh'" || { echo "no se pudo abrir tmux"; exit 1; }
for i in $(seq 1 58); do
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
exit "${c:-99}"
