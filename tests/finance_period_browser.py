"""A separate synthetic lab. Read its owner credentials and lab ID from stdin."""
import json
import os
import sys
import uuid
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN
from supply_roles import sign_in

fixture=json.load(sys.stdin)
assert fixture["email"].endswith("@example.test")
owner=sign_in(fixture["email"],fixture["password"])
assert owner.session()["lab_id"]==fixture["lab"]
clinic=owner.request("clinic",dict(name="Клиника «Линия» · "+uuid.uuid4().hex[:5]))["id"]
period={"clinic":clinic,"from":"2025-10-01","to":"2025-10-31"}
def read():
    return owner.request("reconciliation",**period)
def payment(number):
    return dict(clinic=clinic,amount="3000",method="bank",received_on="2025-10-31",reference="Выписка "+str(number))
def save(number):
    data=payment(number)
    version=owner.request("receipt-plan",data)["version"]
    owner.request("receipt-confirm",dict(data,version=version))
save(1)
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
with sync_playwright() as pw:
    browser=pw.chromium.launch(**options)
    ctx=browser.new_context(viewport=dict(width=1366,height=850),locale="ru-RU")
    session=ctx.request.get(ORIGIN+"/api.php?action=session").json()
    response=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=fixture["email"],password=fixture["password"]),
        headers={"X-CSRF-Token":session["csrf"],"X-Request-Id":str(uuid.uuid4())})
    assert response.ok
    p=ctx.new_page()
    p.set_default_timeout(12000)
    p.goto(ORIGIN+"/#/finance/reconciliation?clinic="+clinic+"&from=2025-10-01&to=2025-10-31")
    panel=p.get_by_role("region",name="Закрытие периода")
    def act(opening=False):
        panel.get_by_role("button",name="Открыть для исправления" if opening else "Закрыть месяц",exact=True).click()
        dialog=p.get_by_role("dialog")
        dialog.get_by_label("Причина открытия" if opening else "Основание закрытия").fill(
            "Получена дополнительная выписка" if opening else "Выписка сверена")
        dialog.get_by_role("button",name="Открыть период" if opening else "Подтвердить закрытие").click()
        expect(panel).to_contain_text("Периоды открыты" if opening else "Закрыто по 31.10.2025",timeout=12000)
    act()
    assert int(read()["closing"])==-300000
    owner.request("receipt-plan",payment(2),expect=409)
    act(True)
    save(2)
    p.reload()
    act()
    assert int(read()["closing"])==-600000
    panel.get_by_role("button",name="История",exact=True).click()
    expect(panel).to_contain_text("Получена дополнительная выписка")
    assert len(read()["period"]["history"])==3
    expect(p.get_by_role("table",name="Операции за период").get_by_text("Внесено",exact=False)).to_have_count(2)
    if folder:=os.environ.get("DENTAL_EVIDENCE"):
        p.get_by_role("region",name="Акт сверки").screenshot(path=str(Path(folder)/"Dental-period-history.png"))
    p.set_viewport_size(dict(width=390,height=844))
    expect(panel.get_by_role("button",name="Открыть для исправления")).to_be_visible()
    assert p.evaluate("document.documentElement.scrollWidth<=window.innerWidth")
    browser.close()
    print("Period UI verified: close, rejected late posting, reopen, second bank receipt, reclose and 3 audit decisions.")
