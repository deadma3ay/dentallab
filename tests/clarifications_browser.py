"""Two isolated browser contexts. Input must be a synthetic clarifications.prepare fixture."""
import json
import os
import sys
import tempfile
import time
import uuid
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert all(f[name].endswith("@example.test") for name in ("administrator","doctor","email"))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]


def button(root,name):
    return root.get_by_role("button",name=name,exact=True)


with tempfile.TemporaryDirectory(prefix="doctor-question-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1440,height=900),locale="ru-RU")
        token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
        auth=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=f[role],password=f["password"]),
            headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
        assert auth.ok,auth.status
        user=ctx.request.get(ORIGIN+"/api.php?action=session").json()["user"]
        assert user["lab_id"]==f["lab"] and user["role"]==("clinic" if role=="doctor" else "administrator")
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p
    def check_layout(p,panel):
        for w,h in [(1440,900),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
            p.set_viewport_size(dict(width=w,height=h))
            p.evaluate("()=>document.fonts.ready")
            expect(panel).to_be_visible()
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("document",w)
    admin=login("administrator")
    clinic=login("doctor")
    oid=f["order"]
    def read(action):
        r=admin.context.request.get(ORIGIN+"/api.php?action="+action+"&id="+oid)
        assert r.ok
        return r.json()
    card=read("journal")
    assert card["status"] in ("new","waiting") and card["command"] in ("clarify","await-answer","accept")
    admin.goto(ORIGIN+"/#/journal")
    sheet=admin.get_by_role("dialog")
    if card["command"]=="clarify":
        admin.get_by_role("link",name="Уточнить",exact=True).first.click()
        form=sheet.get_by_role("region",name="Уточнение данных")
        expect(form).to_contain_text("Смирнова")
        expect(form).to_contain_text("Оттенок · Система импланта")
        expect(form).to_contain_text("Зубы FDI")
        expect(button(sheet,"Принять заказ")).to_have_count(0)
        check_layout(admin,form)
        admin.set_viewport_size(dict(width=1440,height=900))
        form.screenshot(path=str(folder/"Dental-clarify-request.png"))
        button(form,"Отправить запрос").click()
        expect(sheet.get_by_role("region",name="Запрос врачу")).to_be_visible()
    else:
        admin.goto(ORIGIN+"/#/journal/"+oid)
    if card["command"]!="accept":
        expect(sheet).to_contain_text("Ждём ответ врача")
        expect(button(sheet,"Принять заказ")).to_have_count(0)
        clinic.goto(ORIGIN+"/#/orders/"+oid)
        form=clinic.get_by_role("region",name="Ответ лаборатории")
        check_layout(clinic,form)
        expect(form).to_contain_text("Зубы FDI — 11")
        expect(form).to_contain_text("Оттенок — B2")
        form.get_by_label("Оттенок",exact=True).fill("A2")
        form.get_by_label("Система импланта",exact=True).fill("QA 1")
        teeth=form.get_by_label("Зубы FDI",exact=True)
        form.screenshot(path=str(folder/"Dental-clarify-mobile.png"))
        teeth.fill("19")
        button(form,"Ответить лаборатории").click()
        expect(form.get_by_role("alert")).to_contain_text("FDI")
        expect(form.get_by_label("Оттенок",exact=True)).to_have_value("A2")
        teeth.fill("12")
        form.get_by_label("Комментарий к ответу").fill("Данные проверены")
        start=time.monotonic()
        button(form,"Ответить лаборатории").click()
        expect(clinic.get_by_text("Ответ отправлен в лабораторию",exact=True)).to_be_visible()
        admin.bring_to_front()
        expect(sheet.get_by_role("region",name="Последнее уточнение")).to_contain_text("Ответ получен")
        print("Automatic answer display",round(time.monotonic()-start,2),"s")
        expect(button(sheet,"Принять заказ")).to_be_visible()
        assert read("journal")["command"]=="accept" and not read("order")["planned_production"]
    received=sheet.get_by_role("region",name="Последнее уточнение")
    expect(received).to_contain_text("Ответ получен")
    expect(received).to_contain_text("Данные проверены")
    expect(received).to_contain_text("QA 1")
    received.screenshot(path=str(folder/"Dental-clarify-answer.png"))
    button(sheet,"Принять заказ").click()
    expect(button(sheet,"Принять заказ")).to_have_count(0)
    expect(sheet).to_contain_text("Нужен исходник")
    after=read("order")
    assert after["planned_production"] and after["status"]=="accepted" and int(after["total"])==940000
    assert [(row["teeth"],row["shade"],row["implant_system"]) for row in after["items"]]==[
        ("11","A2","QA 1"),("12","B2","QA 2")]
    assert not errors,errors
    browser.close()
    print("U02 browser OK. Request, targeted portal, waiting, invalid FDI retained, answer, one confirmation. 6 viewports.")
