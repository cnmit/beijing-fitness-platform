"""Exercise the draft workflow with a fresh, isolated database."""
import http.cookiejar
import html
import json
import os
import re
import urllib.error
import urllib.parse
import urllib.request
import uuid
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

BASE = os.environ.get("FITNESS_TEST_URL", "http://127.0.0.1:3000")
TOKEN = os.environ["FITNESS_TEST_TOKEN"]
PASSWORD = os.environ["FITNESS_TEST_ADMIN_PASSWORD"]
OPENER = urllib.request.build_opener(
    urllib.request.ProxyHandler({}),
    urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
)


def request(path, method="GET", payload=None, token=None, status=200, form=False):
    headers = {}
    if token:
        headers["Authorization"] = "Bearer " + token
    data = None
    if payload is not None:
        if form:
            data = urllib.parse.urlencode(payload).encode()
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        else:
            data = json.dumps(payload).encode()
            headers["Content-Type"] = "application/json"
    req = urllib.request.Request(BASE + path, data=data, headers=headers, method=method)
    try:
        response = OPENER.open(req, timeout=10)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        body = response.read().decode()
        assert response.status == status, (path, response.status, body[:200])
        return html.unescape(body) if not path.startswith("/api.php") else body


def csrf(html):
    return re.search(r'name="csrf" value="([a-f0-9]+)"', html).group(1)


for page in ("/", "/events.html", "/venues.html", "/guidance.html", "/coaches.html",
             "/ranking.html", "/signup.html"):
    assert "原站演示内容" in request(page), page

categories = "/api.php?resource=categories"
articles = "/api.php?resource=articles"
request(categories, status=401)
request(categories, token="x" * 48, status=401)
category = json.loads(request(categories, token=TOKEN))[0]["id"]
title = "自动化验收 " + uuid.uuid4().hex
fields = {"category_id": category, "title": title, "body": "隔离验收记录",
          "media_kind": "link", "media_url": "https://example.org/"}
draft = json.loads(request(articles, "POST", fields, TOKEN, status=201))
assert draft["state"] == "draft" and draft["is_demo"] == 1
article = articles + "&id=" + str(draft["id"])
assert title not in request("/")
request(article, "PATCH", {"action": "publish", "version": 1}, TOKEN, status=403)
edited = json.loads(request(article, "PATCH", {**fields, "version": 1, "body": "改版验收"}, TOKEN))
assert edited["version"] == 2
request(article, "PATCH", {"action": "submit", "version": 1}, TOKEN, status=409)
pending = json.loads(request(article, "PATCH", {"action": "submit", "version": 2}, TOKEN))
assert pending["state"] == "pending" and title not in request("/")
assert json.loads(request(article, token=TOKEN))["version"] == 3

admin = "/admin/index.php"
login_page = request(admin)
assert "审核员密码" in login_page
request(admin, "POST", {"operation": "publish", "csrf": "invalid"}, status=403, form=True)
session = request(admin, "POST", {"operation": "login", "csrf": csrf(login_page),
                                 "password": PASSWORD}, form=True)
token = csrf(session)
request(admin, "POST", {"operation": "publish", "csrf": token, "id": draft["id"], "version": 3}, form=True)
home = request("/")
assert title in home and "演示数据（未核验）" in home and "改版验收" in home
request(admin, "POST", {"operation": "withdraw", "csrf": token, "id": draft["id"], "version": 4}, form=True)
assert title not in request("/")
request(admin, "POST", {"operation": "settings", "csrf": token, "hero_title": title}, form=True)
assert title in request("/")
request(admin, "POST", {"operation": "settings", "csrf": token}, form=True)
assert title not in request("/")
print("PASS: legacy routes, API auth, draft/edit/review, stale version, CSRF, publish/withdraw, and site settings")

for kind in ("event", "venue", "party"):
    slot_title = "隔离业务验收 " + uuid.uuid4().hex
    future = datetime.now(ZoneInfo("Asia/Shanghai")) + timedelta(days=3)
    slot = {"operation": "create_slot", "csrf": token, "kind": kind,
            "title": slot_title, "starts_at": future.strftime("%Y-%m-%dT%H:%M"), "capacity": 1}
    if kind == "venue":
        venue_name = "隔离场馆资源验收 " + uuid.uuid4().hex
        panel = request(admin, "POST", {"operation": "create_venue", "csrf": token,
                                       "venue_name": venue_name}, form=True)
        venue_id = re.search(r'<option value="([0-9]+)">' + venue_name, panel).group(1)
        end = (future + timedelta(hours=1)).strftime("%Y-%m-%dT%H:%M")
        slot.update(venue_id=venue_id, ends_at=end)
        request(admin, "POST", {**slot, "ends_at": slot["starts_at"]}, form=True, status=422)
    request(admin, "POST", slot, form=True)
    if kind == "venue":
        request(admin, "POST", {**slot, "title": slot_title + " 重叠"}, form=True, status=409)
        adjacent = {**slot, "title": slot_title + " 相邻", "starts_at": end,
                    "ends_at": (future + timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M")}
        request(admin, "POST", adjacent, form=True)
        assert venue_name in request("/service.php?kind=venue")
    service = "/service.php?kind=" + kind
    slot_id = re.search(r'<option value="(\d+)">' + slot_title, request(service)).group(1)
    codes = []
    for person in ("隔离验收业务甲", "隔离验收业务乙"):
        page = request(service, "POST", {"operation": "apply", "slot_id": slot_id,
                                         "applicant": person}, form=True)
        codes.append(re.search(r"<strong>([a-f0-9]{48})</strong>", page).group(1))
    replay = request(service, "POST", {"operation": "apply", "slot_id": slot_id,
                                     "applicant": "隔离验收业务甲"}, form=True)
    assert codes[0] in replay
    page = request(admin)
    request_ids = [re.search(r'name="request_id" value="(\d+)">\s*'
                             r'<input type="hidden" name="operation" value="review_service">\s*'
                             r'<p>' + slot_title + " · " + person, page).group(1)
                   for person in ("隔离验收业务甲", "隔离验收业务乙")]
    decision = {"operation": "review_service", "csrf": token, "decision": "approved"}
    request(admin, "POST", {**decision, "request_id": request_ids[0]}, form=True)
    request(admin, "POST", {**decision, "request_id": request_ids[1]}, form=True, status=409)
    lookup = {"operation": "lookup", "lookup": codes[0]}
    assert "已通过" in request(service, "POST", lookup, form=True)
    request(admin, "POST", {**decision, "decision": "cancelled",
                            "request_id": request_ids[0]}, form=True)
    assert "已取消" in request(service, "POST", lookup, form=True)
    request(admin, "POST", {**decision, "request_id": request_ids[1]}, form=True)
    if kind in ("event", "party"):
        event = {"csrf": token, "request_id": request_ids[1]}
        result = {**event, "operation": "event_result", "result_text": "完成验收"}
        request(admin, "POST", result, status=409, form=True)
        request(admin, "POST", {**event, "operation": "event_checkin"}, form=True)
        request(admin, "POST", result, form=True)
        receipt = request(service, "POST", {"operation": "lookup", "lookup": codes[1]}, form=True)
        assert "已签到" in receipt and "完成验收" in receipt
        request(admin, "POST", {**decision, "decision": "cancelled", "request_id": request_ids[1]},
                status=409, form=True)
    if kind == "party":
        assert slot_title not in request("/service.php?kind=event")
        assert "活动报名与查询" in request("/programs.php?channel=party")
print("PASS: event, venue and party intake, capacity, cancellation, attendance and results")

coach_name = "隔离指导员验收 " + uuid.uuid4().hex
profile = {"operation": "save_coach", "csrf": token, "public_name": coach_name,
           "district": "海淀区", "specialty": "隔离验收"}
request(admin, "POST", profile, form=True)
assert coach_name not in request("/coaches.html")
admin_page = request(admin)
coach_id = re.search(r"<summary>" + coach_name + r".*?</summary>.*?name=\"coach_id\" value=\"(\d+)\"",
                     admin_page, flags=re.S).group(1)
points = {"operation": "record_points", "csrf": token, "coach_id": coach_id,
          "reference_code": "service-001", "reason": "隔离验收", "delta": 12}
request(admin, "POST", points, form=True)
request(admin, "POST", points, status=409, form=True)
assert coach_name not in request("/ranking.html")
request(admin, "POST", {**profile, "coach_id": coach_id, "active": "1"}, form=True)
assert coach_name in request("/coaches.html")
assert coach_name + " · 海淀区 · 12 分" in request("/ranking.html")
request(admin, "POST", {**points, "reference_code": "reversal-001", "delta": -2}, form=True)
assert coach_name + " · 海淀区 · 10 分" in request("/ranking.html")
assert "海淀区　1 人" in request(admin)
actions = json.loads(request("/actions/categories.php", token=TOKEN))
assert actions[0]["id"] == category
assert "已发布" not in request("/actions/articles.php?id=" + str(draft["id"]), token=TOKEN)
assert json.loads(request("/actions/articles.php?id=" + str(draft["id"]), token=TOKEN))["state"] == "draft"
endpoint = "/actions/articles.php"
action_draft = json.loads(request(endpoint, "POST", {**fields, "title": title + " Actions"}, TOKEN, status=201))
action_resource = endpoint + "?id=" + str(action_draft["id"])
request(action_resource, "PATCH", {"action": "publish", "version": 1}, TOKEN, status=403)
action_pending = json.loads(request(action_resource, "PATCH", {"action": "submit", "version": 1}, TOKEN))
assert action_pending["state"] == "pending" and title + " Actions" not in request("/")
entry = "/assignment.php"
assignment_title = "隔离派单验收 " + uuid.uuid4().hex
page = request(admin, "POST", {"operation": "assignment_create", "csrf": token, "coach_id": coach_id,
               "assignment_title": assignment_title, "assignment_details": "隔离验收",
               "scheduled_at": future.strftime("%Y-%m-%dT%H:%M")}, form=True)
code = re.search(r"<strong>([a-f0-9]{48})</strong>", page).group(1)
assert code not in request(admin)
request(entry, "POST", {"operation": "lookup", "code": "0" * 48}, form=True, status=404)
assert "已接单" in request(entry, "POST", {"operation": "accept", "code": code}, form=True)
assert "待确认" in request(entry, "POST", {"operation": "report", "code": code, "report": "隔离服务记录"}, form=True)
request(entry, "POST", {"operation": "decline", "code": code}, status=409, form=True)
job_id = re.search(r'name="assignment_id" value="([0-9]+)">\s*<p>' + assignment_title, request(admin)).group(1)
request(admin, "POST", {"operation": "assignment_complete", "csrf": token, "assignment_id": job_id}, form=True)
assert "已完成" in request(entry, "POST", {"operation": "lookup", "code": code}, form=True)
print("PASS: coach dispatch, single-display code, acceptance, report, closure and Actions endpoints")
request(admin, "POST", {**profile, "coach_id": coach_id}, form=True)
assert coach_name not in request("/coaches.html")
assert coach_name not in request("/ranking.html")
print("PASS: coach profile publication, points ledger, duplicate prevention, reversal and district totals")

district_password = os.getenv("FITNESS_TEST_DISTRICT_PASSWORD")
if district_password:
    district = "/admin/district.php"
    login = request(district)
    panel = request(district, "POST", {"operation": "login", "csrf": csrf(login),
                    "username": "isolated-qa-district", "password": district_password}, form=True)
    district_token = csrf(panel)
    assert "朝阳区工作人员" in panel and coach_name not in panel
    attempt = {**profile, "csrf": district_token, "coach_id": coach_id, "active": "1"}
    request(district, "POST", attempt, status=404, form=True)
    request(district, "POST", {**points, "csrf": district_token}, status=404, form=True)
    district_coach = "隔离指导员验收 " + uuid.uuid4().hex
    page = request(district, "POST", {**profile, "csrf": district_token, "public_name": district_coach,
                                     "active": "1"}, form=True)
    assert district_coach in page and district_coach not in request("/coaches.html")
    request(district, "POST", {"operation": "assignment_create", "csrf": district_token,
                              "coach_id": coach_id, "assignment_title": "越区验收",
                              "assignment_details": "隔离验收",
                              "scheduled_at": future.strftime("%Y-%m-%dT%H:%M")},
            status=404, form=True)
    request(district, "POST", {"operation": "assignment_complete", "csrf": district_token,
                              "assignment_id": job_id}, status=409, form=True)

    assert "高校 AI 体育" in request("/programs.php?channel=university")
    print("PASS: district login, cross-district read and write isolation, review gate and university catalog")
