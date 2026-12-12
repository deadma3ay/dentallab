"""Courier incident checks, with an isolated account supplied on stdin."""
import json
import os
import sys
import tempfile
import uuid
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

fixture=json.load(sys.stdin)
assert fixture["email"].endswith("@example.test")
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
def button(root,name):
    return root.get_by_role("button",name=name,exact=True)
with tempfile.TemporaryDirectory(prefix="incident-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1366,height=850) if role=="email" else dict(width=390,height=844),locale="ru-RU")
        token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
        def post(action,**data):
            response=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert response.ok,(action,response.status)
            return response.json()
        post("login", email=fixture[role],password=fixture["password"])
        auth=ctx.request.get(ORIGIN+"/api.php?action=session").json()
        token=auth["csrf"]
        assert auth["user"]["lab_id"]==fixture["lab"] and (role!="email" or auth["user"]["journal"])
        p=ctx.new_page()
        p.set_default_timeout(10000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,post
    def read(p,action):
        r=p.context.request.get(ORIGIN+"/api.php?action="+action)
        assert r.ok
        return r.json()
    owner,post=login("email")
    from datetime import datetime, timezone, timedelta
    def get(action,**values):
        from urllib.parse import urlencode
        return read(owner,action+"&"+urlencode(values))

    driver,act=login("courier_email")
    courier=read(driver,"session")["user"]["id"]
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    clinic=post("clinic",name="Проверка отправлений "+uuid.uuid4().hex[:6])["id"]
    branch=post("clinic-branch",clinic=clinic,name="Центральный",address="Тестовая, 1",contact="Регистратура")["id"]
    visit=post("logistics-new",clinic=clinic,branch=branch,kind="pickup",visit_date=day,
               window_from="08:00",window_to="20:00",shipment_count=2,shipment_contents=["Слепок А","Слепок Б"])["id"]
    post("logistics-status",id=visit,status="scheduled",courier_id=courier)
    scope=dict(courier=courier,date=day)
    plan=get("courier-route",**scope)
    post("courier-publish",**scope,validator=plan["validator"],points=[p["id"] for p in plan["points"]])
    for step in ("depart","arrive"):
        act("courier-action",id=visit,step=step)
    def state():
        return get("logistics-item",id=visit)
    a,b=[place["id"] for place in state()["shipments"]]
    act("courier-action",id=visit,step="collect",shipment_ids=[a,b])
    driver.goto(ORIGIN+"/#/logistics?date="+day,wait_until="domcontentloaded")
    button(driver,"Сохранить для работы без сети").click()
    expect(driver.get_by_text("Маршрут сохранён на этом устройстве на 12 часов.")).to_be_visible(timeout=20000)
    driver.context.set_offline(True)
    form=driver.locator("details").filter(has_text="Сообщить об утрате или повреждении").last
    form.locator("summary").click()
    form.get_by_role("combobox").nth(0).click()
    driver.get_by_role("option").filter(has_text="Место 2").click()
    form.get_by_role("combobox").nth(1).click()
    driver.get_by_role("option",name="Утрата").click()
    form.get_by_label("Обстоятельства").fill("Второй коробки нет при сверке")
    button(form,"Сообщить об инциденте").click()
    expect(driver.get_by_text("Утрата · передача остановлена").last).to_be_visible()
    assert driver.evaluate("document.documentElement.scrollWidth<=innerWidth")
    driver.screenshot(path=folder/"Dental-incident-mobile.png",full_page=True)
    assert not state()["incidents"]
    driver.context.set_offline(False)
    driver.wait_for_function("() => !Object.keys(localStorage).some(k=>k.includes(':pending:'))",timeout=20000)
    row=state()
    assert len(row["incidents"])==1 and row["shipments"][1]["holder_id"]==courier
    assert row["shipments"][1]["incident"]=="lost"
    post("logistics-shipment-accept",id=visit,shipment_ids=[a])
    owner.goto(ORIGIN+"/#/logistics/"+visit, wait_until="domcontentloaded")
    resolve=owner.locator("details").filter(has_text="Разобрать инцидент")
    resolve.locator("summary").click()
    resolve.get_by_role("combobox").click()
    owner.get_by_role("option",name="Продолжить с тем же курьером").click()
    resolve.get_by_label("Результат проверки").fill("Коробка найдена у курьера, бирка и содержимое сверены")
    expect(button(resolve,"Закрыть инцидент")).to_be_disabled()
    resolve.get_by_role("checkbox").click()
    owner.screenshot(path=folder/"Dental-incident-review.png",full_page=True)
    button(resolve,"Закрыть инцидент").click()
    expect(owner.get_by_text("Передача разрешена ·",exact=False)).to_be_visible()
    row=state()
    assert row["incidents"][0]["decision"]=="resume" and [s["state"] for s in row["shipments"]]==["received","courier"]
    post("logistics-shipment-accept",id=visit,shipment_ids=[b])
    assert state()["status"]=="completed" and not errors,errors
    browser.close()
    print("OK offline 390, one incident on reconnect, first accepted, second held until confirmation, separate receipt")
