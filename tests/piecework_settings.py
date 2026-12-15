"""Owner rate versioning from piecework_shift.py, with an isolated account supplied on stdin."""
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
    owner,post=login("email")
    assert len(read(owner,"piecework")["sheets"])==2
    owner.goto(ORIGIN+"/#/piecework/settings")
    rates=owner.get_by_role("table",name="История ставок")
    expect(rates).to_contain_text("350,00")
    table=owner.get_by_role("table",name="Операции для выработки")
    if not any(r["code"]=="FIT" for r in read(owner,"piecework-settings")["codes"]):
        owner.get_by_label("Код операции",exact=True).fill("FIT")
        owner.get_by_label("Название операции",exact=True).fill("Подгонка")
        button(owner,"Добавить операцию").click()
    expect(table).to_contain_text("Подгонка")
    row=table.get_by_role("row").filter(has_text="Моделирование")
    row.get_by_role("button",name="Действия ·").click()
    owner.get_by_role("menuitem",name="Задать ставку",exact=True).click()
    dialog=owner.get_by_role("dialog")
    dialog.get_by_label("Техник",exact=True).click()
    owner.get_by_role("option",name="Техник смены",exact=True).click()
    dialog.get_by_label("Категория ставки").fill("Вторая")
    dialog.get_by_label("Ставка, ₽").fill("420")
    button(dialog,"Сохранить ставку").click()
    expect(dialog).to_have_count(0)
    expect(rates).to_contain_text("420,00")
    owner.screenshot(path=folder/"Dental-worker-rates.png",full_page=True)
    owner.goto(ORIGIN+"/#/catalog/"+fixture["catalog"])
    operation=owner.get_by_label("Операция для выработки",exact=True)
    expect(operation).to_have_count(3)
    expect(operation.first).to_contain_text("Подготовка партии")
    expect(operation.nth(1)).to_contain_text("Моделирование")
    button(owner,"Сохранить шаблон").click()
    expect(owner.get_by_text("Шаблон сохранён")).to_be_visible()
    report=read(owner,"piecework")
    assert sum(r["amount"] for r in report["rows"])==185000 and all(r["rate"]==35000 for r in report["rows"] if r["code"]=="CAD")
    owner.goto(ORIGIN+"/#/orders/"+fixture["order"]+"?tab=costs")
    expect(owner.get_by_text("В труд включена",exact=False)).to_contain_text(re.compile("1.850,00"))
    expect(owner.get_by_text("Предварительно",exact=True)).to_be_visible()
    costs=read(owner,"order&id="+fixture["order"])["costs"]
    assert costs["profit"] is None and int(costs["piecework_actual"])==185000
    assert int(costs["categories"]["labor"]["actual"])==185000 and costs["gaps"]["equipment_actual"]==5
    owner.screenshot(path=folder/"Dental-worker-costs.png",full_page=True)
    assert not errors,errors
    browser.close()
    print("OK added an operation, changed CAD rate to 420, resaved template, historical 2 x 350 and 1850 preserved")
