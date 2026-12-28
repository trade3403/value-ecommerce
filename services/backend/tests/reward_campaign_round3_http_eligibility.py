#!/usr/bin/env python3
import hashlib, json, os, subprocess, time, urllib.error, urllib.request

base = os.environ["HTTP_BASE"]
seed = json.load(open(os.environ["SEED_OUT"]))
count = 0

def check(ok, label, detail=None):
    global count
    if not ok:
        extra = "" if detail is None else " " + json.dumps(detail, ensure_ascii=False)[:500]
        raise SystemExit("FAIL: " + label + extra)
    count += 1
    print("PASS:", label)

def req(path, method="GET", body=None, bearer=None, raw=False):
    hdrs = {"Accept": "*/*"}
    data = None
    if body is not None:
        hdrs["Content-Type"] = "application/json"
        data = json.dumps(body).encode()
    if bearer:
        hdrs["Authorization"] = "Bearer " + bearer
    request = urllib.request.Request(base + path, data=data, headers=hdrs, method=method)
    try:
        resp = urllib.request.urlopen(request, timeout=15)
    except urllib.error.HTTPError as err:
        resp = err
    payload = resp.read()
    parsed = None
    if not raw:
        try:
            parsed = json.loads(payload.decode() or "null")
        except Exception:
            parsed = None
    return resp.status, parsed, payload

def mysql(sql):
    env = os.environ.copy()
    subprocess.check_call(
        [
            env["MYSQL_BIN"],
            "--defaults-extra-file=" + env["MYSQL_CNF"],
            env["TEST_DB"],
            "-N",
            "-e",
            sql,
        ],
        env={**env, "LD_LIBRARY_PATH": env["MYSQL_LIB"]},
        stdout=subprocess.DEVNULL,
    )

def set_campaign_ends_at(ends_at):
    env = os.environ.copy()
    php = os.environ["P"] + "/release/bin/php"
    ini = os.environ["P"] + "/run/php.ini"
    script = r'''
require "/data/value-ecommerce/services/backend/src/app/RewardCampaignConfig.php";
$pdo=new PDO("mysql:unix_socket=".getenv("P")."/run/mysql.sock;dbname=".getenv("TEST_DB").";charset=utf8mb4","root",getenv("DB_ROOT_PASSWORD"),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$row=$pdo->query("SELECT config_json FROM reward_campaign_config_versions WHERE campaign_id=".(int)getenv("CAMPAIGN_ID")." ORDER BY revision DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$config=json_decode($row["config_json"], true);
$config["ends_at"]=getenv("ENDS_AT");
$snapshot=app\RewardCampaignConfig::snapshot($config);
$st=$pdo->prepare("UPDATE reward_campaign_config_versions SET ends_at=?, config_json=?, config_sha256=? WHERE campaign_id=?");
$st->execute([$config["ends_at"], $snapshot["config_json"], $snapshot["config_sha256"], getenv("CAMPAIGN_ID")]);
'''
    subprocess.check_call(
        [php, "-c", ini, "-r", script],
        env={
            **env,
            "LD_LIBRARY_PATH": env["P"] + "/release/php-lib",
            "PHP_INI_SCAN_DIR": "",
            "CAMPAIGN_ID": seed["campaign_id"],
            "ENDS_AT": ends_at,
        },
    )

def mysql_value(sql):
    env = os.environ.copy()
    out = subprocess.check_output(
        [
            env["MYSQL_BIN"],
            "--defaults-extra-file=" + env["MYSQL_CNF"],
            env["TEST_DB"],
            "-N",
            "-e",
            sql,
        ],
        env={**env, "LD_LIBRARY_PATH": env["MYSQL_LIB"]},
    )
    return out.decode().strip()

st, body, _ = req(
    "/api/app/v1/auth/login",
    method="POST",
    body={"login": seed["consumer_login"], "password": seed["consumer_password"]},
)
check(st == 200 and isinstance(body, dict) and "data" in body, "relogin for eligibility cases")
token = body["data"]["access_token"]

st, admin_body, _ = req(
    "/api/v1/auth/login",
    method="POST",
    body={"login": seed["admin_login"], "password": seed["admin_password"], "portal": "admin"},
)
check(st == 200, "admin relogin for eligibility cases")
admin = admin_body["data"]["access_token"]

def start(key):
    status, payload, _ = req(
        "/api/app/v1/reward-campaigns/watch/start",
        method="POST",
        bearer=token,
        body={
            "merchant_id": seed["merchant_id"],
            "campaign_id": seed["campaign_id"],
            "request_key": key,
        },
    )
    return status, payload

def cancel(session_key):
    return req(
        "/api/app/v1/reward-campaigns/watch/cancel",
        method="POST",
        bearer=token,
        body={"session_key": session_key},
    )

status, leftover = start("httpelig_clean01")
if status == 200:
    cancel(leftover["data"]["session_key"])
    check(True, "cleared leftover open session")
else:
    check(True, "no leftover open session")

status, started = start("httpexpire01")
check(status == 200, "start before campaign expiry", started)
session = started["data"]
play = session["play_path"]
st, _, raw = req(play, raw=True)
check(st == 200, "media available before expiry")

set_campaign_ends_at(time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(time.time() - 3600)))
st, denied, _ = req(play, raw=True)
check(st == 409, "expired campaign rejects media", {"status": st})
st, restored = start("httpexpire01")
check(
    st == 409 and (restored or {}).get("code") == "CAMPAIGN_OUTSIDE_SCHEDULE",
    "expired campaign rejects restore",
    restored,
)
state = mysql_value(
    "SELECT state FROM reward_campaign_watch_sessions WHERE session_key='"
    + session["session_key"]
    + "'"
)
check(state == "cancelled", "expired restore cancels session")
holds = mysql_value(
    "SELECT COUNT(*) FROM reward_campaign_funding_holds h "
    "JOIN reward_campaign_reservations r ON r.id=h.reservation_id "
    "WHERE r.campaign_id=" + seed["campaign_id"] + " AND h.state='reserved'"
)
check(holds == "0", "expired restore releases hold")

set_campaign_ends_at(time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(time.time() + 86400)))

status, started = start("httpcancel01")
check(status == 200, "start before policy revoke", started)
session = started["data"]
st, media, _ = req(session["play_path"], raw=True)
check(st == 200, "media available before policy revoke")

disabled = {
    "enabled": False,
    "modes": [{
        "funding_party": "merchant",
        "budget_unit": "reward_units",
        "max_total_budget_units": 1000,
        "max_daily_budget_units": 100,
    }],
    "min_reward_units": 1,
    "max_reward_units": 100,
    "min_watch_seconds": 1,
    "max_watch_seconds": 120,
    "max_daily_claim_limit": 20,
    "allow_repeat_reward": True,
}
st, saved, _ = req(
    "/api/v1/admin/reward-campaign-policy/save",
    method="POST",
    bearer=admin,
    body={
        "merchant_public_id": seed["merchant_public_id"],
        "expected_revision": 1,
        "policy": disabled,
    },
)
check(st == 200, "platform policy revoke", saved)

st, restored = start("httpcancel01")
check(
    st == 409 and (restored or {}).get("code") == "CAMPAIGN_NOT_AUTHORIZED",
    "policy revoke rejects restore",
    restored,
)
st, cancelled, _ = cancel(session["session_key"])
check(st == 200 and (cancelled.get("data") or {}).get("state") == "cancelled", "policy revoke still allows cancel")
holds = mysql_value(
    "SELECT COUNT(*) FROM reward_campaign_funding_holds h "
    "JOIN reward_campaign_reservations r ON r.id=h.reservation_id "
    "WHERE r.campaign_id=" + seed["campaign_id"] + " AND h.state='reserved'"
)
check(holds == "0", "policy revoke cancel releases hold")

print("TOTAL", count)
