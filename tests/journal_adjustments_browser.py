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
with tempfile.TemporaryDirectory(prefix="adjustments-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
            post("register",token=register,name="Врач",email=fixture[role],password=fixture["password"])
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
    doctor=post("clinic-doctor",clinic=clinic,name="Андреева")["id"]
    scope=dict(clinic=clinic,catalog_id=fixture["catalog"],doctor_id=doctor)
    def choose(page,label,option):
        page.get_by_role("combobox",name=label,exact=True).click()
        page.get_by_role("option",name=option,exact=True).click()

    def person(role):
        return next(row for row in get("staff")["accounts"] if row["role"]==role)
    staff=person("administrator")
    if staff["max_discount"]:
        post("staff-discount-access",id=staff["id"],revision=staff["discount_revision"],limit=0)
    sku="QA-"+tag.upper()
    name="Коронка для проверки"
    item=post("catalog-item",name=name,sku=sku,unit="шт.",price="100.05")["id"]
    post("production-template",id=item,steps=[
        dict(name="Изготовить коронку",technician_id=person("technician")["id"],minutes=10)])
    scope["catalog_id"]=item

    p.goto(ORIGIN+"/#/clinics/"+clinic+"?mode=pricing")
    choose(p,"Правило клиники","Скидка")
    p.get_by_label("Процент, %",exact=True).fill("10")
    button(p,"Сохранить правило").click()
    expect(p.get_by_text("Общий прайс · Скидка 10%",exact=True)).to_be_visible()
    q=get("journal-quote",**scope)
    assert q["base_price"]==10005 and q["clinic_bp"]==-1000
    p.goto(ORIGIN+"/#/staff")
    def edit_limit():
        row=p.get_by_role("row").filter(has_text=fixture["administrator"])
        row.get_by_role("button",name="Действия ·").click()
        p.get_by_role("menuitem",name="Лимит скидки",exact=True).click()
    edit_limit()
    p.get_by_label("Максимальная скидка, %",exact=True).fill("15")
    button(p,"Сохранить лимит").click()
    expect(p.get_by_text("Скидка до 15%",exact=True)).to_be_visible()
    assert person("administrator")["max_discount"]==1500
    admin,ap=login("administrator")
    draft=read(admin,"journal-draft")
    if draft["body"]:
        ap("journal-draft-clear",revision=draft["revision"])
    ap("journal-create",**scope,version=q["version"],kind="single",teeth=["17"],
        shade="A2",due_on=day,handover_mode="self",source="digital")
    admin.goto(ORIGIN+"/#/journal/new")
    button(admin,"Андреева · Клиника «Линия» · "+tag).click()
    admin.get_by_label("Срок",exact=True).fill(day)
    button(admin,name+" · "+sku).click()
    admin.get_by_label("Оттенок",exact=True).fill("A2")
    button(admin,"11").click()
    button(admin,"12").click()
    confirm=button(admin,"Принять наряд")
    expect(confirm).to_be_enabled()
    prices=admin.locator('[aria-label="Расчёт по работам"]')
    for amount in ("180,09","90,04","90,05"):
        expect(prices).to_contain_text(amount)
    choose(admin,"Условия наряда","Скидка")
    rate=admin.get_by_label("Скидка, %",exact=True)
    rate.fill("15,01")
    reason="Индивидуальные условия лаборатории"
    admin.get_by_label("Основание корректировки",exact=True).fill(reason)
    expect(confirm).to_be_disabled()
    rate.fill("15")
    expect(confirm).to_be_enabled()
    expect(prices).to_contain_text("170,08")
    admin.set_viewport_size(dict(width=390,height=844))
    confirm.scroll_into_view_if_needed()
    assert admin.evaluate("document.documentElement.scrollWidth <= innerWidth")
    admin.screenshot(path=folder/"Dental-adjustment-mobile.png")
    confirm.click()
    admin.wait_for_url(re.compile(r"#/journal/[0-9a-f-]{36}"))
    ident=admin.url.split("/")[-1]
    card=get("journal",id=ident)
    assert card["total"]==17008 and card["items"][0]["adjustment_reason"]==reason
    assert reason not in json.dumps(read(admin,"journal&id="+ident),ensure_ascii=False)
    assert reason not in json.dumps(read(admin,"order&id="+ident),ensure_ascii=False)
    post("production-source",order_id=ident,reference="QA")
    tasks=get("order",id=ident)["tasks"]
    assert len(tasks)==2
    for task in tasks:
        post("production-finish",order_id=ident,id=task["id"],minutes="10")
    post("production-quality",order_id=ident,checked=True)
    sent=post("journal-handoff",id=ident,item_ids=[i["id"] for i in card["items"]],recipient="QA",handed_on=day)
    assert sent["charged"]==17008
    doc=post("issue",id=ident,kind="invoice",preview_hash=get("document-preview",id=ident)["preview_hash"],with_detail=True,pay_due_on=day)["id"]
    p.goto(ORIGIN+"/#/documents/"+doc)
    paper=p.locator(".print-document").first
    for value in ("170,08","30,02","Скидка 15%"):
        expect(paper).to_contain_text(value)
    expect(paper).not_to_contain_text(reason)
    paper.screenshot(path=folder/"Dental-adjustment-invoice.png")
    p.goto(ORIGIN+"/#/staff")
    edit_limit()
    button(p,"Отозвать право").click()
    expect(p.get_by_role("dialog")).to_have_count(0)
    expect(p.get_by_text("Скидка до 15%",exact=True)).to_have_count(0)
    assert not person("administrator")["max_discount"]
    assert not errors,errors
    browser.close()
    print("OK clinic 10% · 90.04 + 90.05, limit 15%, 15.01 blocked, manual 170.08, handoff, invoice, privacy, revoked")
