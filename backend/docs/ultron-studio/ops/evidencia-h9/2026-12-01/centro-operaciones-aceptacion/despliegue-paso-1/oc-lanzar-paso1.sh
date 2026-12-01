#!/bin/bash
# Lanzador del PASO 1 del Centro de Operaciones: en el servidor, como root, DENTRO de tmux. Previo eafe5ab1, nuevo 9b011038.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/oc-paso1/salida.log )
bash /root/deploy-cierre-lote.sh eafe5ab1 9b011038 /root/oc-paso1/lista.txt --migraciones=/root/oc-paso1/migraciones.txt --orden=migracion-primero --rutas=/root/oc-paso1/rutas.txt --programador=/root/oc-paso1/programador.txt --sin-filas=/root/oc-paso1/sin-filas.txt --llamadas=abiertas >> /root/oc-paso1/salida.log 2>&1
echo "CÓDIGO DE SALIDA DEL GUION: $?" >> /root/oc-paso1/salida.log
