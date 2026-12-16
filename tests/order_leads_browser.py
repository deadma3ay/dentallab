"""Synthetic lead assignment and production queue on a separate laboratory."""
import json
import os
import re
import sys
import tempfile
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert all(f[k].startswith("synthetic-") and f[k].endswith("@example.test") for k in ("lead","email"))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]

def button(p,text):
    return p.get_by_role("button",name=text,exact=True)

def choose(p,label,value):
    p.get_by_role("combobox",name=label,exact=True).click()
    p.get_by_role("option",name=value,exact=True).click()

def check(p,panel):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        p.set_viewport_size(dict(width=w,height=h))
        p.evaluate("()=>document.fonts.ready")
        expect(panel).to_be_visible()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)

with tempfile.TemporaryDirectory(prefix="lead-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU")
        def get(action,**params):
            res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
            assert res.ok,(action,res.status)
            return res.json()
        token=get("session")["csrf"]
        def post(action,**data):
            res=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert res.ok,(action,res.status)
            return res.json()
        post("login",email=f[role],password=f["password"])
        auth=get("session")
        token=auth["csrf"]
        assert auth["user"]["role"]==("owner" if role=="email" else "technician") and auth["user"]["lab_id"]==f["lab"]
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,get,post
    p,get,post=login("email")
    assert get("catalog",id=f["catalog"])["sku"]=="QA-LEAD-ZR"
    draft=get("journal-draft")
    if draft["body"]:
        post("journal-draft-clear",revision=draft["revision"])
    day=(datetime.now(timezone(timedelta(hours=5)))+timedelta(days=3)).date().isoformat()
    scope=dict(clinic=f["clinic"],doctor_id=f["doctor"],catalog_id=f["catalog"])
    if not get("journal",filter="all")["count"]:
        post("journal-create",**scope,version=get("journal-quote",**scope)["version"],kind="single",branch=f["branch"],
             teeth=["17"],shade="A2",due_on=day,handover_mode="self",source="digital")
    p.goto(ORIGIN+"/#/journal/new")
    button(p,"Смирнова · Белая линия").click()
    choose(p,"Главный техник","Соколов Илья")
    p.get_by_label("Срок",exact=True).fill(day)
    button(p,"Коронка ZrO₂ · QA-LEAD-ZR").click()
    p.get_by_label("Оттенок",exact=True).fill("A2")
    for tooth in ["11","12"]: button(p,tooth).click()
    confirm=button(p,"Принять наряд")
    expect(confirm).to_be_enabled()
    assert get("journal-draft")["body"]["lead_id"]==f["lead_id"]
    p.reload()
    expect(p.get_by_role("combobox",name="Главный техник")).to_have_value(re.compile(re.escape("Соколов Илья")))
    expect(confirm).to_be_enabled()
    confirm.click()
    p.wait_for_url(re.compile(r".*#/journal/[0-9a-f-]{36}"))
    oid=p.url.rsplit("/",1)[1]
    card=lambda: get("journal",id=oid)
    order=card()
    panel=p.get_by_role("region",name="Главный техник")
    expect(panel).to_contain_text("Соколов Илья")
    assert order["lead_revision"]==1 and order["total"]==900000
    print("New journal order OK. Reloaded draft, two crowns, lead and 9000 RUB.")
    button(panel,"Назначить главного техника").click()
    choose(p,"Главный техник","Без назначения")
    panel.get_by_label("Комментарий к назначению").fill("Передача смены")
    button(panel,"Снять назначение").click()
    expect(panel).to_contain_text("Не назначен")
    button(panel,"Назначить главного техника").click()
    choose(p,"Главный техник","Соколов Илья")
    button(panel,"Сохранить назначение").click()
    expect(panel).to_contain_text("История назначений · 3")
    panel.locator("summary").click()
    expect(panel).to_contain_text("Передача смены")
    p.screenshot(path=folder/"Dental-lead-card.png")
    check(p,panel)
    p.set_viewport_size(dict(width=1440,height=950))
    button(p,"Предпросмотр заказ-наряда").click()
    preview=p.get_by_role("dialog",name="Перед выпуском заказ-наряда")
    for name in ["Соколов Илья","Морозова Анна","Громов Иван"]:
        expect(preview).to_contain_text(name)
    p.screenshot(path=folder/"Dental-lead-print.png")
    button(preview,"Выпустить заказ-наряд").click()
    expect(preview).to_be_hidden()
    document=next(d for d in card()["documents"] if d["kind"]=="work_order")
    pdf=p.context.request.get(ORIGIN+"/api.php?action=pdf&id="+document["id"])
    assert pdf.ok and pdf.body().startswith(b"%PDF-")
    (folder/"Dental-lead-work.pdf").write_bytes(pdf.body())
    print("Lead history OK. Removal and reassignment. Work order preview with lead and operators, PDF generated.")
    tech,read,_=login("lead")
    assert not read("production-queue",order=oid)
    tech.goto(ORIGIN+"/#/notifications")
    tech.get_by_role("link",name=re.compile("Вы назначены главным техником")).first.click()
    tech.wait_for_url("**/#/production?order="+oid)
    board=tech.get_by_role("region",name="Координация нарядов")
    for t in ["Морозова Анна","Громов Иван","скан","Наряд № "+str(order["number"])]:
        expect(board).to_contain_text(t)
    check(tech,board)
    tech.screenshot(path=folder/"Dental-lead-mobile.png",full_page=True)
    post("production-source",order_id=oid,reference="SCAN-"+order["case_code"])
    with tech.expect_response(lambda r:"production-coordination" in r.url):
        tech.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(board).not_to_contain_text("скан")
    expect(board).to_contain_text("В плане")
    assert not errors,errors
    print("Technician OK. Notification opened the assigned order, four steps visible, scan cleared, zero personal tasks. Six sizes per panel.")
    browser.close()
