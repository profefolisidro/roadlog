#!/usr/bin/env bash
# Despliega el Roadlog PHP (español + preciosGNC) en mrkt.alwaysdata.net.
# La app va en ~/www/roadlog (https://mrkt.alwaysdata.net/roadlog/) y los datos
# quedan en ~/roadlog-datos (fuera de la web). NO toca ~/www/preciosgnc/ ni la raíz.
#
# Uso: ./mrkt/deploy.sh      (requiere el alias SSH `mrkt`)
set -euo pipefail
cd "$(dirname "$0")"

echo "== 1/3 app -> mrkt:www/roadlog/"
ssh mrkt 'mkdir -p ~/www/roadlog'
rsync -avz --exclude 'router.php' app/ mrkt:www/roadlog/

echo "== 2/3 directorio de datos"
ssh mrkt 'mkdir -p ~/roadlog-datos && chmod 700 ~/roadlog-datos && ls -ld ~/roadlog-datos'

echo "== 3/3 comprobación rápida"
curl -s -m 20 https://mrkt.alwaysdata.net/roadlog/api/version; echo
curl -s -m 20 https://mrkt.alwaysdata.net/roadlog/api/auth/config; echo
curl -s -m 20 -o /dev/null -w "roadlog -> %{http_code}\n" https://mrkt.alwaysdata.net/roadlog/
echo "OK"
