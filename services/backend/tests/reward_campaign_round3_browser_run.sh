#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

ROOT=/data/value-ecommerce
P="$HOME/.local/share/value-ecommerce-admin-preview"
R="$HOME/.local/share/value-ecommerce-source-8181"
LOGDIR="${LOGDIR:?}"
API_PORT="${API_PORT:-18095}"
H5_PORT="${H5_PORT:-18096}"
WORKDIR="$(mktemp -d /tmp/ve-r3-browser-XXXXXXXX)"
TEST_DB="ve_budget_reserve_test_$(date +%s)_$$"
SEED_OUT="$WORKDIR/seed.json"
STORAGE="$WORKDIR/media"
BACKEND="$WORKDIR/backend"
H5_ROOT="$WORKDIR/h5"
SERVER_PID=""
H5_PID=""

cleanup() {
  if [[ -n "${H5_PID}" ]] && kill -0 "$H5_PID" 2>/dev/null; then
    kill "$H5_PID" 2>/dev/null || true
    wait "$H5_PID" 2>/dev/null || true
  fi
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

mkdir -p "$STORAGE" "$BACKEND" "$H5_ROOT" "$LOGDIR/visual"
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
export VALUE_REWARD_BROWSER_WEBM=1

PHP_INI_SCAN_DIR= LD_LIBRARY_PATH="$P/release/php-lib" "$P/release/bin/php" -c "$P/run/php.ini" \
  "$ROOT/services/backend/tests/reward_campaign_round3_http_seed.php" \
  >"$LOGDIR/test-round3-browser-seed.log" 2>&1

export VALUE_DB_NAME="$TEST_DB"
PHP_INI_SCAN_DIR= LD_LIBRARY_PATH="$P/release/php-lib" "$P/release/bin/php" -c "$P/run/php.ini" \
  -S "127.0.0.1:${API_PORT}" -t "$BACKEND/public" "$BACKEND/public/router.php" \
  >"$WORKDIR/php-server.log" 2>&1 &
SERVER_PID=$!

for i in $(seq 1 30); do
  if curl -fsS "http://127.0.0.1:${API_PORT}/api/app/v1/health" >/dev/null 2>&1; then
    break
  fi
  sleep 0.2
done

export HTTP_BASE="http://127.0.0.1:${API_PORT}"
python3 "$ROOT/services/backend/tests/reward_campaign_round3_browser_setup.py" \
  | tee "$LOGDIR/test-round3-browser-setup.log"

cd "$ROOT/apps/consumer-app"
CONSUMER_H5_BASE=/ VITE_CONSUMER_REAL_API=1 npm run build:h5 >"$LOGDIR/consumer-h5-build.log" 2>&1
DIST=""
if [[ -d dist/build/h5 ]]; then DIST=dist/build/h5; fi
if [[ -z "$DIST" && -d dist/h5 ]]; then DIST=dist/h5; fi
if [[ -z "$DIST" ]]; then
  echo "H5_DIST_MISSING" >&2
  exit 1
fi
rsync -a "$DIST/" "$H5_ROOT/"

python3 - "$H5_ROOT" "$H5_PORT" "$API_PORT" <<'PY' >"$WORKDIR/h5-proxy.log" 2>&1 &
import http.server, os, sys, urllib.error, urllib.request
root, port, api = sys.argv[1], int(sys.argv[2]), sys.argv[3]
os.chdir(root)

class Handler(http.server.SimpleHTTPRequestHandler):
    def do_GET(self):
        if self.path.startswith("/api/"):
            return self.proxy()
        if self.path == "/" or self.path.startswith("/#"):
            self.path = "/index.html"
        return super().do_GET()
    def do_POST(self):
        if self.path.startswith("/api/"):
            return self.proxy()
        self.send_error(405)
    def do_PUT(self):
        if self.path.startswith("/api/"):
            return self.proxy()
        self.send_error(405)
    def proxy(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(length) if length else None
        req = urllib.request.Request(
            "http://127.0.0.1:%s%s" % (api, self.path),
            data=body,
            method=self.command,
        )
        for key, value in self.headers.items():
            if key.lower() not in ("host", "content-length"):
                req.add_header(key, value)
        try:
            resp = urllib.request.urlopen(req, timeout=30)
        except urllib.error.HTTPError as err:
            resp = err
        payload = resp.read()
        self.send_response(resp.status)
        for key, value in resp.headers.items():
            if key.lower() not in ("transfer-encoding", "connection"):
                self.send_header(key, value)
        self.end_headers()
        self.wfile.write(payload)
    def log_message(self, fmt, *args):
        sys.stderr.write("%s\n" % (fmt % args))

http.server.ThreadingHTTPServer(("127.0.0.1", port), Handler).serve_forever()
PY
H5_PID=$!

for i in $(seq 1 30); do
  if curl -fsS "http://127.0.0.1:${H5_PORT}/" >/dev/null 2>&1; then
    break
  fi
  sleep 0.2
done

export CHROME_BIN="/home/lankoy/.cache/ms-playwright/chromium-1161/chrome-linux/chrome"
export H5_ORIGIN="http://127.0.0.1:${H5_PORT}"
export SHOT_DIR="$LOGDIR/visual"
export CHROME_USER_DIR="$WORKDIR/chrome"
export MYSQL_CNF="$WORKDIR/mysql.cnf"
export MYSQL_BIN="$P/release/mysql/bin/mysql"
export MYSQL_LIB="$P/release/mysql/lib"
node "$ROOT/services/backend/tests/reward_campaign_round3_browser.mjs" \
  | tee "$LOGDIR/test-round3-browser.log"
