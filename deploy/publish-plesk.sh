#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/oqlos.com}"
HTTPDOCS_DIR="${VHOST_ROOT}/httpdocs"
ADMIN_DIR="${VHOST_ROOT}/admin.oqlos.com"
APP_LIB_DIR="${VHOST_ROOT}/oqlos-dsl-app/lib"
PRIVATE_DIR="${VHOST_ROOT}/oqlos-dsl-private"
USER_OWNER="${USER_OWNER:-oqlos.com_xnieydjbaw:psacln}"
VHOST_OWNER="${VHOST_OWNER:-oqlos.com_xnieydjbaw:psaserv}"

RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

echo "=== 1. Ensuring Plesk directories exist ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${HTTPDOCS_DIR}/legal ${ADMIN_DIR} ${PRIVATE_DIR} && chown ${USER_OWNER} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"

echo "=== 2. Syncing DSLLM page & auth libraries -> ${APP_LIB_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"

echo "=== 3. Syncing public front controller, SEO & legal pages -> ${HTTPDOCS_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='legal/' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/site/legal/" "${PLESK_HOST}:${HTTPDOCS_DIR}/legal/"

echo "=== 4. Syncing NL->DSL Admin Studio -> ${ADMIN_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/admin/" "${PLESK_HOST}:${ADMIN_DIR}/"

echo "=== 5. Removing Plesk placeholder index.html & enforcing ownership ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "
  rm -f ${HTTPDOCS_DIR}/index.html ${ADMIN_DIR}/index.html
  chown ${VHOST_OWNER} ${HTTPDOCS_DIR} ${ADMIN_DIR}
  chmod 750 ${HTTPDOCS_DIR} ${ADMIN_DIR}
  chown -R ${USER_OWNER} ${VHOST_ROOT}/oqlos-dsl-app ${HTTPDOCS_DIR}/* ${ADMIN_DIR}/index.php ${ADMIN_DIR}/api.php ${ADMIN_DIR}/auth-callback.php
  find ${VHOST_ROOT}/oqlos-dsl-app ${HTTPDOCS_DIR} ${ADMIN_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/oqlos-dsl-app ${HTTPDOCS_DIR} ${ADMIN_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  PHP_BIN=/opt/plesk/php/8.3/bin/php
  if [ ! -x \"\${PHP_BIN}\" ]; then PHP_BIN=php; fi
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosPageDsl.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosRenderer.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosAuth.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/index.php
  \"\${PHP_BIN}\" -l ${ADMIN_DIR}/index.php
  \"\${PHP_BIN}\" -l ${ADMIN_DIR}/api.php
  \"\${PHP_BIN}\" -l ${ADMIN_DIR}/auth-callback.php
"

echo "=== 6. Verifying DNS & live HTTPS endpoint (oqlos.com) ==="
AUTH_IP="$(dig +short @apollo.ns.cloudflare.com A oqlos.com | head -n 1 || true)"
RESOLVED_IP="$(getent ahostsv4 oqlos.com | awk 'NR==1{print $1}' || true)"
CURL_ARGS=()
if [ "${RESOLVED_IP}" = "217.160.250.222" ]; then
  :
elif [ "${AUTH_IP}" = "217.160.250.222" ]; then
  echo "NOTICE: Authoritative Cloudflare NS points oqlos.com -> 217.160.250.222 (local cache still holds '${RESOLVED_IP:-unresolved}'); verifying via --resolve with strict TLS."
  CURL_ARGS=(--resolve "oqlos.com:443:217.160.250.222")
else
  echo "ERR-DNS-PARKING-002: oqlos.com resolves to '${RESOLVED_IP:-unresolved}' (authoritative: '${AUTH_IP:-unresolved}') instead of Plesk IP 217.160.250.222." >&2
  echo "Update DNS A record for oqlos.com / www.oqlos.com -> 217.160.250.222 and issue Let's Encrypt TLS before live verification." >&2
  exit 2
fi

curl -4 "${CURL_ARGS[@]}" --max-time 10 -sfI https://oqlos.com/ | head -n 6
curl -4 "${CURL_ARGS[@]}" --max-time 10 -sf https://oqlos.com/ | grep -o "<!-- oqlos-dsl [^>]*-->"
curl -4 "${CURL_ARGS[@]}" --max-time 10 -sf https://oqlos.com/?op=healthz
echo ""
curl -4 "${CURL_ARGS[@]}" --max-time 10 -sf https://oqlos.com/?op=config | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['schema'] in ('dsllm.oqlos-page/1','dsllm.oqlos-page/2'); print('config rev:', d['revision'], d['schema'])"
curl -4 "${CURL_ARGS[@]}" --max-time 10 -sf https://oqlos.com/?op=openapi | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0'; print('openapi:', d['openapi'])"
for legal in privacy terms sla dpa; do
  code="$(curl -4 "${CURL_ARGS[@]}" --max-time 10 -so /dev/null -w '%{http_code}' "https://oqlos.com/legal/${legal}.html")"
  test "${code}" = "200"
  echo "legal/${legal}.html -> HTTP ${code}"
done
for seo in robots.txt sitemap.xml; do
  code="$(curl -4 "${CURL_ARGS[@]}" --max-time 10 -so /dev/null -w '%{http_code}' "https://oqlos.com/${seo}")"
  test "${code}" = "200"
  echo "${seo} -> HTTP ${code}"
done

ADMIN_AUTH_IP="$(dig +short @apollo.ns.cloudflare.com A admin.oqlos.com | tail -n 1 || true)"
if [ "${ADMIN_AUTH_IP}" = "217.160.250.222" ]; then
  if curl -4 --resolve "admin.oqlos.com:443:217.160.250.222" --max-time 10 -sf https://admin.oqlos.com/api.php?op=healthz >/dev/null 2>&1; then
    echo "admin.oqlos.com/api.php?op=healthz -> HTTPS OK"
  else
    echo "NOTICE: admin.oqlos.com synced to Plesk; awaiting Let's Encrypt TLS certificate on Plesk."
  fi
else
  echo "NOTICE: admin.oqlos.com synced to Plesk; awaiting Cloudflare A record -> 217.160.250.222 + Let's Encrypt."
fi

echo "=== Published https://oqlos.com/ successfully ==="
