import json
import os
import sys
import tempfile
import uuid
from datetime import date, timedelta
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from smoke import ORIGIN
from supply_roles import sign_in


fixture = json.load(sys.stdin)
owner = sign_in(fixture["email"], fixture["password"])
courier = sign_in(fixture["courier_email"], fixture["password"])
driver = courier.session()
suffix = uuid.uuid4().hex[:8]
day = (date(2080, 1, 1) + timedelta(days=int(suffix, 16) % 3100)).isoformat()
route = ORIGIN + "/#/logistics?date=" + day
scope = dict(courier=driver["id"], date=day)
clinic = owner.request("clinic", dict(name="QA отметка без ответа " + suffix))["id"]
branch = owner.request("clinic-branch", dict(clinic=clinic, name="QA филиал", address="Проверочная улица, 73",
                                            contact="QA контакт"))["id"]
visit = owner.request("logistics-new", dict(clinic=clinic, branch=branch, kind="pickup", visit_date=day,
                                          window_from="10:00", window_to="12:00", shipment_count=1,
                                          shipment_contents=["QA слепок"]))["id"]
owner.request("logistics-status", dict(id=visit, status="scheduled", courier_id=driver["id"]))
plan = owner.request("courier-route", **scope)
owner.request("courier-publish", dict(scope, validator=plan["validator"], points=[visit]))
courier.request("courier-action", dict(id=visit, step="depart"))
courier.request("courier-action", dict(id=visit, step="arrive"))

options = {"headless": True}
if channel := os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"] = channel
if address := os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"] = [f"--host-resolver-rules=MAP {urlsplit(ORIGIN).hostname} {address}"]


def browser_sign_in(context):
    session = context.request.get(ORIGIN + "/api.php?action=session").json()
    if session["user"] is None:
        login = context.request.post(ORIGIN + "/api.php?action=login",
            headers={"X-CSRF-Token": session["csrf"], "X-Request-Id": str(uuid.uuid4())},
            data=dict(email=fixture["courier_email"], password=fixture["password"]))
        assert login.ok, login.status
    else:
        assert session["user"]["id"] == driver["id"]


action_key = "dental-courier:" + driver["id"] + ":pending:"
def pending_rows(page):
    return page.evaluate("""key => Object.keys(localStorage).filter(k=>k.startsWith(key))
        .map(k=>JSON.parse(localStorage.getItem(k))).sort((a,b)=>a.sequence-b.sequence)""",action_key)

def wait_empty(page):
    page.wait_for_function("key=>!Object.keys(localStorage).some(k=>k.startsWith(key))",arg=action_key,timeout=20000)


def pickup_notices():
    return [row["id"] for row in owner.request("notifications")["rows"]
            if row["type"] == "logistics_picked_up" and row["reference_id"] == visit]


with tempfile.TemporaryDirectory(prefix="dental-courier-",ignore_cleanup_errors=True) as profile, sync_playwright() as playwright:
    context = playwright.chromium.launch_persistent_context(profile, **options)
    browser_sign_in(context)
    page = context.pages[0]
    page.goto(route, wait_until="domcontentloaded")
    page.get_by_role("button", name="Сохранить для работы без сети").click()
    expect(page.get_by_text("Маршрут сохранён на этом устройстве на 12 часов.")).to_be_visible(timeout=20000)

    sent = []

    def drop_committed_response(intercepted):
        stored = pending_rows(page)[0]
        response = intercepted.fetch()
        sent.append((response.status, intercepted.request.headers["x-request-id"], intercepted.request.post_data_json, stored))
        intercepted.abort("connectionreset")

    page.route("**/api.php?action=courier-action", drop_committed_response)
    page.get_by_role("button", name="Забрал", exact=True).click()
    expect(page.get_by_role("button", name="Повторить отправку отметки")).to_be_visible()
    pending = pending_rows(page)[0]
    assert pending and pending["data"]["id"] == visit
    first = owner.request("logistics-item", id=visit)
    assert first["status"] == "picked_up"
    assert sent == [(200, pending["requestId"], pending["data"], pending)], sent
    notices = pickup_notices()
    assert len(notices) == 1
    context.close()

    context = playwright.chromium.launch_persistent_context(profile, offline=True, **options)
    page = context.pages[0]
    page.goto(route, wait_until="domcontentloaded")
    expect(page.get_by_text("Сохранённый маршрут на", exact=False)).to_be_visible(timeout=15000)
    expect(page.get_by_text("QA отметка без ответа " + suffix, exact=False)).to_be_visible()
    assert pending_rows(page)==[pending]
    expect(page.get_by_text("Ожидает отправки",exact=False).first).to_be_visible()
    expect(page.get_by_role("button",name="Забрал",exact=True)).to_have_count(0)
    browser_sign_in(context)
    resent=[]
    page.on("request",lambda req: resent.append(req.url) if "action=courier-action" in req.url else None)
    with page.expect_response(lambda r:"action=courier-receipt" in r.url) as received:
        context.set_offline(False)
    response=received.value
    assert response.ok and pending["requestId"] in response.url and response.json()["state"]=="received"
    wait_empty(page)
    assert not resent
    expect(page.get_by_text("Подтверждено сервером · 1")).to_be_visible()
    context.close()

replayed = owner.request("logistics-item", id=visit)
assert replayed["status"] == "picked_up" and replayed["events"] == first["events"]
assert replayed["shipment_events"] == first["shipment_events"]
assert [row["action"] for row in replayed["shipment_events"]] == ["collect"]
assert pickup_notices() == notices
print("OK: offline reopen, original receipt found without another POST after a lost response, one transfer and one notification")
