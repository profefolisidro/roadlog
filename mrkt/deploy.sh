#!/usr/bin/env bash
# Despliega el Roadlog PHP (español + preciosGNC) en mrkt.alwaysdata.net.
# La app va a la raíz del sitio (~/www) y los datos quedan en ~/roadlog-datos
# (fuera de la web). NO toca ~/www/preciosgnc/.
#
# Uso: ./mrkt/deploy.sh      (requiere el alias SSH `mrkt`)
set -euo pipefail
cd "$(dirname "$0")"

echo "== 1/3 app -> mrkt:www/"
rsync -avz --exclude 'router.php' app/ mrkt:www/

echo "== 2/3 directorio de datos"
ssh mrkt 'mkdir -p ~/roadlog-datos && chmod 700 ~/roadlog-datos && ls -ld ~/roadlog-datos'

echo "== 3/3 comprobación rápida"
curl -s -m 20 https://mrkt.alwaysdata.net/api/version; echo
curl -s -m 20 https://mrkt.alwaysdata.net/api/auth/config; echo
curl -s -m 20 -o /dev/null -w "index -> %{http_code}\n" https://mrkt.alwaysdata.net/
echo "OK"
