#!/bin/bash
# Lanzador del PASO 2 de la unidad 7 (la clave y la ruta de ai/check): se ejecuta en el servidor, como root, DENTRO de
# tmux. Sin migraciones. El previo es N1 (el paso 1, ya desplegado) y el nuevo, N2.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/cierre-pt-15/salida.log )
bash /root/deploy-cierre-lote.sh fb7d5a8d eafe5ab1 /root/cierre-pt-15/lista.txt --config=/root/cierre-pt-15/config.txt --rutas=/root/cierre-pt-15/rutas.txt --sin-filas=/root/cierre-pt-15/sin-filas.txt --llamadas=abiertas >> /root/cierre-pt-15/salida.log 2>&1
echo "CÓDIGO DE SALIDA DEL GUION: $?" >> /root/cierre-pt-15/salida.log
