#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/oqlos.com}"
HTTPDOCS_DIR="${VHOST_ROOT}/user.oqlos.com"
APP_LIB_DIR="${VHOST_ROOT}/oqlos-user-app/lib"
PRIVATE_DIR="${VHOST_ROOT}/oqlos-user-private"
USER_OWNER="${USER_OWNER:-oqlos.com_xnieydjbaw:psacln}"
VHOST_OWNER="${VHOST_OWNER:-oqlos.com_xnieydjbaw:psaserv}"

RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

echo "=== 1. Ensuring Plesk user.oqlos.com directories exist ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${HTTPDOCS_DIR} ${PRIVATE_DIR} && chown ${USER_OWNER} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"

echo "=== 2. Syncing customer portal libraries -> ${APP_LIB_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"

echo "=== 3. Syncing customer portal public controllers -> ${HTTPDOCS_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"

echo "=== 4. Removing placeholder index.html & enforcing Plesk ownership ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "
  rm -f ${HTTPDOCS_DIR}/index.html
  chown ${VHOST_OWNER} ${HTTPDOCS_DIR}
  chmod 750 ${HTTPDOCS_DIR}
  chown -R ${USER_OWNER} ${VHOST_ROOT}/oqlos-user-app ${HTTPDOCS_DIR}/index.php ${HTTPDOCS_DIR}/api.php ${HTTPDOCS_DIR}/auth-callback.php
  find ${VHOST_ROOT}/oqlos-user-app ${HTTPDOCS_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/oqlos-user-app ${HTTPDOCS_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  PHP_BIN=/opt/plesk/php/8.3/bin/php
  if [ ! -x \"\${PHP_BIN}\" ]; then PHP_BIN=php; fi
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/UserConfig.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/UserCatalog.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/UserAuth.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/UserStore.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/PayClient.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/UserRenderer.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/index.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/auth-callback.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/api.php
"

echo "=== 5. Checking DNS & PersonAuth authorize integration ==="
AUTH_LOC="$(curl -4 --max-time 10 -s -o /dev/null -D - 'https://personauth.com/oauth/authorize?client_id=user-oqlos-com&redirect_uri=https%3A%2F%2Fuser.oqlos.com%2Fauth-callback.php&response_type=code&scope=openid%20email&state=deploycheck123&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM&code_challenge_method=S256' | awk '/^[Ll]ocation:/{print $2}' | tr -d '\r' || true)"
AUTH_CODE="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' 'https://personauth.com/oauth/authorize?client_id=user-oqlos-com&redirect_uri=https%3A%2F%2Fuser.oqlos.com%2Fauth-callback.php&response_type=code&scope=openid%20email&state=deploycheck123&code_challenge=E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM&code_challenge_method=S256')"
test "${AUTH_CODE}" = "200"
echo "personauth authorize(user-oqlos-com) -> HTTP ${AUTH_CODE} (location: ${AUTH_LOC:-inline})"

USER_AUTH_IP="$(dig +short @apollo.ns.cloudflare.com A user.oqlos.com | tail -n 1 || true)"
if [ "${USER_AUTH_IP}" = "217.160.250.222" ]; then
  if curl -4 --resolve "user.oqlos.com:443:217.160.250.222" --max-time 10 -sf https://user.oqlos.com/api.php?op=healthz >/dev/null 2>&1; then
    curl -4 --resolve "user.oqlos.com:443:217.160.250.222" --max-time 10 -sf https://user.oqlos.com/api.php?op=healthz
    echo ""
    curl -4 --resolve "user.oqlos.com:443:217.160.250.222" --max-time 10 -sf https://user.oqlos.com/api.php?op=catalog | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and len(d['packages'])>=4; print('catalog plans:', [p['id'] for p in d['packages']])"
    UNAUTH_CODE="$(curl -4 --resolve "user.oqlos.com:443:217.160.250.222" --max-time 10 -so /dev/null -w '%{http_code}' https://user.oqlos.com/api.php?op=orders)"
    test "${UNAUTH_CODE}" = "401"
    echo "unauth /api.php?op=orders -> HTTP ${UNAUTH_CODE}"
  else
    echo "NOTICE: user.oqlos.com synced to Plesk; awaiting Let's Encrypt TLS certificate on Plesk."
  fi
else
  echo "NOTICE: user.oqlos.com synced to Plesk; awaiting Cloudflare A record -> 217.160.250.222 + Let's Encrypt."
fi

echo "=== Published https://user.oqlos.com/ successfully ==="
