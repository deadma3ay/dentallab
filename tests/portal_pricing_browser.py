"""Playwright on a private synthetic portal_pricing.configure fixture passed on stdin."""
import json
import os
import re
import sys
import tempfile
import uuid
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert all(f[k].endswith("@example.test") for k in ("shared","doctor","email"))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]


def button(p,text):
    return p.get_by_role("button",name=text,exact=True)


with tempfile.TemporaryDirectory(prefix="portal-rate-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU")
        auth=ctx.request.get(ORIGIN+"/api.php?action=session").json()
        res=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=f[role],password=f["password"]),
            headers={"X-CSRF-Token":auth["csrf"],"X-Request-Id":str(uuid.uuid4())})
        assert res.ok,res.status
        session=ctx.request.get(ORIGIN+"/api.php?action=session").json()
        assert session["user"]["lab_id"]==f["lab"] and session["user"]["role"]==("owner" if role=="email" else "clinic")
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,session["csrf"]
    def change(amount):
        scope=dict(doctor_id=f["doctors"][1],clinic=f["clinic"],catalog_id=f["P-ZR"])
        previous=owner.context.request.get(ORIGIN+"/api.php?action=journal-quote",params=scope).json()
        if previous["price"]==amount*100: return
        res=owner.context.request.post(ORIGIN+"/api.php?action=journal-rate",data=dict(scope,revision=previous["revision"],
            price=str(amount),valid_from=f["day"]),headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
        assert res.ok,res.status
    def pick(p,text):
        p.get_by_role("combobox",name="Врач",exact=True).click()
        p.get_by_role("option",name=text,exact=True).click()
    def choose(p,label,apply):
        button(p,"Каталог").click()
        p.get_by_role("checkbox",name="Выбрать "+label,exact=True).click()
        button(p,apply+" · 1").click()
    def check(p,panel):
        for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
            p.set_viewport_size(dict(width=w,height=h))
            p.evaluate("()=>document.fonts.ready")
            expect(panel).to_be_visible()
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("fields",w)
    owner,token=login("email")
    change(4200)
    shared,_=login("shared")
    shared.goto(ORIGIN+"/#/orders/new")
    expect(shared.get_by_role("combobox",name="Филиал")).to_have_value(re.compile(re.escape("Центральный")))
    shared.get_by_text("Название, срочность и номер работы",exact=True).click()
    shared.get_by_label("Название заказа").fill("Две коронки")
    shared.get_by_label("Срок",exact=True).fill(f["due"])
    pick(shared,"Смирнова")
    choose(shared,"Коронка из циркония","Добавить в заказ")
    row=shared.get_by_role("region",name="Работа 1")
    row.get_by_label("Оттенок",exact=True).fill("A2")
    expect(row.get_by_role("group",name="Зубная формула")).to_be_visible()
    button(row,"11").click()
    button(row,"12").click()
    expect(row.get_by_label("Количество")).to_have_value("2")
    total=shared.get_by_role("region",name="Расчёт по каталогу")
    expect(total).to_contain_text(re.compile(r"8\s*800,00"))
    pick(shared,"Ким")
    expect(total).to_contain_text(re.compile(r"Было 8\s*800,00.*стало 8\s*400,00"))
    expect(row).to_contain_text("Тариф врача")
    expect(row.get_by_label("Оттенок")).to_have_value("A2")
    expect(row.get_by_label("Зубы FDI")).to_have_value("11 12")
    check(shared,row)
    shared.set_viewport_size(dict(width=1440,height=1000))
    shared.locator("form").filter(has=total).screenshot(path=str(folder/"Dental-prices-switch.png"))
    change(4250)
    button(shared,"Создать заказ").click()
    expect(shared.get_by_role("alert")).to_contain_text("Цена в каталоге изменилась")
    expect(row.get_by_label("Оттенок")).to_have_value("A2")
    button(total,"Обновить расчёт").click()
    expect(total).to_contain_text(re.compile(r"Было 8\s*400,00.*стало 8\s*500,00"))
    total.screenshot(path=str(folder/"Dental-prices-compare.png"))
    button(shared,"Создать заказ").click()
    shared.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
    oid=shared.url.split("/orders/")[1].split("?")[0]
    def order():
        res=owner.context.request.get(ORIGIN+"/api.php?action=order&id="+oid)
        assert res.ok,res.status
        return res.json()
    assert order()["total"]==850000 and order()["doctor_id"]==f["doctors"][1]
    doctor,_=login("doctor")
    doctor.goto(ORIGIN+"/#/orders/"+oid)
    doctor.set_viewport_size(dict(width=390,height=844))
    choose(doctor,"Мост","Указать параметры")
    dialog=doctor.get_by_role("dialog")
    dialog.get_by_label("Зубы FDI").fill("11 15 16")
    expect(dialog.get_by_role("alert")).to_contain_text("Зуб 11 выбран дважды")
    dialog.get_by_label("Зубы FDI").fill("14, 15, 16")
    dialog.get_by_label("Оттенок").fill("A2")
    expect(dialog).to_contain_text(re.compile(r"20\s*500,00"))
    check(doctor,dialog)
    dialog.screenshot(path=str(folder/"Dental-prices-bridge.png"))
    button(dialog,"Добавить в заказ").click()
    expect(dialog).to_have_count(0)
    record=order()
    assert record["total"]==2050000 and [i["quantity"] for i in record["items"]]==[1,1,3]
    assert not errors,errors
    browser.close()
    print("Portal UI OK. Single branch, doctor 8800 to 8400. Concurrent reprice to 8500, fields preserved. Mobile bridge 12000. Three units 20500. Six widths.")
