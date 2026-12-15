"""Synthetic case from piecework_shift.py, with an isolated account supplied on stdin."""
import json
import os
import sys
import re
import tempfile
import uuid
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

fixture=json.load(sys.stdin)
assert all(fixture[k].endswith("@example.test") for k in ("email","administrator"))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
def button(root,name):
    return root.get_by_role("button",name=name,exact=True)
with tempfile.TemporaryDirectory(prefix="piecework-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
        assert auth["user"]["lab_id"]==fixture["lab"] and auth["user"]["piecework"]
        p=ctx.new_page()
        p.set_default_timeout(10000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,post
    def read(p,action):
        r=p.context.request.get(ORIGIN+"/api.php?action="+action)
        assert r.ok
        return r.json()
    def mobile(p):
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"), "mobile overflow"
    order=fixture["order"]
    owner,post=login("email")
    owner.goto(ORIGIN+"/#/journal/"+order)
    button(owner,"Бирки").click()
    labels=owner.get_by_role("dialog").last
    qr=labels.locator("svg").filter(has_text="Бирка "+fixture["tag"]).first
    image=qr.screenshot()
    owner.keyboard.press("Escape")
    people=[]
    for role,expected in [("technician",85000),("second",100000)]:
        p,_=login(role)
        people.append(p)
        p.goto(ORIGIN+"/#/production")
        scan=p.get_by_label("Код бирки или номер наряда",exact=True)
        if role=="technician":
            button(p,"Сканировать").click()
            p.get_by_label("Фото бирки").set_input_files({"name":"label.png","mimeType":"image/png","buffer":image})
            expect(scan).to_have_value(fixture["tag"])
        else:
            scan.fill(fixture["tag"])
            scan.press("Enter")
        p.wait_for_timeout(450)
        jobs=lambda:read(p,"production-queue&tag="+fixture["tag"])
        finished=0
        while jobs():
            ready=[t for t in jobs() if not t["prior_open"]]
            assert ready
            task=ready[0]
            row=p.get_by_role("row").filter(has_text=task["name"]).first
            if not task["started_at"]:
                expect(button(row,"Взять")).to_be_visible()
                if not finished and role=="technician":
                    mobile(p)
                    p.screenshot(path=folder/"Dental-worker-mobile.png")
                button(row,"Взять").click()
            expect(button(row,"Готово")).to_be_visible()
            button(row,"Готово").click()
            expect(p.get_by_text("Выполнено, ожидает подтверждения",exact=False)).to_be_visible()
            finished+=1
            assert finished<=3
        report=read(p,"piecework")
        assert sum(r["amount"] for r in report["rows"])==expected
        assert len({r["technician_id"] for r in report["rows"]})==1
        p.goto(ORIGIN+"/#/piecework")
        expect(p.get_by_role("heading",name="Моя выработка",exact=True)).to_be_visible()
        expect(p.get_by_text("Операции по нарядам")).to_be_visible()
        mobile(p)
        if role=="technician":
            p.screenshot(path=folder/"Dental-worker-day.png",full_page=True)
    report=read(owner,"piecework")
    assert len(report["rows"])==5
    if not report["sheets"]:
        assert all(t["state"]=="pending" for t in report["rows"])
        post("production-quality",order_id=order,checked=True)
    owner.goto(ORIGIN+"/#/piecework")
    matrix=owner.get_by_role("table",name="Операции и техники")
    expect(matrix).to_contain_text(re.compile("1.850,00"))
    expect(matrix).to_contain_text("850,00")
    expect(matrix).to_contain_text(re.compile("1.000,00"))
    matrix.locator("..").scroll_into_view_if_needed()
    owner.screenshot(path=folder/"Dental-piecework.png",full_page=True)
    assert int(read(owner,"journal&id="+order)["total"])==900000
    for p in people:
        p.reload()
        expect(button(p,"Состав")).to_be_visible()
        button(p,"Состав").click()
        expect(button(p,"Все операции")).to_be_visible()
        mobile(p)
    if not any(s["paid_at"] for s in read(owner,"piecework")["sheets"]):
        button(owner,"Учесть выплату").first.click()
        dialog=owner.get_by_role("dialog")
        confirm=button(dialog,"Подтвердить выплату")
        expect(confirm).to_be_disabled()
        dialog.get_by_label("Основание выплаты").fill("Тест QA-01")
        dialog.get_by_role("checkbox").click()
        confirm.click()
        expect(dialog).to_have_count(0)
    assert sum(bool(s["paid_at"]) for s in read(owner,"piecework")["sheets"])==1
    owner.get_by_role("link",name="Операции и ставки",exact=True).click()
    expect(owner.get_by_role("table",name="История ставок")).to_contain_text("350,00")
    owner.get_by_role("table",name="Операции для выработки").get_by_role("button",name="Действия ·").first.click()
    owner.get_by_role("menuitem",name="Задать ставку",exact=True).click()
    expect(owner.get_by_role("dialog")).to_contain_text("Допуск к операции")
    owner.keyboard.press("Escape")
    assert not errors,errors
    browser.close()
    print("OK two 390px browser sessions, rendered QR image, five operations, personal and owner views, two statements and one recorded QA payout.")
