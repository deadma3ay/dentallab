"""Multiple supplies on one operation, with an isolated account supplied on stdin."""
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
with tempfile.TemporaryDirectory(prefix="supplies-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1366,height=850) if role=="email" else dict(width=1440,height=900),locale="ru-RU")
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

    tag=uuid.uuid4().hex[:6]
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    staff=get("technicians")
    tech=next(r for r in staff if r["name"]=="Техник смены")["id"]
    a=post("material",name="Цирконий "+tag,sku="Z-"+tag,unit="г",minimum="0",target="0")["id"]
    b=post("material",name="Праймер "+tag,sku="P-"+tag,unit="мл",minimum="0",target="0")["id"]
    def receive(material,lot,qty,price):
        post("stock-receipt",material=material,quantity=qty,unit_cost=price,lot=lot,note="Проверка состава операции")
    receive(a,"Z-A","3","10")
    receive(b,"P-A","0.25","20")
    catalog=post("catalog-item",name="Коронка "+tag,sku="C-"+tag,unit="шт.",price="4500")["id"]
    post("production-template",id=catalog,steps=[dict(name="Обработка коронки",minutes=10,
        technician_id=tech,material_id=a,quantity="2",labor_cost_hour="60",equipment_cost_hour="0")])
    owner.goto(ORIGIN+"/#/catalog/"+catalog)
    button(owner,"Ещё материал").click()
    owner.get_by_label("Дополнительный материал 1",exact=True).click()
    owner.get_by_role("option").filter(has_text="P-"+tag).click()
    owner.get_by_label("На конструкцию, мл",exact=True).fill("1")
    button(owner,"Сохранить шаблон").click()
    expect(owner.get_by_text("Шаблон сохранён")).to_be_visible()
    owner.reload()
    expect(owner.get_by_label("На конструкцию, мл",exact=True)).to_have_value("1")
    owner.get_by_role("heading",name="Шаблон производства").locator("..").screenshot(path=folder/"Dental-materials-template.png")
    scope=dict(clinic=fixture["clinic"],catalog_id=catalog,doctor_id=fixture["doctors"][0])
    quote=get("journal-quote",**scope)
    order=post("journal-create",**scope,version=quote["version"],kind="single",teeth=["11"],
        branch=fixture["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital"])["id"]
    post("production-source",order_id=order,reference="QA-"+tag)
    def task():
        only,=get("order",id=order)["tasks"]
        return only
    assert task()["extra_materials"][0]["reserved_quantity"]==250
    p,_=login("technician")
    p.goto(ORIGIN+"/#/production?order="+order)
    expect(p.get_by_text("Дефицит Праймер "+tag,exact=False)).to_be_visible()
    expect(button(p,"Взять")).to_have_count(0)
    p.screenshot(path=folder/"Dental-materials-shortage.png")
    receive(b,"P-B","1.25","20")
    p.reload()
    button(p,"Взять").click()
    expect(p.get_by_label("Фактический расход, г")).to_have_value("2")
    p.get_by_label("Фактический расход, г").fill("1,5")
    p.get_by_label("Партия 1",exact=True).click()
    p.get_by_role("option").filter(has_text="P-A").click()
    p.get_by_label("Фактический расход, мл").fill("0,25")
    button(p,"Ещё партия").click()
    p.get_by_label("Партия 2",exact=True).click()
    p.get_by_role("option").filter(has_text="P-B").click()
    expect(p.get_by_label("Фактический расход, мл").nth(1)).to_have_value("0,75")
    button(p,"Указать время вручную").click()
    p.get_by_label("Фактическое время, мин",exact=True).fill("10")
    expect(button(p,"Готово")).to_be_enabled()
    p.screenshot(path=folder/"Dental-materials-task.png",full_page=True)
    p.set_viewport_size(dict(width=390,height=844))
    assert p.evaluate("document.documentElement.scrollWidth<=innerWidth")
    p.screenshot(path=folder/"Dental-materials-mobile.png",full_page=True)
    p.set_viewport_size(dict(width=1440,height=900))
    with p.expect_response(lambda r:"action=production-finish" in r.url) as finished:
        button(p,"Готово").click()
    assert finished.value.ok,finished.value.status
    assert task()["actual_quantity"]==1500 and len(task()["used_lots"])==3
    assert task()["extra_materials"][0]["actual_quantity"]==1000
    owner.goto(ORIGIN+"/#/orders/"+order+"?tab=work")
    button(owner,"Исправить расход · P-"+tag).click()
    d=owner.get_by_role("dialog")
    d.get_by_label("Фактический расход, мл").nth(1).fill("0,25")
    d.get_by_label("Причина исправления").fill("Перепроверили остаток праймера")
    expect(d).to_contain_text("Вернуть 0,5 мл")
    button(d,"Сохранить исправление").click()
    expect(d).to_have_count(0)
    fact=task()
    assert fact["actual_quantity"]==1500 and fact["extra_materials"][0]["actual_quantity"]==500
    assert sum(line["cost"] for line in fact["used_lots"])==2500
    assert get("order",id=order)["total"]==450000 and not errors,errors
    owner.get_by_text("Исправления расхода · 1").click()
    owner.screenshot(path=folder/"Dental-materials-history.png",full_page=True)
    browser.close()
    print("OK browser template, blocked until supply, two units/three lots, one timer, correction, total unchanged")
