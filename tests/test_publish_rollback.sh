#!/usr/bin/env bash
# Runs the real deploy/publish-plesk.sh against a local folder instead of the server.
set -euo pipefail
umask 022

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d "${TMPDIR:-/tmp}/oqlos-publish-test.XXXXXX")"
trap 'rm -rf -- "${TMP:?}"' EXIT
REAL_RSYNC="$(command -v rsync)"
CODE=(oqlos-dsl-app httpdocs admin.oqlos.com api.oqlos.com)

fail() { echo "FAIL ${CASE}: $*" >&2; sed 's/^/  | /' "${TMP}/${CASE}/log" >&2 || true; exit 1; }

mkdir "${TMP}/bin"
cat >"${TMP}/bin/ssh" <<'SH'
#!/usr/bin/env bash
[ "$1 $2 $3" = "-o BatchMode=yes testhost" ] || exit 97
shift 3
exec bash -c "$*"
SH
cat >"${TMP}/bin/rsync" <<SH
#!/usr/bin/env bash
args=()
remote=0
for a in "\$@"; do
  case "\$a" in testhost:*) remote=1; a="\${a#testhost:}" ;; esac
  args+=("\$a")
done
if [ "\$remote" = 1 ]; then
  echo x >>"\$STATE/uploads"
  n="\$(wc -l <"\$STATE/uploads")"
  if [ "\$n" = "\${FAIL_UPLOAD:-}" ]; then exit 12; fi
elif [ "\${FAIL_RESTORE:-}" = 1 ]; then exit 11
fi
exec "${REAL_RSYNC}" "\${args[@]}"
SH
cat >"${TMP}/bin/curl" <<'SH'
#!/usr/bin/env bash
url="${!#}"
echo "$url" >>"$STATE/requests"
if [ -n "${KILL_AT:-}" ] && [ "$url" = "$KILL_AT" ]; then kill -TERM "$(cat "$STATE/pid")"; fi
if [ -n "${FAIL_URL:-}" ] && [ "$url" = "$FAIL_URL" ]; then exit 22; fi
case " $* " in
  *http_code*)
    case "$url" in */v1/configs|*op=config) printf 401 ;; *) printf 200 ;; esac ;;
  *" -D "*) printf 'Location: https://login.test/\r\n' ;;
  *" -sfI "*) printf 'HTTP/2 200\r\ncontent-security-policy: x\r\nstrict-transport-security: x\r\nlink: <a>; rel="service-desc"\r\nlink: <b>; rel="alternate"\r\nx-robots-tag: noindex\r\netag: x\r\n' ;;
  *) echo '<!-- oqlos-dsl test --> user.oqlos.com security@oqlos.com' ;;
esac
SH
printf '#!/usr/bin/env bash\necho "${DNS_IP}"\n' >"${TMP}/bin/dig"
# Only the page contents are replaced, so only their JSON checks are skipped.
printf '#!/usr/bin/env bash\ncat >/dev/null\n' >"${TMP}/bin/python3"
printf '#!/usr/bin/env bash\n' >"${TMP}/bin/sleep"
chmod +x "${TMP}/bin/"*

# setup CASE: a copy of the repository and a "server" holding an older version.
setup() {
  CASE="$1"
  dir="${TMP}/${CASE}"
  srv="${dir}/server"
  mkdir -p "${dir}/src" "${dir}/state" "${srv}"
  : >"${dir}/log"
  cp -R "${ROOT}/app" "${ROOT}/site" "${ROOT}/ssot" "${ROOT}/deploy" "${dir}/src/"
  mkdir -p "${srv}/oqlos-dsl-app/lib" "${srv}/oqlos-dsl-app/ssot" "${srv}/httpdocs/.well-known/acme-challenge" \
    "${srv}/httpdocs/legal" "${srv}/admin.oqlos.com" "${srv}/api.oqlos.com" "${srv}/oqlos-dsl-private/configs"
  echo '<?php // old' | tee "${srv}/oqlos-dsl-app/lib/OqlosAuth.php" "${srv}/oqlos-dsl-app/lib/OnlyInOld.php" \
    "${srv}/httpdocs/index.php" "${srv}/admin.oqlos.com/index.php" "${srv}/api.oqlos.com/index.php" >/dev/null
  echo '8.3' >"${srv}/api.oqlos.com/.php-version"
  echo certificate >"${srv}/httpdocs/.well-known/acme-challenge/token"
  echo private >"${srv}/oqlos-dsl-private/configs/device.json"
  chmod 640 "${srv}/httpdocs/index.php"
  mkdir "${dir}/before"
  cp -a "${srv}/." "${dir}/before/"
}

# publish EXPECTED_EXIT [NAME=value ...]
publish() {
  local want="$1" rc=0
  shift
  env PATH="${TMP}/bin:${PATH}" STATE="${dir}/state" DNS_IP=192.0.2.1 ORIGIN_IP=192.0.2.1 PLESK_HOST=testhost \
    VHOST_ROOT="${srv}" USER_OWNER="$(id -u):$(id -g)" VHOST_OWNER="$(id -u):$(id -g)" PLESK_CHECKER=/nonexistent "$@" \
    bash -c 'echo $$ >"$STATE/pid"; exec bash "$1"' _ "${dir}/src/deploy/publish-plesk.sh" >"${dir}/log" 2>&1 || rc=$?
  [ "${rc}" = "${want}" ] || fail "exit ${rc}, expected ${want}"
}

listing() { (cd "$1" && find "${CODE[@]}" -type f -printf '%m %p\n' | sort); }
code_is_old() {
  for d in "${CODE[@]}"; do diff -r "${dir}/before/$d" "${srv}/$d" >/dev/null || fail "$d is not the previous version"; done
  [ "$(listing "${dir}/before")" = "$(listing "${srv}")" ] || fail "file permissions changed"
}
private_untouched() {
  [ "$(cat "${srv}/oqlos-dsl-private/configs/device.json")" = private ] || fail "private data changed"
  [ "$(cat "${srv}/httpdocs/.well-known/acme-challenge/token")" = certificate ] || fail "certificate file changed"
  [ -z "$(find "${srv}/oqlos-dsl-private" -name 'restore.*')" ] || fail "restore folder left behind"
}
says() { grep -q "$1" "${dir}/log" || fail "no '$1' in the output"; }
rolled_back() { says PUBLISH-ROLLBACK-OK; code_is_old; private_untouched; echo "ok ${CASE}"; }

setup failed-check-after-upload
publish 22 FAIL_URL=https://oqlos.com/llms.txt
rolled_back

setup upload-stops-halfway
publish 12 FAIL_UPLOAD=4
rolled_back

setup broken-php-file
echo '<?php function (' >"${dir}/src/app/lib/OqlosDeviceTokens.php"
publish 255
rolled_back

setup terminated
publish 143 KILL_AT=https://api.oqlos.com/healthz
rolled_back

# The program reading the output goes away during the upload.
setup output-closed
mkfifo "${dir}/pipe"
sed '/=== 3/q' <"${dir}/pipe" >/dev/null &
rc=0
env PATH="${TMP}/bin:${PATH}" STATE="${dir}/state" DNS_IP=192.0.2.1 ORIGIN_IP=192.0.2.1 PLESK_HOST=testhost \
  VHOST_ROOT="${srv}" USER_OWNER="$(id -u):$(id -g)" VHOST_OWNER="$(id -u):$(id -g)" PLESK_CHECKER=/nonexistent \
  bash "${dir}/src/deploy/publish-plesk.sh" >"${dir}/pipe" 2>&1 || rc=$?
wait
[ "${rc}" -ne 0 ] || fail "success reported although the output was closed"
[ -s "${dir}/state/uploads" ] || fail "stopped before the upload"
code_is_old
private_untouched
echo "ok ${CASE}"

setup wrong-dns
publish 2 DNS_IP=192.0.2.9
code_is_old
[ -z "$(find "${srv}/oqlos-dsl-private" -name '*.tgz')" ] || fail "something was done before the DNS check"
echo "ok ${CASE}"

setup copy-impossible
echo "not a folder" >"${srv}/oqlos-dsl-private/code-backups"
publish 1
code_is_old
[ ! -e "${dir}/state/uploads" ] || fail "uploaded without a copy"
echo "ok ${CASE}"

setup restore-fails
publish 22 FAIL_URL=https://oqlos.com/llms.txt FAIL_RESTORE=1
says "PUBLISH-ROLLBACK-FAILED.*testhost:${srv}/oqlos-dsl-private/code-backups/publish-.*tgz"
private_untouched
echo "ok ${CASE}"

setup success-keeps-five-copies
backups="${srv}/oqlos-dsl-private/code-backups"
mkdir "${backups}"
for i in 1 2 3 4 5 6; do echo old >"${backups}/publish-2020010${i}T000000Z-1.tgz"; done
echo mine >"${backups}/manual.tgz"
echo mine >"${srv}/oqlos-dsl-private/backup-code-manual.tgz"
publish 0
if grep -q ROLLBACK "${dir}/log"; then fail "restored after a success"; fi
for f in "${ROOT}"/app/lib/*.php; do cmp -s "$f" "${srv}/oqlos-dsl-app/lib/${f##*/}" || fail "${f##*/} not published"; done
[ ! -e "${srv}/oqlos-dsl-app/lib/OnlyInOld.php" ] || fail "old library left"
[ "$(find "${backups}" -name 'publish-*.tgz' | wc -l)" = 5 ] || fail "wrong number of copies"
[ ! -e "${backups}/publish-20200102T000000Z-1.tgz" ] && [ -e "${backups}/publish-20200103T000000Z-1.tgz" ] || fail "wrong copies removed"
[ -e "${backups}/manual.tgz" ] && [ -e "${srv}/oqlos-dsl-private/backup-code-manual.tgz" ] || fail "a manual copy was removed"
new="$(find "${backups}" -name 'publish-*.tgz' | sort | tail -1)"
if tar -tzf "${new}" | grep -q private; then fail "private data in the copy"; fi
[ "$(tar -xOzf "${new}" httpdocs/index.php)" = '<?php // old' ] || fail "the copy is not the previous version"
private_untouched
echo "ok ${CASE}"

echo "publish rollback: 9 cases passed"
