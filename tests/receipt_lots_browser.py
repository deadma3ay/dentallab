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
with tempfile.TemporaryDirectory(prefix="receipt-lots-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login():
        ctx=browser.new_context(viewport=dict(width=1366,height=850),locale="ru-RU")
        token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
        def post(action,**data):
            response=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert response.ok,(action,response.status)
            return response.json()
        post("login", email=fixture["email"],password=fixture["password"])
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
    owner,post=login()
    from datetime import datetime, timezone, timedelta
    def get(action,**values):
        from urllib.parse import urlencode
        return read(owner,action+"&"+urlencode(values))

    tag=uuid.uuid4().hex[:6]
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    import re
    p=owner
    material=post("material",name="Цирконий",sku="LOT-"+tag,unit="г",minimum="3",target="5")["id"]
    supplier=post("supplier",name="Тестовый поставщик "+tag,email="qa@example.test")["id"]
    post("supplier-material",supplier_id=supplier,material_id=material,supplier_sku=tag,preferred=True,unit_price="100")
    batch=post("purchase-prepare",supplier_id=supplier)["id"]
    # Record synthetic events only. No queueing or real payments.
    post("purchase-sent",id=batch)
    info=lambda:get("purchase-batch",id=batch)
    item=info()["items"][0]["id"]
    post("supplier-invoice",id=batch,invoice_number=tag,invoice_date=day,invoice_amount="500",invoice_prices={item:"100"})
    post("purchase-paid",id=batch,paid_on=day,payment_reference="QA-"+tag)
    p.goto(ORIGIN+"/#/purchases/"+batch)
    form=p.locator("form").filter(has=button(p,"Подтвердить приёмку"))
    submit=button(form,"Подтвердить приёмку")
    checked=form.get_by_role("checkbox",name="Фактические количества проверены")
    approval=form.get_by_role("checkbox",name="Сверил документы и подтверждаю фактические цены")
    field=lambda name:form.locator('[name="'+name+'"]')
    def waybill(number):
        field("waybill_number").fill(number)
        field("waybill_date").fill(day)
    waybill("П-"+tag)
    field("actual-"+item).fill("1,25")
    field("lot-"+item).fill("Ц-01")
    field("expires_on-"+item).fill("2030-01-30")
    checked.click()
    button(form,"Ещё партия").click()
    expect(checked).not_to_be_checked()
    second=field("actual-"+item+"-1")
    second.fill("4")
    expect(form).to_contain_text("больше, чем осталось")
    second.fill("1.75")
    label=field("lot-"+item+"-1")
    label.fill(" ц-01 ")
    expect(form).to_contain_text("Одна партия указана дважды")
    label.fill("Ц-02")
    field("expires_on-"+item+"-1").fill("2031-02-02")
    field("unit_cost-"+item+"-1").fill("120")
    expect(form).to_contain_text("Принято 3 г · Осталось 2 г · Стоимость 335,00")
    expect(form).to_contain_text("Партия Ц-02 · по счёту")
    field("cost_review").fill("Согласовано с поставщиком по второй партии")
    checked.click()
    expect(submit).to_be_disabled()
    approval.click()
    expect(submit).to_be_enabled()
    button(form,"Ещё партия").click()
    expect(approval).not_to_be_checked()
    button(form,"Убрать партию 3").click()
    expect(second).to_have_value("1.75")
    approval.click()
    checked.click()
    expect(submit).to_be_enabled()
    form.screenshot(path=folder/"Dental-receipt-lots.png")
    p.set_viewport_size(dict(width=390,height=844))
    assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    form.screenshot(path=folder/"Dental-receipt-lots-mobile.png")
    submit.click()
    expect(p.get_by_text("Письмо о недопоставке",exact=True)).to_be_visible()
    expect(p.get_by_text("Стоимость партий",exact=False)).to_contain_text(re.compile("335,00"))
    partial=info()
    assert partial["status"]=="partial" and len(partial["receipts"])==1
    assert "разница 2 г на сумму 200,00" in partial["discrepancy"]["body"]
    assert get("material",id=material)["stock"]==3000
    p.set_viewport_size(dict(width=1366,height=850))
    history=p.get_by_text("История приёмки",exact=True).locator("../..")
    history.screenshot(path=folder/"Dental-receipt-history.png")
    waybill("П-"+tag)
    field("actual-"+item).fill("2")
    field("lot-"+item).fill("Ц-03")
    checked.click()
    submit.click()
    expect(form).to_contain_text("Эта накладная уже принята")
    assert get("material",id=material)["stock"]==3000
    waybill("Д-"+tag)
    expect(checked).not_to_be_checked()
    checked.click()
    submit.click()
    expect(submit).to_have_count(0)
    expect(p.get_by_text("Письмо о недопоставке",exact=True)).to_have_count(0)
    done=info()
    assert done["status"]=="received" and len(done["receipts"])==2 and done["discrepancy"] is None
    stock=get("material",id=material)
    assert stock["stock"]==5000 and len(stock["lots"])==3
    assert [len(row["lots"]) for row in stock["movements"] if row["kind"]=="purchase"]==[1,2]
    p.goto(ORIGIN+"/#/stock/"+material)
    p.get_by_role("tab",name="Движения",exact=True).click()
    table=p.get_by_role("table",name="Журнал движений")
    expect(table).to_contain_text("Ц-02")
    table.screenshot(path=folder/"Dental-receipt-movements.png")
    assert not errors,errors
    print("OK 1366 + 390, 2 lots 3/5 g, 335 RUB, missing 2 g / 200 RUB, duplicate blocked, final 5 g on 2 receipts")
    browser.close()
