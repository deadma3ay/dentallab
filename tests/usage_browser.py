"""Production stock correction, with an isolated account supplied on stdin."""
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
with tempfile.TemporaryDirectory(prefix="usage-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
        assert auth["user"]["lab_id"]==fixture["lab"] and auth["user"]["journal"]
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

    tag=uuid.uuid4().hex[:6]
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    staff=get("technicians")
    tech=next(r for r in staff if r["name"]=="Техник смены")["id"]
    material=post("material",name="Цирконий "+tag,sku="Z-"+tag,unit="г",minimum="0",target="0")["id"]
    for lot,value in [("Z-A","10.01"),("Z-B","30")]:
        post("stock-receipt",material=material,quantity="3",unit_cost=value,lot=lot,note="Проверка партий")
    catalog=post("catalog-item",name="Коронка "+tag,sku="C-"+tag,unit="шт.",price="4500")["id"]
    post("production-template",id=catalog,steps=[dict(name="Фрезеровка",minutes=10,
        technician_id=tech,material_id=material,quantity="2")])
    scope=dict(clinic=fixture["clinic"],catalog_id=catalog,doctor_id=fixture["doctors"][0])
    quote=get("journal-quote",**scope)
    order=post("journal-create",**scope,version=quote["version"],kind="single",teeth=["11","12"],
        branch=fixture["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital","digital"])["id"]
    post("production-source",order_id=order,reference="QA-"+tag)
    tasks=get("order",id=order)["tasks"]
    lot_a=next(r["id"] for r in tasks[0]["available_lots"] if r["label"]=="Z-A")
    for task,qty in zip(tasks,["2","1"]):
        post("production-finish",order_id=order,id=task["id"],minutes=8,quantity=qty,lot_usage=[dict(lot_id=lot_a,quantity=qty)])
    post("production-quality",order_id=order,checked=True)
    job=ORIGIN+"/#/orders/"+order+"?tab=work"
    second=owner.context.new_page()
    second.set_default_timeout(10000)
    def form(p):
        p.goto(job)
        button(p,"Исправить расход").first.click()
        d=p.get_by_role("dialog")
        expect(d.get_by_label("Фактический расход, г")).to_have_value("2")
        return d
    old=form(second)
    old.get_by_label("Фактический расход, г").fill("1")
    old.get_by_label("Причина исправления").fill("Вторая вкладка")
    dialog=form(owner)
    dialog.get_by_label("Партия 1",exact=True).click()
    owner.get_by_role("option").filter(has_text="Z-B").click()
    dialog.get_by_label("Фактический расход, г").fill("1,5")
    dialog.get_by_label("Причина исправления").fill("Проверили бирку, фактически использовали Z-B")
    expect(dialog).to_contain_text("Вернуть 2 г")
    expect(dialog).to_contain_text("Списать 1,5 г")
    owner.screenshot(path=folder/"Dental-usage-dialog.png")
    button(dialog,"Сохранить исправление").click()
    expect(dialog).to_have_count(0)
    owner.get_by_text("Исправления расхода · 1").click()
    expect(owner.get_by_text("Стало · Z-B",exact=False)).to_be_visible()
    owner.screenshot(path=folder/"Dental-usage-history.png")
    button(old,"Сохранить исправление").click()
    expect(old).to_contain_text("Расход или остатки изменились")
    expect(old.get_by_label("Причина исправления")).to_have_value("Вторая вкладка")
    second.close()
    current=get("order",id=order)
    assert len(current["usage_history"])==1 and int(current["material_costs"][0]["known_cost"])==5501
    assert [r["used_lots"][0]["label"] for r in current["tasks"]]==["Z-B","Z-A"]
    assert int(current["total"])==900000 and current["status"]=="ready"
    owner.goto(ORIGIN+"/#/stock/"+material)
    owner.get_by_role("tab",name="Движения",exact=True).click()
    table=owner.get_by_role("table",name="Журнал движений")
    expect(table).to_contain_text("Возврат из расхода")
    expect(table.get_by_text("Исправление № 1")).to_have_count(2)
    table.scroll_into_view_if_needed()
    table.screenshot(path=folder/"Dental-usage-movements.png")
    owner.set_viewport_size(dict(width=390,height=844))
    owner.goto(job)
    button(owner,"Исправить расход").first.click()
    expect(dialog.get_by_label("Фактический расход, г")).to_have_value("1,5")
    assert dialog.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
    owner.screenshot(path=folder/"Dental-usage-mobile.png")
    assert not errors,errors
    browser.close()
    print("OK owner, two tabs, stale edit blocked, Z-B 1.5 + Z-A 1, cost 55.01, total 9000, both movements, mobile")
