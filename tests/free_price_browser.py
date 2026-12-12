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
with tempfile.TemporaryDirectory(prefix="free-price-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    # Seed a recent doctor and catalogue choice. Never use a real patient's record.
    q=get("journal-quote",**scope)
    assert q["can_waive"] and q["price"]==450000
    post("journal-create",**scope,version=q["version"],kind="single",teeth=["17"],
        shade="A2",due_on=day,handover_mode="self",source="digital")
    p.goto(ORIGIN+"/#/journal/new")
    button(p,"Андреева · Клиника «Линия» · "+tag).click()
    p.get_by_label("Срок",exact=True).fill(day)
    button(p,"Коронка ZrO₂ · ZR-CROWN").click()
    p.get_by_label("Оттенок",exact=True).fill("A2")
    button(p,"11").click()
    agree=p.get_by_role("checkbox",name=re.compile("Без оплаты по этой работе"))
    confirm=button(p,"Принять наряд")
    expect(confirm).to_be_enabled()
    agree.click()
    expect(confirm).to_be_disabled()
    field=p.get_by_label("Основание бесплатной работы")
    reason="Выставочный образец для клиники"
    field.fill(reason)
    expect(confirm).to_be_enabled()
    button(p,"12").click()
    expect(agree).not_to_be_checked()
    button(p,"12").click()
    agree.click()
    field.fill(reason)
    expect(confirm).to_be_enabled()
    p.set_viewport_size(dict(width=390,height=844))
    confirm.scroll_into_view_if_needed()
    assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    p.locator('[aria-label="Расчёт по работам"]').screenshot(path=folder/"Dental-free-price-mobile.png")
    confirm.click()
    p.wait_for_url(re.compile(r"#/journal/[0-9a-f-]{36}"))
    ident=p.url.split("/")[-1]
    card=get("order",id=ident)
    assert not card["total"] and card["items"][0]["no_charge"] and card["price_history"][0]["reason"]==reason
    assert get("journal-quote",**scope)["price"]==450000
    p.set_viewport_size(dict(width=1366,height=850))
    p.goto(ORIGIN+"/#/orders/"+ident+"?tab=history")
    history=p.get_by_role("region",name="История цен")
    expect(history).to_contain_text(reason)
    expect(history).to_contain_text("Без оплаты")
    history.screenshot(path=folder/"Dental-free-price-history.png")
    fixture["doctor"]="doctor-"+str(uuid.uuid4())+"@example.test"
    doc,send=login("doctor",post("invite",id=clinic,clinic_doctor_id=doctor)["token"])
    doctor_view=read(doc,"order&id="+ident)
    assert "price_history" not in doctor_view and reason not in json.dumps(doctor_view,ensure_ascii=False)
    ident=send("new-order",title="Заявка на коронки",source="digital",priority="normal",due_on=day,
        items=[dict(name="Модель",quantity=1,no_charge=True),dict(catalog_id=fixture["catalog"],teeth="15",shade="A2",quantity=1)])["id"]
    doc.goto(ORIGIN+"/#/orders/"+ident)
    expect(doc.get_by_text("Итог после оценки всех позиций",exact=True)).to_be_visible()
    assert get("journal",id=ident)["command"]=="price"
    p.goto(ORIGIN+"/#/orders/"+ident)
    button(p,"Скорректировать цены").click()
    dialog=p.get_by_role("dialog")
    dialog.get_by_role("checkbox",name="Без оплаты по этой позиции").first.click()
    dialog.get_by_label("Причина корректировки").fill(reason)
    dialog.screenshot(path=folder/"Dental-free-price-dialog.png")
    button(dialog,"Сохранить цены").click()
    expect(dialog).to_have_count(0)
    assert get("journal",id=ident)["command"]=="accept"
    state=read(doc,"order&id="+ident)
    assert state["items"][0]["no_charge"] and not state["unpriced"] and state["total"]==450000
    assert reason not in json.dumps(state,ensure_ascii=False)
    doc.reload()
    expect(doc.get_by_text("Без оплаты",exact=True)).to_be_visible()
    admin,_=login("administrator")
    assert not read(admin,"journal-quote&clinic="+clinic+"&catalog_id="+fixture["catalog"]+"&doctor_id="+doctor)["can_waive"]
    assert reason not in json.dumps(read(admin,"order&id="+ident),ensure_ascii=False)
    assert not errors,errors
    browser.close()
    print("OK OR12: mobile quote, changed teeth invalidate waiver, owner history, doctor and administrator privacy, mixed portal order, original 4500 tariff.")
