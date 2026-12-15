"""Exercise an isolated journal_shift.setup() fixture on stdin. No customer data."""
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
with tempfile.TemporaryDirectory(prefix="receivables-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role,register=None):
        ctx=browser.new_context(viewport=dict(width=1366,height=850) if role=="email" else dict(width=1440,height=900),locale="ru-RU")
        token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
        def post(action,**data):
            response=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert response.ok,(action,response.status)
            return response.json()
        if register:
            post("register",token=register,name="Бухгалтер",email=fixture[role],password=fixture["password"])
        else:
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
    import re
    p=owner
    clinic=post("clinic",name="Клиника «Линия» · "+tag)["id"]
    branch=post("clinic-branch",clinic=clinic,name="Центральный",address="Тестовая, 1")["id"]
    doctors=[post("clinic-doctor",clinic=clinic,name=n)["id"] for n in ("Смирнова","Ким")]
    def create(index):
        scope=dict(clinic=clinic,catalog_id=fixture["catalog"],doctor_id=doctors[index])
        quote=get("journal-quote",**scope)
        order=post("journal-create",**scope,version=quote["version"],kind="single",teeth=["11","12"] if not index else ["21"],
            branch=branch,shade="A2",due_on=day,handover_mode="self",source="digital")["id"]
        post("production-source",order_id=order,reference="QA-"+tag)
        for task in get("order",id=order)["tasks"]:
            post("production-finish",order_id=order,id=task["id"],minutes="10")
        post("production-quality",order_id=order,checked=True)
        record=get("journal",id=order)
        post("journal-handoff",id=order,item_ids=[i["id"] for i in record["items"]],recipient="Представитель",handed_on=day)
        return record
    first,second=create(0),create(1)
    post("issue",id=first["id"],kind="invoice",preview_hash=get("document-preview",id=first["id"])["preview_hash"],with_act=True,pay_due_on=day)
    post("advance-receive",clinic=clinic,amount="1000",reference="Свободный аванс "+tag)
    period={"clinic":clinic,"from":day,"to":day}
    path="/api.php?action=receivables&clinic="+clinic+"&from="+day+"&to="+day
    admin,_=login('administrator')
    assert admin.context.request.get(ORIGIN+path).status==403
    admin.context.close()
    fixture["finance"]="accountant-"+uuid.uuid4().hex[:12]+"@example.test"
    invite=post("invite-accountant",email=fixture["finance"])
    p,_=login("finance",invite['token'])
    p.goto(ORIGIN+"/#/finance/reconciliation?clinic="+clinic+"&from="+day+"&to="+day)
    expect(p.get_by_role("region",name="Акт сверки")).to_contain_text(re.compile("12.500,00"))
    p.get_by_role("tab",name="По работам").click()
    works=p.get_by_role("region",name="Расчёты по работам")
    expect(works).to_contain_text("Работ 3")
    expect(works).to_contain_text(re.compile("13.500,00"))
    p.get_by_role("combobox",name="Врач",exact=True).click()
    p.get_by_role("option",name="Смирнова",exact=True).click()
    expect(works).to_contain_text("Работ 2")
    expect(works).not_to_contain_text("Ким")
    expect(works).to_contain_text(re.compile("9.000,00"))
    key="Действия по работе № "+str(first["number"])+" · Коронка ZrO₂ · 11"
    detail=p.get_by_role("dialog")
    def open_detail():
        button(p,key).click()
        p.get_by_role("menuitem",name="Расчёты по работе",exact=True).click()
    open_detail()
    expect(detail.get_by_text("Открыть наряд",exact=True)).to_have_count(0)
    button(detail,"Ожидание и спор").click()
    detail.get_by_role("checkbox").check()
    detail.get_by_role("combobox",name="Ожидание оплаты").click()
    p.get_by_role("option",name="Перевод в пути").click()
    detail.get_by_label("Когда ожидаем оплату").fill(day)
    detail.get_by_label("Основание").fill("Клиника уточняет стоимость и сообщила о переводе")
    button(detail,"Сохранить отметку").click()
    expect(works).to_contain_text("Есть спор")
    expect(works).to_contain_text("Перевод в пути")
    report=get("receivables",**period)
    assert report["transit"]==450000 and report["disputed"]==1 and report["outstanding"]==1350000
    p.screenshot(path=folder/"Dental-receivables.png")
    p.set_viewport_size(dict(width=390,height=844))
    button(p,key).scroll_into_view_if_needed()
    assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    assert works.locator("table").evaluate("t=>t.parentElement.scrollWidth<=t.parentElement.clientWidth+1")
    p.screenshot(path=folder/"Dental-receivables-mobile.png")
    open_detail()
    expect(detail).to_contain_text("Клиника уточняет")
    button(detail,"Учесть оплату").click()
    amount=detail.get_by_label("Сумма оплаты, ₽",exact=True)
    expect(amount).to_have_value("4500.00")
    amount.fill("3000")
    detail.get_by_label("Номер или основание").fill("Платёж "+tag)
    button(detail,"Проверить распределение").click()
    expect(detail).to_contain_text(re.compile("останется к оплате 1.500,00"))
    button(detail,"Записать оплату").click()
    expect(works).to_contain_text("Сверить ожидание")
    expect(works).to_contain_text(re.compile("6.000,00"))
    report=get("receivables",**period)
    assert report["outstanding"]==1050000 and report["transit"]==0 and report["disputed"]==1
    assert int(get("reconciliation",**period)["closing"])==950000
    assert get("journal",id=second["id"])["balance"]==450000
    csv=p.context.request.get(ORIGIN+works.get_by_role("link",name="CSV").get_attribute("href"))
    assert csv.ok and csv.headers["content-type"].startswith("text/csv")
    text=csv.body().decode("utf-8-sig")
    assert text.count("Смирнова")==2 and "Ким" not in text and "6000,00" in text and "Сверить остаток" in text
    p.set_viewport_size(dict(width=1480,height=950))
    open_detail()
    expect(detail).to_contain_text("Платёж "+tag)
    expect(detail).to_contain_text("Остаток изменился")
    p.screenshot(path=folder/"Dental-receivables-history.png")
    button(detail,"Ожидание и спор").click()
    detail.get_by_role("checkbox").uncheck()
    detail.get_by_role("combobox",name="Ожидание оплаты").click()
    p.get_by_role("option",name="Нет ожидания").click()
    detail.get_by_label("Основание").fill("Согласовано с клиникой")
    button(detail,"Сохранить отметку").click()
    expect(detail).to_have_count(0)
    expect(works).to_contain_text("со спором 0")
    assert get("receivables",state="disputed",**period)["count"]==0
    assert int(get("reconciliation",**period)["closing"])==950000
    p.get_by_role("tab",name="Сверка клиники").click()
    expect(p.get_by_role("region",name="Акт сверки")).to_contain_text(re.compile("9.500,00"))
    assert not errors,errors
    browser.close()
    print("OK accountant: 2 doctors, 3 items, unassigned 1000, transfer pending, 3000 received, 6000 filtered, 9500 clinic balance, CSV, role, 390px.")
