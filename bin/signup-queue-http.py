"""HTTP assertions invoked by signup-queue-test.php against the loopback CI fixture."""
import html
import http.cookiejar
import json
import os
import re
import sys
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, ProxyHandler

base = os.environ["FITNESS_TEST_URL"].rstrip("/")
if os.environ.get("FITNESS_QUEUE_FIXTURE") != "1" or urlsplit(base).hostname != "127.0.0.1":
    sys.exit("This test requires a loopback queue fixture")
browser = build_opener(ProxyHandler({}), HTTPCookieProcessor(http.cookiejar.CookieJar()))


def request(path, fields=None, status=200):
    assert path.startswith("/") and not path.startswith("//"), path
    data = None if fields is None else urlencode(fields).encode()
    try:
        response = browser.open(base + path, data=data, timeout=10)
    except HTTPError as error:
        response = error
    with response:
        assert response.status == status, (path, response.status, status)
        return html.unescape(response.read().decode()), response.headers


def csrf(page):
    return re.search(r'name="csrf" value="([a-f0-9]+)"', page)[1]


def link(page, label):
    match = re.search(r'<a href="([^"]+)">' + label + r'</a>', page)
    return match[1] if match else None


def row_ids(page):
    return [int(value) for value in re.findall(r'name="request_id" value="(\d+)"', page)]


fixture = json.load(sys.stdin)
admin = "/admin/index.php"
login, _ = request(admin)
panel, _ = request(admin, {"operation": "login", "csrf": csrf(login),
                           "password": os.environ["FITNESS_TEST_ADMIN_PASSWORD"]})
token = csrf(panel)
expected = list(map(int, fixture["ids"]))
pages = [expected[:50], expected[50:100], expected[100:]]
page, _ = request(admin + "?" + urlencode({"slot": fixture["slot"], "state": "pending"}))
assert link(page, "上一页") is None
for index, ids in enumerate(pages):
    if index:
        page, _ = request(link(page, "下一页"))
    assert row_ids(page) == ids, ("forward page", index)
assert link(page, "下一页") is None
for index in (1, 0):
    page, _ = request(link(page, "上一页"))
    assert row_ids(page) == pages[index], ("backward page", index)
assert link(page, "上一页") is None

alert_ids = list(map(int, fixture["alert_ids"]))
alert_label = "HTTP 告警验收"
alert_url = link(page, alert_label)
alert_page, _ = request(alert_url)
assert row_ids(alert_page) == alert_ids
decision = {"operation": "review_service", "decision": "rejected", "csrf": token}
alert_page, _ = request(alert_url, {**decision, "request_id": alert_ids[-1]})
assert link(alert_page, alert_label) == alert_url, "19 pending, but the oldest is still 24 hours old"
alert_page, _ = request(alert_url, {**decision, "request_id": alert_ids[0]})
assert link(alert_page, alert_label) is None, "resolved slot still has a backlog alert"
assert row_ids(alert_page) == alert_ids[1:-1]
assert link(alert_page, "队列验收"), "clearing one alert cleared an unrelated slot"

service = "/service.php?kind=event"
form, _ = request(service)
form_id = re.search(r'name="form_id" value="([a-f0-9]+)"', form)[1]
apply = {"operation": "apply", "slot_id": fixture["alert_slot"], "form_id": form_id}
receipts = []
for index in range(10):
    result, _ = request(service, {**apply, "applicant": f"HTTP quota {index}"})
    receipts.append(re.search(r'<strong>([a-f0-9]{48})</strong>', result)[1])
assert len(set(receipts)) == 10
_, headers = request(service, {**apply, "applicant": "HTTP overflow"}, status=429)
assert 1 <= int(headers["Retry-After"]) <= 600
retry, _ = request(service, {**apply, "applicant": "HTTP quota 0"})
assert receipts[0] in retry
lookup, _ = request(service, {"operation": "lookup", "lookup": receipts[0]})
assert "待审核" in lookup
after, _ = request(alert_url)
assert len(row_ids(after)) == len(alert_ids) - 2 + 10
assert "HTTP overflow" not in after
print("PASS HTTP 429 and Retry-After, receipt retry/lookup, forward/backward pages and slot-specific alert clearance")
