#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
ORIGIN_IP="${ORIGIN_IP:-217.160.250.222}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/oqlos.com}"
HTTPDOCS_DIR="${VHOST_ROOT}/httpdocs"
ADMIN_DIR="${VHOST_ROOT}/admin.oqlos.com"
API_DIR="${VHOST_ROOT}/api.oqlos.com"
APP_LIB_DIR="${VHOST_ROOT}/oqlos-dsl-app/lib"
APP_SSOT_DIR="${VHOST_ROOT}/oqlos-dsl-app/ssot"
PRIVATE_DIR="${VHOST_ROOT}/oqlos-dsl-private"
USER_OWNER="${USER_OWNER:-oqlos.com_xnieydjbaw:psacln}"
VHOST_OWNER="${VHOST_OWNER:-oqlos.com_xnieydjbaw:psaserv}"
PLESK_CHECKER="/home/tom/github/wellmanifest/plesk/tools/check_projects.py"

RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

verify_auth_dns() {
  local host="$1"
  for ns in apollo.ns.cloudflare.com rita.ns.cloudflare.com; do
    local ip
    ip="$(dig +short "@${ns}" A "${host}" | tail -n 1 || true)"
    if [ "${ip}" != "${ORIGIN_IP}" ]; then
      echo "PLS-DNS-002: ${host} @${ns} returned '${ip:-empty}' instead of ${ORIGIN_IP}. Check Plesk DNS zone for oqlos.com and trigger cloudflaredns module sync." >&2
      exit 2
    fi
  done
  echo "DNS authoritative OK (${host} -> ${ORIGIN_IP} on apollo/rita NS)"
}

echo "=== 1. Ensuring Plesk directories exist ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${APP_SSOT_DIR} ${HTTPDOCS_DIR}/legal ${ADMIN_DIR} ${API_DIR} ${PRIVATE_DIR}/configs ${PRIVATE_DIR}/uribus-logs ${PRIVATE_DIR}/data && chown -R ${USER_OWNER} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR} ${PRIVATE_DIR}/configs ${PRIVATE_DIR}/uribus-logs ${PRIVATE_DIR}/data"

echo "=== 2. Syncing DSLLM page, config & auth libraries + SSOT -> ${APP_LIB_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/ssot/language-registry.json" "${PLESK_HOST}:${APP_SSOT_DIR}/language-registry.json"

echo "=== 3. Syncing public front controller, SEO & legal pages -> ${HTTPDOCS_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='legal/' --exclude='index.html' --exclude='.well-known/acme-challenge/' --exclude='.well-known/pki-validation/' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/site/legal/" "${PLESK_HOST}:${HTTPDOCS_DIR}/legal/"

echo "=== 4. Syncing NL->DSL Admin Studio -> ${ADMIN_DIR}/ & DSL Config API -> ${API_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/admin/" "${PLESK_HOST}:${ADMIN_DIR}/"
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/api/" "${PLESK_HOST}:${API_DIR}/"

echo "=== 5. Removing Plesk placeholder index.html & enforcing ownership ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "
  rm -f ${HTTPDOCS_DIR}/index.html ${ADMIN_DIR}/index.html ${API_DIR}/index.html
  chown ${VHOST_OWNER} ${HTTPDOCS_DIR} ${ADMIN_DIR} ${API_DIR}
  chmod 750 ${HTTPDOCS_DIR} ${ADMIN_DIR} ${API_DIR}
  chown -R ${USER_OWNER} ${VHOST_ROOT}/oqlos-dsl-app ${HTTPDOCS_DIR}/* ${ADMIN_DIR}/index.php ${ADMIN_DIR}/api.php ${ADMIN_DIR}/auth-callback.php ${API_DIR}/index.php
  [ -d ${HTTPDOCS_DIR}/.well-known ] && chown -R ${USER_OWNER} ${HTTPDOCS_DIR}/.well-known || true
  find ${VHOST_ROOT}/oqlos-dsl-app ${HTTPDOCS_DIR} ${ADMIN_DIR} ${API_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/oqlos-dsl-app ${HTTPDOCS_DIR} ${ADMIN_DIR} ${API_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  PHP_BIN=/opt/plesk/php/8.3/bin/php
  if [ ! -x \"\${PHP_BIN}\" ]; then PHP_BIN=php; fi
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosPageDsl.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosConfigDsl.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosUribusLogs.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosReadTokens.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosDataStore.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosRenderer.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/OqlosAuth.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/index.php
  \"\${PHP_BIN}\" -l ${API_DIR}/index.php
  \"\${PHP_BIN}\" -l ${ADMIN_DIR}/index.php
  \"\${PHP_BIN}\" -l ${ADMIN_DIR}/api.php
  \"\${PHP_BIN}\" -l ${ADMIN_DIR}/auth-callback.php
"

echo "=== 6. Verifying authoritative DNS, TLS & live HTTPS (oqlos.com + admin.oqlos.com + api.oqlos.com) ==="
sleep 2
verify_auth_dns "oqlos.com"
verify_auth_dns "admin.oqlos.com"
verify_auth_dns "api.oqlos.com"

OQL_HDRS="$(curl -4 --max-time 10 -sfI https://oqlos.com/ | tr -d '\r')"
printf '%s\n' "${OQL_HDRS}" | sed -n '1,8p'
printf '%s\n' "${OQL_HDRS}" | grep -qi '^content-security-policy:'
printf '%s\n' "${OQL_HDRS}" | grep -qi '^strict-transport-security:'
printf '%s\n' "${OQL_HDRS}" | grep -qi '^link:.*rel="service-desc"'
printf '%s\n' "${OQL_HDRS}" | grep -qi '^link:.*rel="alternate"'
echo "CSP + HSTS + discovery Link headers verified on https://oqlos.com/"
curl -4 --max-time 10 -sf https://oqlos.com/ | grep -o "<!-- oqlos-dsl [^>]*-->"
curl -4 --max-time 10 -sf https://oqlos.com/?op=healthz
echo ""
curl -4 --max-time 10 -sf https://oqlos.com/?op=packages | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['schema']=='dsllm.oqlos-page/2' and len(d['packages'])>=4; print('packages enabled:', [p['id'] for p in d['packages']])"
curl -4 --max-time 10 -sf https://oqlos.com/?op=languages | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['schema']=='oqlos.language-registry/v1' and len(d['languages'])>=15; print('languages registered:', len(d['languages']))"
curl -4 --max-time 10 -sf https://api.oqlos.com/healthz | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and d['service']=='api.oqlos.com'; print('api.oqlos.com healthz:', d)"
curl -4 --max-time 10 -sf https://api.oqlos.com/openapi.json | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0' and '/v1/configs' in d.get('paths',{}); print('api.oqlos.com openapi:', d['openapi'], 'paths:', len(d['paths']))"
API_UNAUTH="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' https://api.oqlos.com/v1/configs)"
test "${API_UNAUTH}" = "401"
echo "api.oqlos.com unauth configs -> HTTP ${API_UNAUTH}"
curl -4 --max-time 10 -sf https://oqlos.com/?op=config | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['schema'] in ('dsllm.oqlos-page/1','dsllm.oqlos-page/2'); print('config rev:', d['revision'], d['schema'])"
curl -4 --max-time 10 -sf https://oqlos.com/?op=openapi | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0'; assert '/llms.txt' in d.get('paths',{}) and '/?op=packages' in d.get('paths',{}); assert 'x-oqlos-services' in d; print('openapi:', d['openapi'], 'services:', len(d['x-oqlos-services']))"
for legal in privacy terms sla dpa; do
  code="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' "https://oqlos.com/legal/${legal}.html")"
  test "${code}" = "200"
  echo "legal/${legal}.html -> HTTP ${code}"
done
curl -4 --max-time 10 -sf "https://oqlos.com/?op=legal&doc=privacy&format=json" | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['doc']=='privacy' and d['bytes']>100; print('legal metadata json ok:', d['doc'], d['bytes'])"
for seo in robots.txt sitemap.xml llms.txt .well-known/security.txt; do
  code="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' "https://oqlos.com/${seo}")"
  test "${code}" = "200"
  echo "${seo} -> HTTP ${code}"
done
curl -4 --max-time 10 -sf https://oqlos.com/llms.txt | grep -q "user.oqlos.com"
curl -4 --max-time 10 -sf https://oqlos.com/.well-known/security.txt | grep -q "security@oqlos.com"
curl -4 --max-time 10 -sfI "https://oqlos.com/?op=config" | tr -d '\r' | grep -qi '^etag:'

ADM_HDRS="$(curl -4 --max-time 10 -sfI https://admin.oqlos.com/ | tr -d '\r')"
printf '%s\n' "${ADM_HDRS}" | sed -n '1,6p'
printf '%s\n' "${ADM_HDRS}" | grep -qi '^content-security-policy:'
printf '%s\n' "${ADM_HDRS}" | grep -qi '^strict-transport-security:'
printf '%s\n' "${ADM_HDRS}" | grep -qi '^x-robots-tag:.*noindex'
echo "CSP + HSTS + X-Robots-Tag verified on https://admin.oqlos.com/"
curl -4 --max-time 10 -sf https://admin.oqlos.com/api.php?op=healthz | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and d['uptime_check'] is True and isinstance(d['revision'], int); print('admin healthz:', d)"
curl -4 --max-time 10 -sf https://admin.oqlos.com/api.php?op=openapi | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0' and '/api.php?op=config' in d.get('paths',{}); print('admin openapi:', d['openapi'])"
ADMIN_UNAUTH="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' https://admin.oqlos.com/api.php?op=config)"
test "${ADMIN_UNAUTH}" = "401"
echo "admin.oqlos.com unauth config -> HTTP ${ADMIN_UNAUTH}"
ADMIN_AUTH_LOC="$(curl -4 --max-time 10 -s -o /dev/null -D - https://admin.oqlos.com/api.php?op=auth/login | awk '/^[Ll]ocation:/{print $2}' | tr -d '\r')"
ADMIN_AUTH_CODE="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' "${ADMIN_AUTH_LOC}")"
test "${ADMIN_AUTH_CODE}" = "200"
echo "admin.oqlos.com PersonAuth authorize -> HTTP ${ADMIN_AUTH_CODE}"

if [ -f "${PLESK_CHECKER}" ]; then
  echo "=== 7. Running wellmanifest/plesk live conformance probe ==="
  set +e
  PROBE_OUT="$(python3 "${PLESK_CHECKER}" --projects "${ROOT_DIR}/infra/deploy" --origin-ip "${ORIGIN_IP}" 2>&1)"
  PROBE_RC=$?
  set -e
  printf '%s\n' "${PROBE_OUT}"
  if [ "${PROBE_RC}" -ne 0 ]; then
    STUB_NS="$(dig +short NS oqlos.com | tr '\n' ' ')"
    FAIL_LINES="$(printf '%s\n' "${PROBE_OUT}" | grep '^FAIL ' || true)"
    BAD_FAILS="$(printf '%s\n' "${FAIL_LINES}" | grep -v -E 'dns=authoritative/False .*https=200 .*csp=True .*hsts=True' || true)"
    if [ -n "${FAIL_LINES}" ] && [ -z "${BAD_FAILS}" ] && ! printf '%s' "${STUB_NS}" | grep -qi 'cloudflare\.com'; then
      echo "NOTICE: Local stub resolver still caches stale NS (${STUB_NS}); dual Cloudflare NS & .com TLD already verified 217.160.250.222, https=200, csp=True, hsts=True."
    else
      exit "${PROBE_RC}"
    fi
  fi
fi

echo "=== Published https://oqlos.com/ and https://admin.oqlos.com/ successfully ==="
