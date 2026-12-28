#!/usr/bin/env python3
import hashlib, json, os, time, urllib.error, urllib.request, uuid

base = os.environ["HTTP_BASE"]
seed_path = os.environ["SEED_OUT"]
seed = json.load(open(seed_path))

def request(path, method="GET", body=None, bearer=None, data=None, content_type=None):
    hdrs = {"Accept": "application/json"}
    payload = data
    if body is not None:
        hdrs["Content-Type"] = "application/json"
        payload = json.dumps(body).encode()
    if content_type:
        hdrs["Content-Type"] = content_type
    if bearer:
        hdrs["Authorization"] = "Bearer " + bearer
    req = urllib.request.Request(base + path, data=payload, headers=hdrs, method=method)
    try:
        resp = urllib.request.urlopen(req, timeout=30)
    except urllib.error.HTTPError as err:
        resp = err
    raw = resp.read()
    parsed = json.loads(raw.decode() or "null")
    if resp.status != 200:
        raise SystemExit("SETUP_FAIL " + path + " " + str(resp.status) + " " + raw.decode()[:400])
    return parsed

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

admin = request("/api/v1/auth/login", method="POST", body={
    "login": seed["admin_login"], "password": seed["admin_password"], "portal": "admin"
})["data"]["access_token"]
merchant = request("/api/v1/auth/login", method="POST", body={
    "login": seed["merchant_login"], "password": seed["merchant_password"],
    "portal": "merchant", "merchant": seed["merchant_public_id"]
})["data"]["access_token"]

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
request(
    "/api/v1/admin/reward-campaign-policy/save", method="POST", bearer=admin,
    body={"merchant_public_id": seed["merchant_public_id"], "expected_revision": 0, "policy": policy}
)

media_bytes = open(seed["media_path"], "rb").read()
media_hash = hashlib.sha256(media_bytes).hexdigest()
draft = request("/api/v1/merchant/video-drafts/create", method="POST", bearer=merchant, body={
    "request_key": "browser-video-21",
    "title": "浏览器激励素材",
    "content_sha256": media_hash,
    "product_ids": []
})
version_id = str(draft["data"]["id"])
upload_body, upload_type = multipart(
    {"version_id": version_id, "content_sha256": media_hash},
    [("video", seed.get("media_name") or "reward.mp4", media_bytes, seed.get("media_mime") or "video/mp4")]
)
request("/api/v1/merchant/video-assets/upload", method="POST", bearer=merchant, data=upload_body, content_type=upload_type)
meta_body, meta_type = multipart(
    {"version_id": version_id, "category_id": "1", "title": "浏览器激励素材", "description": "隔离测试素材", "video_purpose": "reward"},
    []
)
request("/api/v1/merchant/video-drafts/metadata", method="POST", bearer=merchant, data=meta_body, content_type=meta_type)
request("/api/v1/merchant/video-reviews/submit", method="POST", bearer=merchant, body={
    "version_id": version_id, "request_key": "browser-video-review-21"
})
life = request("/api/v1/admin/video-lifecycle?version_id=" + version_id, bearer=admin)
review_id = str(life["data"]["item"]["review_id"])
request("/api/v1/admin/video-reviews/decide", method="POST", bearer=admin, body={
    "review_id": review_id, "decision": "approved", "reason": ""
})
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
saved = request("/api/v1/merchant/reward-campaign/save", method="POST", bearer=merchant, body={
    "version_id": version_id,
    "campaign_id": None,
    "expected_revision": 0,
    "campaign_name": "浏览器广告",
    "config": config
})
item = saved["data"]["item"]
campaign_id = str(item["id"])
revision = item["revision"]
seed["campaign_id"] = campaign_id
json.dump(seed, open(seed_path, "w"), ensure_ascii=False)
os.chmod(seed_path, 0o600)
request("/api/v1/merchant/reward-campaign-reviews/submit", method="POST", bearer=merchant, body={
    "campaign_id": campaign_id, "config_revision": revision
})
request("/api/v1/admin/reward-campaign-reviews/decide", method="POST", bearer=admin, body={
    "merchant_id": seed["merchant_id"],
    "campaign_id": campaign_id,
    "config_revision": revision,
    "decision": "approved",
    "reason": "隔离测试通过"
})
applied = request("/api/v1/merchant/reward-campaign-funding/credit-apply", method="POST", bearer=merchant, body={
    "budget_unit": "reward_units", "amount": "24",
    "source_kind": "payment_proof", "source_ref": "browser-pay-21",
    "evidence_note": "隔离测试凭证"
})
credit_id = applied["data"]["id"]
request("/api/v1/admin/reward-campaign-funding/credit-decide", method="POST", bearer=admin, body={
    "credit_id": credit_id, "decision": "approved", "reason": "隔离测试通过"
})
request("/api/v1/admin/reward-campaign-funding/credit-post", method="POST", bearer=admin, body={
    "credit_id": credit_id
})
request("/api/v1/merchant/reward-campaign-lifecycle", method="POST", bearer=merchant, body={
    "campaign_id": campaign_id, "action": "start", "request_key": "browser-life-start-21"
})
print("SETUP_OK", campaign_id)
