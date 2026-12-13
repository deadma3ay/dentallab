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
with tempfile.TemporaryDirectory(prefix="charge-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    import re
    p=owner
    clinic=fixture['clinic']
    def set_rule(value):
        p.goto(ORIGIN+"/#/clinics")
        button(p,"Действия: Белая линия").click()
        p.get_by_role('menuitem',name='Основание начисления').click()
        dialog=p.get_by_role("dialog")
        expect(dialog).to_be_visible()
        dialog.get_by_role("combobox").click()
        p.get_by_role("option",name=value,exact=True).click()
        expect(button(dialog,"Сохранить")).to_be_disabled()
        dialog.get_by_role("checkbox").check()
        dialog.screenshot(path=folder/"Dental-accrual-policy.png")
        button(dialog,"Сохранить").click()
        expect(dialog).to_have_count(0)
        expect(p.get_by_text(value,exact=True)).to_be_visible()
    scope=dict(clinic=clinic,catalog_id=fixture["catalog"],doctor_id=fixture["doctors"][0])
    if get("journal-quote",**scope)["accrual_basis"]=="ready":
        set_rule("При получении изделий")
    set_rule("После ОТК всего наряда")
    quote=get("journal-quote",**scope)
    assert quote["accrual_basis"]=="ready"
    order=post("journal-create",**scope,version=quote["version"],kind="single",teeth=["11","12"],
        branch=fixture["branch"],shade="A2",due_on=day,handover_mode="self",source="digital")["id"]
    post("production-source",order_id=order,reference="QA-"+tag)
    for task in get("order",id=order)["tasks"]:
        post("production-finish",order_id=order,id=task["id"],minutes="10")
    journal=ORIGIN+"/#/journal/"+order
    p.goto(journal)
    card=p.get_by_role("dialog")
    expect(card).to_contain_text("после ОТК всего наряда")
    card.get_by_role("checkbox",name="Качество всех изделий проверено").check()
    button(card,"Проверить качество").click()
    expect(card).to_contain_text("Стоимость уже начислена")
    record=get("journal",id=order)
    assert record["balance"]==900000 and not record["handoffs"] and record["charged"]==900000
    card.get_by_text("Учесть оплату за наряд",exact=True).click()
    amount=card.get_by_label("Сумма оплаты, ₽",exact=True)
    expect(amount).to_have_value("9000.00")
    amount.fill("3000")
    card.get_by_label("Номер или основание",exact=True).fill("QA-"+tag)
    expect(card.get_by_role("region",name="Распределение оплаты")).to_contain_text(re.compile(r"Останется по наряду 6\s*000,00"))
    button(card,"Записать оплату").click()
    expect(card).to_contain_text(re.compile("Долг 6.000,00"))
    card.evaluate("node=>node.scrollTop=0")
    p.screenshot(path=folder/"Dental-accrual-ready.png")
    p.set_viewport_size(dict(width=390,height=844))
    assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    expect(card).to_contain_text(re.compile("Долг 6.000,00"))
    p.screenshot(path=folder/"Dental-accrual-mobile.png")
    p.set_viewport_size(dict(width=1700,height=1060))
    p.goto(ORIGIN+"/#/documents/new?order="+order)
    preview=p.get_by_role("complementary",name="Предпросмотр")
    expect(preview).to_contain_text(re.compile("6.000,00"))
    expect(preview).to_contain_text("Начислено после ОТК всего наряда")
    for tooth in ("11","12"):
        expect(preview).to_contain_text("Коронка ZrO₂ · "+tooth)
        expect(preview).to_contain_text("Изготовить коронку · "+tooth)
    expect(p.get_by_text("Выпустить акт",exact=True)).to_have_count(0)
    expect(p.get_by_text("Акты оформляются по фактическим выдачам в журнале.")).to_be_visible()
    def check_lines(root):
        table=root.locator('table[aria-label="Строки документа"]')
        expect(table).to_be_visible()
        p.evaluate("document.fonts.ready")
        assert table.evaluate("""t=>t.parentElement.scrollWidth <= t.parentElement.clientWidth+1 &&
            [...t.querySelectorAll('td')].every(c=>c.scrollWidth <= c.clientWidth+1)""")
        if p.viewport_size["width"]>=1440:
            assert table.evaluate("""t=>[...t.querySelectorAll('th')].every(h=>{
                const r=document.createRange()
                r.selectNodeContents(h)
                return r.getClientRects().length===1
            })""")
        assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    check_lines(preview)
    p.screenshot(path=folder/"Dental-accrual-invoice.png")
    p.set_viewport_size(dict(width=390,height=844))
    button(p,"Предпросмотр").click()
    proof=p.get_by_role("dialog")
    proof.get_by_role("tab",name="Счёт",exact=True).click()
    check_lines(proof)
    proof.locator('table[aria-label="Строки документа"]').scroll_into_view_if_needed()
    p.screenshot(path=folder/"Dental-accrual-phone-preview.png")
    button(proof,"Вернуться к форме").click()
    expect(proof).to_have_count(0)
    p.set_viewport_size(dict(width=1700,height=1060))
    check_lines(preview)
    button(preview,"Выпустить документ").click()
    p.wait_for_url(re.compile(r".*#/documents/[a-f0-9-]{36}.*"))
    billed=get("journal",id=order)
    assert billed["balance"]==600000 and not billed["handoffs"]
    issued=next(d for d in billed["documents"] if d["kind"]=="invoice")
    assert not any(d["kind"]=="act" for d in billed["documents"])
    resp=p.context.request.get(ORIGIN+"/api.php?action=pdf&id="+issued["id"])
    assert resp.ok and resp.body().startswith(b"%PDF")
    (folder/"Dental-accrual-invoice.pdf").write_bytes(resp.body())
    p.goto(journal)
    card.get_by_label("Получатель",exact=True).fill("Администратор клиники")
    card.get_by_role("checkbox",name="Указанные изделия переданы получателю").check()
    button(card,"Сдать").click()
    expect(card).to_contain_text("Получатель Администратор клиники")
    final=get("journal",id=order)
    assert final["balance"]==600000 and final["charged"]==900000 and final["handed_count"]==2
    assert p.context.request.get(ORIGIN+"/api.php?action=pdf&id="+issued["id"]).body()==resp.body()
    expect(button(card,"Предпросмотр акта")).to_be_visible()
    assert not errors,errors
    browser.close()
    print("Public pilot UI OK: rule, QC, 9000 before custody, receipt 3000, 6000 due, invoice preview, PDF identical after handoff, act available, 390px.")
