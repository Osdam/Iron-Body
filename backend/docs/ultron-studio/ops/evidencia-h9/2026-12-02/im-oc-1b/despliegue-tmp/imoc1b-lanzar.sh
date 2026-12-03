#!/bin/bash
# Lanzador de IM-OC-1 (b): en el servidor, como root, DENTRO de tmux. Vía E.1, previo fb653e4, nuevo 22f655d.
umask 022
export LC_ALL=C
cd /root || exit 1
( umask 077; : > /root/imoc1b/salida.log )
mapfile -t F < /root/imoc1b/lista.txt
bash /root/imoc1b/hotfix-backend.sh fb653e4 22f655d "${F[@]}" >> /root/imoc1b/salida.log 2>&1
echo "CÓDIGO DE SALIDA DE hotfix-backend.sh: $?" >> /root/imoc1b/salida.log
