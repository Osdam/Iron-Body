#!/bin/bash
# Lanzador del PASO 2 del Centro de Operaciones: en el servidor, como root, DENTRO de tmux. Vía E.1, previo 9b01103, nuevo 290d500.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/oc-paso2/salida.log )
mapfile -t F < /root/oc-paso2/lista.txt
bash /root/oc-paso2/hotfix-backend.sh 9b01103 290d500 "${F[@]}" >> /root/oc-paso2/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: $?" >> /root/oc-paso2/salida.log
