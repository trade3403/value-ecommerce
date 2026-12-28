#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT=/data/value-ecommerce
P="$HOME/.local/share/value-ecommerce-admin-preview"
R="$HOME/.local/share/value-ecommerce-source-8181"
LOGDIR="${LOGDIR:?}"
PORT="${HTTP_PORT:-18091}"
WORKDIR="$(mktemp -d /tmp/ve-r3-http-XXXXXXXX)"
TEST_DB="ve_budget_reserve_test_$(date +%s)_$$"
SEED_OUT="$WORKDIR/seed.json"
SESSION_OUT="$WORKDIR/session2.txt"
STORAGE="$WORKDIR/media"
BACKEND="$WORKDIR/backend"
SERVER_PID=""

cleanup() {
  if [[ -n "${SERVER_PID}" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
  fi
  CNF="$WORKDIR/mysql.cnf"
  if [[ -f "$CNF" ]]; then
    LD_LIBRARY_PATH="$P/release/mysql/lib" "$P/release/mysql/bin/mysql" --defaults-extra-file="$CNF" \
      -e "DROP DATABASE IF EXISTS \`$TEST_DB\`; REVOKE ALL PRIVILEGES ON \`$TEST_DB\`.* FROM \`preview_app\`@'127.0.0.1';" >/dev/null 2>&1 || true
  fi
  rm -rf "$WORKDIR"
}
trap cleanup EXIT

set -a
source "$P/private/env"
set +a

cat > "$WORKDIR/mysql.cnf" <<EOF
[client]
user=root
password="${DB_ROOT_PASSWORD}"
socket=${P}/run/mysql.sock
EOF
chmod 600 "$WORKDIR/mysql.cnf"

mkdir -p "$STORAGE" "$BACKEND"
rsync -a "$R/backend/" "$BACKEND/"
rsync -a "$ROOT/services/backend/src/app/" "$BACKEND/app/"
rsync -a "$ROOT/services/backend/src/route/" "$BACKEND/route/"
cat > "$BACKEND/public/router.php" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;
if ($path !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/index.php';
PHP

export P TEST_DB SEED_OUT
eval "$(python3 - <<'PY'
from pathlib import Path
import shlex
text = Path.home().joinpath(
    ".local/share/value-ecommerce-source-8181/run/fpm.conf"
).read_text()
wanted = {
    "VALUE_VIDEO_MAX_UPLOAD_BYTES",
    "VALUE_VIDEO_FFPROBE_BIN",
    "VALUE_VIDEO_PLATFORM_POLICY_ENABLED",
    "VALUE_VIDEO_UPLOAD_ENABLED",
    "VALUE_VIDEO_REVIEW_SUBMIT_ENABLED",
    "VALUE_VIDEO_REVIEW_DECIDE_ENABLED",
    "VALUE_VIDEO_PUBLICATION_ENABLED",
}
for line in text.splitlines():
    if "env[" not in line or "=" not in line:
        continue
    left, right = line.split("=", 1)
    if "env[" not in left:
        continue
    key = left.split("env[", 1)[1].split("]", 1)[0].strip()
    if key in wanted:
        value = right.strip().strip('"').strip("'")
        print(f"export {key}={shlex.quote(value)}")
PY
)"
export VALUE_VIDEO_STORAGE_ROOT="$STORAGE"
export VALUE_VIDEO_FFPROBE_BIN="${VALUE_VIDEO_FFPROBE_BIN:-/usr/bin/ffprobe}"
export VALUE_REWARD_CAMPAIGN_ISOLATED_TEST_FUNDING=1
export VALUE_REWARD_CAMPAIGN_FUNDING_POSTING_ENABLED=1
export VALUE_REWARD_CAMPAIGN_DELIVERY_ENABLED=1
export CONSUMER_AUTH_RATE_DIR="$WORKDIR/auth-rate"

PHP_INI_SCAN_DIR= LD_LIBRARY_PATH="$P/release/php-lib" "$P/release/bin/php" -c "$P/run/php.ini" \
  "$ROOT/services/backend/tests/reward_campaign_round3_http_seed.php" \
  >"$LOGDIR/test-round3-http-seed.log" 2>&1

export VALUE_DB_NAME="$TEST_DB"
PHP_INI_SCAN_DIR= LD_LIBRARY_PATH="$P/release/php-lib" "$P/release/bin/php" -c "$P/run/php.ini" \
  -S "127.0.0.1:${PORT}" -t "$BACKEND/public" "$BACKEND/public/router.php" \
  >"$WORKDIR/php-server.log" 2>&1 &
SERVER_PID=$!

for i in $(seq 1 30); do
  if curl -fsS "http://127.0.0.1:${PORT}/api/app/v1/health" >/dev/null 2>&1; then
    break
  fi
  sleep 0.2
done

export HTTP_BASE="http://127.0.0.1:${PORT}"
export SESSION_OUT
export MYSQL_CNF="$WORKDIR/mysql.cnf"
export MYSQL_BIN="$P/release/mysql/bin/mysql"
export MYSQL_LIB="$P/release/mysql/lib"
python3 "$ROOT/services/backend/tests/reward_campaign_round3_http.py" \
  | tee "$LOGDIR/test-round3-http.log"

# auth mutation cases
python3 - <<'PY' | tee "$LOGDIR/test-round3-http-auth.log"
import json, os, urllib.request, urllib.error, subprocess, time

base=os.environ["HTTP_BASE"]
seed=json.load(open(os.environ["SEED_OUT"]))
count=0

def check(ok,label):
    global count
    if not ok:
        raise SystemExit("FAIL: "+label)
    count += 1
    print("PASS:", label)

def req(path, method="GET", body=None, bearer=None, raw=False):
    hdrs={"Accept":"*/*"}
    data=None
    if body is not None:
        hdrs["Content-Type"]="application/json"
        data=json.dumps(body).encode()
    if bearer:
        hdrs["Authorization"]="Bearer "+bearer
    r=urllib.request.Request(base+path, data=data, headers=hdrs, method=method)
    try:
        resp=urllib.request.urlopen(r, timeout=15)
    except urllib.error.HTTPError as e:
        resp=e
    payload=resp.read()
    parsed=None
    if not raw:
        try: parsed=json.loads(payload.decode() or "null")
        except Exception: parsed=None
    return resp.status, parsed, payload

st, body, _=req("/api/app/v1/auth/login", method="POST", body={"login":seed["consumer_login"],"password":seed["consumer_password"]})
check(st==200 and isinstance(body, dict) and "data" in body, "relogin for auth cases")
token=body["data"]["access_token"]

def start(key):
    st, body, _=req("/api/app/v1/reward-campaigns/watch/start", method="POST", bearer=token, body={
        "merchant_id": seed["merchant_id"], "campaign_id": seed["campaign_id"], "request_key": key
    })
    check(st==200, "start "+key)
    return body["data"]

def mysql(sql):
    env=os.environ.copy()
    cnf=os.environ["MYSQL_CNF"]
    subprocess.check_call([
        env["MYSQL_BIN"], "--defaults-extra-file="+cnf, env["TEST_DB"], "-e", sql
    ], env={**env, "LD_LIBRARY_PATH": env["MYSQL_LIB"]})

# expired login
sess=start("httpauth_exp01")
mysql("UPDATE auth_sessions SET expires_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE user_id=21 AND revoked_at IS NULL")
st,_,_=req(sess["play_path"], raw=True)
check(st==401, "expired login rejects playback")

st, body, _=req("/api/app/v1/auth/login", method="POST", body={"login":seed["consumer_login"],"password":seed["consumer_password"]})
token=body["data"]["access_token"]
sess=start("httpauth_rev01")
mysql("UPDATE auth_sessions SET revoked_at=UTC_TIMESTAMP() WHERE user_id=21 AND revoked_at IS NULL")
st,_,_=req(sess["play_path"], raw=True)
check(st==401, "revoked credential rejects playback")

st, body, _=req("/api/app/v1/auth/login", method="POST", body={"login":seed["consumer_login"],"password":seed["consumer_password"]})
token=body["data"]["access_token"]
sess=start("httpauth_dis01")
mysql("UPDATE users SET status=0 WHERE id=21")
st,_,_=req(sess["play_path"], raw=True)
check(st==401, "disabled user rejects playback")
mysql("UPDATE users SET status=1 WHERE id=21")

print("TOTAL", count)
PY

python3 "$ROOT/services/backend/tests/reward_campaign_round3_http_eligibility.py" \
  | tee "$LOGDIR/test-round3-http-eligibility.log"
