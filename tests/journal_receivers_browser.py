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
with tempfile.TemporaryDirectory(prefix="receivers-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    order=create(0)["id"]
    post("issue",id=order,kind="invoice",preview_hash=get("document-preview",id=order)["preview_hash"],with_act=True,pay_due_on=day)
    member=next(m for m in get("staff")["accounts"] if m["role"]=="administrator" and m["email"]==fixture["administrator"])
    if member["receipt_enabled"]:
        post("staff-receipt-access",id=member["id"],enabled=False,revision=member["receipt_revision"])
    admin,_=login("administrator")
    def detail():
        return read(admin,"journal&id="+order)
    assert "balance" not in detail()
    p.goto(ORIGIN+"/#/staff")
    def delegate(enable):
        row=p.get_by_role("row").filter(has_text=fixture["administrator"])
        menu=row.get_by_role("button",name="Действия ·")
        menu.click()
        p.get_by_role("menuitem",name=("Разрешить" if enable else "Отозвать")+" приём оплат",exact=True).click()
        dialog=p.get_by_role("dialog")
        expect(dialog).to_be_visible()
        if enable:
            dialog.screenshot(path=folder/"Dental-receipt-access.png",mask=[dialog.get_by_text(fixture["administrator"],exact=False)])
        button(dialog,"Разрешить" if enable else "Отозвать право").click()
        expect(dialog).to_have_count(0)
        expect(row.get_by_text("Приём оплат",exact=True)).to_have_count(1 if enable else 0)
        menu.click()
        expect(p.get_by_role("menuitem",name=("Отозвать" if enable else "Разрешить")+" приём оплат",exact=True)).to_be_visible()
        p.keyboard.press("Escape")
    delegate(True)
    assert detail()["balance"]==900000 and detail()["receipt_revision"]
    for action in ("reconciliation","staff","journal&filter=debt"):
        assert admin.context.request.get(ORIGIN+"/api.php?action="+action).status==403,action
    admin.goto(ORIGIN+"/#/journal/"+order)
    sheet=admin.get_by_role("dialog")
    def review():
        amount=sheet.get_by_label("Сумма оплаты, ₽",exact=True)
        expect(amount).to_be_visible()
        assert float(amount.input_value().replace(",","."))==9000
        amount.fill("3000")
        sheet.get_by_label("Номер или основание").fill("Тест 123")
        expect(sheet.get_by_role("region",name="Распределение оплаты")).to_contain_text("Останется по наряду")
        expect(button(sheet,"Записать оплату")).to_be_visible()
    review()
    delegate(False)
    with admin.expect_response(lambda r: "action=receipt-confirm" in r.url) as denied:
        button(sheet,"Записать оплату").click()
    assert denied.value.status==403
    expect(sheet.get_by_text("Владелец не предоставил право принимать оплату.",exact=False)).to_be_visible()
    assert "balance" not in detail() and get("journal",id=order)["balance"]==900000
    delegate(True)
    admin.set_viewport_size(dict(width=390,height=844))
    admin.reload()
    review()
    confirm=button(sheet,"Записать оплату")
    confirm.scroll_into_view_if_needed()
    assert sheet.evaluate("s=>s.scrollWidth<=s.clientWidth+1")
    admin.screenshot(path=folder/"Dental-receipt-mobile.png")
    with admin.expect_response(lambda r: "action=receipt-confirm" in r.url) as accepted:
        confirm.click()
    assert accepted.value.ok
    expect(confirm).to_have_count(0)
    assert detail()["balance"]==get("journal",id=order)["balance"]==600000
    assert sum(i["outstanding"] for i in detail()["items"])==600000
    delegate(False)
    assert "balance" not in detail() and get("journal",id=order)["balance"]==600000
    assert not errors,errors
    browser.close()
    print("PASS owner grants and revokes before confirmation, restricted administrator accepts 3000/9000 on 390px, balance 6000 retained")
