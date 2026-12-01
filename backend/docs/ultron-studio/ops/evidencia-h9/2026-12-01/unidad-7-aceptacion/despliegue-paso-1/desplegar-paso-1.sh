#!/bin/bash
# PASO 1 de la unidad 7 por la vía E.1 (autorización expresa del propietario, 01-12-2026). Producción aac0871 → main fb7d5a8.
# El guion E.1 es el de main (sin cambios en la unidad); la lista permitida son las 19 rutas del diff aac0871a..fb7d5a8d.
O=~/Documents/Dev/IRON_BODY/_checkpoints/entrega-20261129/unidad-7/cierre/despliegue-paso-1
cd ~/Documents/Dev/IRON_BODY/_worktrees/u7-paso-1 || exit 2
FILES=$(git diff --name-only aac0871a fb7d5a8d | tr '\n' ' ')
[ "$(echo $FILES | wc -w | tr -d ' ')" = 19 ] || { echo "no son 19 rutas"; exit 3; }
{
  echo "inicio: $(date -u '+%Y-%m-%d %H:%M:%S') UTC"
  git show fb7d5a8d:backend/docs/ultron-studio/ops/hotfix-backend.sh | ssh -o BatchMode=yes -o ConnectTimeout=20 ironbody-vps "bash -s -- aac0871 fb7d5a8 $FILES"
  echo "código del guion: $?"
  echo "fin: $(date -u '+%Y-%m-%d %H:%M:%S') UTC"
} 2>&1 | grep -v -E 'perl: warning|LANGUAGE|LC_ALL|LC_CTYPE|LANG =|are supported|Falling back' | tee "$O/1-e1-fb7d5a8.txt"
