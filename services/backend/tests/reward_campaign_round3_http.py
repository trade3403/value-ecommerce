#!/usr/bin/env python3
import hashlib, json, os, time, urllib.error, urllib.request, uuid

base = os.environ["HTTP_BASE"]
seed_path = os.environ["SEED_OUT"]
seed = json.load(open(seed_path))
count = 0

def check(ok, label, detail=None):
    global count
    if not ok:
        extra = "" if detail is None else " " + json.dumps(detail, ensure_ascii=False)[:500]
        raise SystemExit("FAIL: " + label + extra)
    count += 1
    print("PASS:", label)

def request(path, method="GET", body=None, bearer=None, headers=None, raw=False, data=None, content_type=None):
    hdrs = {"Accept": "*/*"}
    payload = data
    if body is not None:
        hdrs["Content-Type"] = "application/json"
        hdrs["Accept"] = "application/json"
        payload = json.dumps(body).encode()
    if content_type:
        hdrs["Content-Type"] = content_type
    if bearer:
        hdrs["Authorization"] = "Bearer " + bearer
    if headers:
        hdrs.update(headers)
    req = urllib.request.Request(base + path, data=payload, headers=hdrs, method=method)
    try:
        resp = urllib.request.urlopen(req, timeout=30)
    except urllib.error.HTTPError as err:
        resp = err
    raw_body = resp.read()
    parsed = None
    if not raw:
        try:
            parsed = json.loads(raw_body.decode() or "null")
        except Exception:
            parsed = None
    return resp.status, resp.headers, raw_body if raw else parsed

def multipart(fields, files):
    boundary = "----ve" + uuid.uuid4().hex
    chunks = []
    for name, value in fields.items():
        chunks.append(
            ("--" + boundary + "\r\n"
             + 'Content-Disposition: form-data; name="' + name + '"\r\n\r\n'
             + str(value) + "\r\n").encode()
        )
    for name, filename, content, mime in files:
        chunks.append(
            ("--" + boundary + "\r\n"
             + 'Content-Disposition: form-data; name="' + name
             + '"; filename="' + filename + '"\r\n'
             + "Content-Type: " + mime + "\r\n\r\n").encode()
            + content + b"\r\n"
        )
    chunks.append(("--" + boundary + "--\r\n").encode())
    return b"".join(chunks), "multipart/form-data; boundary=" + boundary

st, _, body = request("/api/v1/auth/login", method="POST", body={
    "login": seed["admin_login"], "password": seed["admin_password"], "portal": "admin"
})
check(st == 200, "admin login")
admin = body["data"]["access_token"]

st, _, body = request("/api/v1/auth/login", method="POST", body={
    "login": seed["merchant_login"], "password": seed["merchant_password"],
    "portal": "merchant", "merchant": seed["merchant_public_id"]
})
check(st == 200, "merchant login")
merchant = body["data"]["access_token"]

st, _, body = request("/api/app/v1/auth/login", method="POST", body={
    "login": seed["consumer_login"], "password": seed["consumer_password"]
})
check(st == 200, "consumer login")
token = body["data"]["access_token"]

policy = {
    "enabled": True,
    "modes": [{
        "funding_party": "merchant",
        "budget_unit": "reward_units",
        "max_total_budget_units": 1000,
        "max_daily_budget_units": 100
    }],
    "min_reward_units": 1,
    "max_reward_units": 100,
    "min_watch_seconds": 1,
    "max_watch_seconds": 120,
    "max_daily_claim_limit": 20,
    "allow_repeat_reward": True
}
st, _, saved_policy = request(
    "/api/v1/admin/reward-campaign-policy/save", method="POST", bearer=admin,
    body={"merchant_public_id": seed["merchant_public_id"], "expected_revision": 0, "policy": policy}
)
check(st == 200 and (saved_policy.get("data") or {}).get("current"), "platform policy authorize")

media_bytes = open(seed["media_path"], "rb").read()
media_hash = hashlib.sha256(media_bytes).hexdigest()
check(media_hash == seed["media_hash"] and len(media_bytes) > 32, "fixture media readable")

st, _, draft = request("/api/v1/merchant/video-drafts/create", method="POST", bearer=merchant, body={
    "request_key": "http-video-21",
    "title": "闭环激励素材",
    "content_sha256": media_hash,
    "product_ids": []
})
check(st == 200 and (draft.get("data") or {}).get("id"), "merchant video draft create")
version_id = str(draft["data"]["id"])

upload_body, upload_type = multipart(
    {"version_id": version_id, "content_sha256": media_hash},
    [("video", "reward.mp4", media_bytes, "video/mp4")]
)
st, _, uploaded = request(
    "/api/v1/merchant/video-assets/upload", method="POST", bearer=merchant,
    data=upload_body, content_type=upload_type
)
check(st == 200, "merchant video upload")

meta_body, meta_type = multipart(
    {"version_id": version_id, "category_id": "1", "title": "闭环激励素材", "description": "隔离测试素材", "video_purpose": "reward"},
    []
)
st, _, meta = request(
    "/api/v1/merchant/video-drafts/metadata", method="POST", bearer=merchant,
    data=meta_body, content_type=meta_type
)
check(st == 200 and (meta.get("data") or {}).get("video_purpose") == "reward", "merchant video purpose reward", {"status": st, "body": meta})

st, _, submitted_video = request("/api/v1/merchant/video-reviews/submit", method="POST", bearer=merchant, body={
    "version_id": version_id, "request_key": "http-video-review-21"
})
check(st == 200 and (submitted_video.get("data") or {}).get("state") == "pending_review", "merchant video review submit", {"status": st, "body": submitted_video})

st, _, life = request("/api/v1/admin/video-lifecycle?version_id=" + version_id, bearer=admin)
review_id = str(((life or {}).get("data") or {}).get("item", {}).get("review_id") or "")
check(st == 200 and review_id.isdigit(), "admin video review readable")

st, _, decided_video = request("/api/v1/admin/video-reviews/decide", method="POST", bearer=admin, body={
    "review_id": review_id, "decision": "approved", "reason": ""
})
check(st == 200 and (decided_video.get("data") or {}).get("state") == "approved", "admin video review approve")

config = {
    "funding_party": "merchant",
    "budget_unit": "reward_units",
    "total_budget_units": 40,
    "daily_budget_units": 24,
    "reward_units": 8,
    "min_watch_seconds": 1,
    "daily_claim_limit": 5,
    "repeat_reward_enabled": True,
    "starts_at": time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(time.time() - 86400)),
    "ends_at": time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime(time.time() + 86400))
}
st, _, saved_campaign = request("/api/v1/merchant/reward-campaign/save", method="POST", bearer=merchant, body={
    "version_id": version_id,
    "campaign_id": None,
    "expected_revision": 0,
    "campaign_name": "闭环广告",
    "config": config
})
item = (saved_campaign.get("data") or {}).get("item") or {}
campaign_id = str(item.get("id") or "")
revision = item.get("revision")
check(st == 200 and campaign_id.isdigit() and isinstance(revision, int), "merchant campaign save")
seed["campaign_id"] = campaign_id
json.dump(seed, open(seed_path, "w"), ensure_ascii=False)
os.chmod(seed_path, 0o600)

st, _, submitted_ad = request("/api/v1/merchant/reward-campaign-reviews/submit", method="POST", bearer=merchant, body={
    "campaign_id": campaign_id, "config_revision": revision
})
check(st == 200 and ((submitted_ad.get("data") or {}).get("item") or {}).get("state") == "pending_review", "merchant campaign review submit")

st, _, decided_ad = request("/api/v1/admin/reward-campaign-reviews/decide", method="POST", bearer=admin, body={
    "merchant_id": seed["merchant_id"],
    "campaign_id": campaign_id,
    "config_revision": revision,
    "decision": "approved",
    "reason": "隔离测试通过"
})
check(st == 200 and ((decided_ad.get("data") or {}).get("item") or {}).get("state") == "approved", "admin campaign review approve")

st, _, applied = request("/api/v1/merchant/reward-campaign-funding/credit-apply", method="POST", bearer=merchant, body={
    "budget_unit": "reward_units", "amount": "24",
    "source_kind": "payment_proof", "source_ref": "http-pay-21",
    "evidence_note": "隔离测试凭证"
})
check(st == 200, "merchant credit apply")
credit_id = applied["data"]["id"]

st, _, decided = request("/api/v1/admin/reward-campaign-funding/credit-decide", method="POST", bearer=admin, body={
    "credit_id": credit_id, "decision": "approved", "reason": "隔离测试通过"
})
check(st == 200, "admin credit decide")

st, _, posted = request("/api/v1/admin/reward-campaign-funding/credit-post", method="POST", bearer=admin, body={
    "credit_id": credit_id
})
check(st == 200 and posted["data"].get("state") == "posted", "isolated http funding post")

st, _, accounts_before = request("/api/v1/merchant/reward-campaign-funding/accounts?page=1&page_size=20", bearer=merchant)
before_items = ((accounts_before or {}).get("data") or {}).get("items") or []
check(st == 200 and before_items, "merchant funding accounts after post")
available_before = int(before_items[0].get("available_units") or 0)
spent_before = int(before_items[0].get("spent_units") or 0)

st, _, started_ad = request("/api/v1/merchant/reward-campaign-lifecycle", method="POST", bearer=merchant, body={
    "campaign_id": campaign_id, "action": "start", "request_key": "http-life-start-21"
})
check(st == 200 and started_ad["data"].get("state") == "active", "merchant start campaign")

st, _, cat = request("/api/app/v1/reward-campaigns/catalog", bearer=token)
check(st == 200, "catalog http 200")
items = (cat or {}).get("data", {}).get("items") or []
check(any(str(i.get("campaign_id")) == campaign_id for i in items), "catalog lists funded campaign")

st, _, started = request(
    "/api/app/v1/reward-campaigns/watch/start", method="POST", bearer=token,
    body={"merchant_id": seed["merchant_id"], "campaign_id": campaign_id, "request_key": "httpstart01"}
)
check(st == 200, "watch start http 200")
session = started["data"]
play = session["play_path"]

st, hdrs, raw = request(play, raw=True, headers={"Range": "bytes=999999999-"})
check(st == 416, "invalid range returns 416")
st, _, early = request(
    "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"],
          "position_ms": 0, "sequence": 1, "state": "watching"}
)
check(st == 409 and (early or {}).get("code") == "MEDIA_ACCESS_REQUIRED", "416 does not grant media access")

st, hdrs, raw = request(play, raw=True)
check(st == 200, "full media 200")
check(hdrs.get("Accept-Ranges") == "bytes", "accept-ranges")
check("no-store" in (hdrs.get("Cache-Control") or ""), "cache-control no-store")
check(int(hdrs.get("Content-Length") or "0") == len(raw) and len(raw) > 32, "content-length matches body")
check(not hdrs.get("Content-Range"), "200 omits content-range")
check(hashlib.sha256(raw).hexdigest() == media_hash, "200 body matches uploaded media")

st, hdrs, raw = request(play, raw=True, headers={"Range": "bytes=0-15"})
check(st == 206, "partial media 206")
check((hdrs.get("Content-Range") or "").startswith("bytes 0-15/"), "206 content-range")
check(len(raw) == 16, "206 body length")

st, _, paused = request(
    "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"],
          "position_ms": 0, "sequence": 1, "state": "watching"}
)
check(st == 200, "first heartbeat")
time.sleep(0.9)
st, _, conflict = request(
    "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"],
          "position_ms": 80, "sequence": 1, "state": "watching"}
)
check(st == 409 and (conflict or {}).get("code") == "WATCH_SEQUENCE_CONFLICT", "same sequence different body conflicts")
st, _, replay_first = request(
    "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"],
          "position_ms": 0, "sequence": 1, "state": "watching"}
)
check(st == 200, "lost response retry keeps first heartbeat")

st, _, paused = request(
    "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"],
          "position_ms": 400, "sequence": 2, "state": "paused"}
)
check(st == 200 and paused["data"]["state"] == "paused", "pause heartbeat")
paused_ms = paused["data"]["valid_watch_ms"]
time.sleep(0.9)
st, _, still = request(
    "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"],
          "position_ms": 400, "sequence": 3, "state": "paused"}
)
check(st == 200 and still["data"]["valid_watch_ms"] == paused_ms, "http pause does not accumulate")

seq = 3
pos = 400
ready = None
for i, nxt in enumerate([1100, 1800, 2500], start=4):
    time.sleep(0.9)
    pos = nxt
    state = "ended" if nxt == 2500 else "watching"
    st, _, prog = request(
        "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
        body={"session_key": session["session_key"], "playback_token": session["playback_token"],
              "position_ms": pos, "sequence": i, "state": state}
    )
    check(st == 200, "heartbeat %d" % i)
    ready = prog["data"]
    seq = i

check(ready.get("state") == "ready", "http heartbeats reach ready")

st, _, replay = request(
    "/api/app/v1/reward-campaigns/watch/progress", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"],
          "position_ms": pos, "sequence": seq, "state": "ended"}
)
check(st == 200 and replay["data"]["valid_watch_ms"] == ready["valid_watch_ms"], "http heartbeat replay idempotent")

old_play = play
st, _, restored = request(
    "/api/app/v1/reward-campaigns/watch/start", method="POST", bearer=token,
    body={"merchant_id": seed["merchant_id"], "campaign_id": campaign_id, "request_key": "httpstart01"}
)
check(st == 200 and restored["data"].get("replayed") is True, "http reissue")
check(int(restored["data"].get("last_sequence") or 0) == seq, "reissue last sequence")
check(int(restored["data"].get("last_position_ms") or 0) == pos, "reissue last position")
check(restored["data"].get("can_claim") is True, "reissue ready claimable")
session = restored["data"]
play = session["play_path"]
st, _, raw = request(old_play, raw=True)
check(st == 401, "rotated playback token rejects old credential")
st, _, raw = request(play, raw=True)
check(st == 200, "rotated playback token works")

st, _, body = request("/api/app/v1/auth/login", method="POST", body={
    "login": seed["consumer_login"], "password": seed["consumer_password"]
})
check(st == 200, "second device login")
token_b = body["data"]["access_token"]
st, _, restored_b = request(
    "/api/app/v1/reward-campaigns/watch/start", method="POST", bearer=token_b,
    body={"merchant_id": seed["merchant_id"], "campaign_id": campaign_id, "request_key": "httpstart01"}
)
check(st == 200 and restored_b["data"].get("replayed") is True, "second device restores same session")
check(int(restored_b["data"].get("last_sequence") or 0) == seq, "second device keeps last sequence")
check(restored_b["data"].get("state") == "ready", "ready state restored on second device")
session = restored_b["data"]
play = session["play_path"]
token = token_b

st, _, claimed = request(
    "/api/app/v1/reward-campaigns/claim", method="POST", bearer=token,
    body={"session_key": session["session_key"], "playback_token": session["playback_token"]}
)
check(st == 200 and claimed["data"].get("credited") is True, "http claim credited")

st, _, account = request("/api/app/v1/contribution/account", bearer=token)
check(st == 200 and int(((account or {}).get("data") or {}).get("balance_units") or 0) == 8, "contribution ledger credited")
st, _, entries = request("/api/app/v1/contribution/entries?page=1&page_size=20", bearer=token)
entry_items = ((entries or {}).get("data") or {}).get("items") or []
check(st == 200 and any(int(i.get("delta_units") or 0) == 8 for i in entry_items), "contribution entries include reward")

st, _, accounts_after = request("/api/v1/merchant/reward-campaign-funding/accounts?page=1&page_size=20", bearer=merchant)
after_items = ((accounts_after or {}).get("data") or {}).get("items") or []
check(
    st == 200 and after_items
    and int(after_items[0].get("spent_units") or 0) == spent_before + 8
    and int(after_items[0].get("available_units") or 0) == available_before - 8,
    "funding consumed after claim"
)

st, _, records = request("/api/app/v1/reward-campaigns/records", bearer=token)
check(st == 200 and (records["data"]["total"] >= 1), "records include merchant campaign claim")

st, _, stats = request("/api/v1/admin/reward-campaign-stats?from=2000-01-01%2000:00:00&to=2099-01-01%2000:00:00&page=1&page_size=20", bearer=admin)
check(st == 200, "admin stats")
rows = stats["data"]["items"]
row = next(r for r in rows if str(r["campaign_id"]) == campaign_id)
check(int(row.get("paid_reward_units") or 0) == 8, "stats paid reward units")
check(int(row.get("claims") or 0) >= 1, "stats claims")

st, _, started2 = request(
    "/api/app/v1/reward-campaigns/watch/start", method="POST", bearer=token,
    body={"merchant_id": seed["merchant_id"], "campaign_id": campaign_id, "request_key": "httpstart02"}
)
check(st == 200, "second start after claim")
session2 = started2["data"]
play2 = session2["play_path"]
st, _, _ = request("/api/app/v1/auth/logout", method="POST", bearer=token)
check(st == 200, "consumer logout")
st, _, raw = request(play2, raw=True)
check(st == 401, "logout invalidates playback token")

st, _, body = request("/api/app/v1/auth/login", method="POST", body={
    "login": seed["consumer_login"], "password": seed["consumer_password"]
})
token = body["data"]["access_token"]
st, _, raw = request("/api/app/v1/reward-campaigns/content?playback_token=" + ("0"*64), raw=True)
check(st == 401, "wrong playback token")

st, _, denied_admin = request("/api/app/v1/reward-campaigns/catalog", bearer=admin)
check(st == 401, "admin token cannot use consumer catalog")

print("TOTAL", count)
open(os.environ["SESSION_OUT"], "w").write(session2["session_key"])
