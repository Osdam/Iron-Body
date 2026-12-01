#!/bin/bash
# Lanzador de IM-OC-1: en el servidor, como root, DENTRO de tmux. Vía E.1, previo 290d500, nuevo 4be7838.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/imoc1/salida.log )
mapfile -t F < /root/imoc1/lista.txt
bash /root/imoc1/hotfix-backend.sh 290d500 4be7838 "${F[@]}" >> /root/imoc1/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: $?" >> /root/imoc1/salida.log
