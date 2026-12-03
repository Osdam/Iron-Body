#!/bin/bash
# Lanzador de el cierre del Centro de Operaciones: en el servidor, como root, DENTRO de tmux. Vía E.1, previo 22f655d, nuevo b00d21d.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/occ/salida.log )
mapfile -t F < /root/occ/lista.txt
bash /root/occ/hotfix-backend.sh 22f655d b00d21d "${F[@]}" >> /root/occ/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: $?" >> /root/occ/salida.log
