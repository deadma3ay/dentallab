"""Run public UI assets with local synthetic responses. Never log in or write to the site."""
import os
import tempfile
from pathlib import Path
from urllib.parse import urlsplit, parse_qs
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f={"order":"10000000-0000-4000-8000-000000000001","clinic":"20000000-0000-4000-8000-000000000002"}
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]


def check(p,panel):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        p.set_viewport_size(dict(width=w,height=h))
        p.evaluate("()=>document.fonts.ready")
        expect(panel).to_be_visible()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)


with tempfile.TemporaryDirectory(prefix="purpose-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Владелец",
        lab_name="Учебная лаборатория",journal=True)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    sent=[]
    recorded=[]
    searches=[]
    user.update(role="accountant",name="Бухгалтер",journal=False)
    clinic=dict(id=f["clinic"],name="Клиника «Белая линия»")
    purpose="Оплата по счёту № 142, наряды № 31 и 32"
    targets=[dict(number=n,order_id="o"+str(n),item_id=str(n),name="Коронка ZrO₂",teeth=str(10+i),
        clinic_reference="",outstanding=450000,adjustment=0,invoice_number=142 if n<31 else None,
        charged_on="2026-12-01",due_on="2026-12-10") for i,n in enumerate([20,22,25,31,32],1)]
    refs=[dict(label="Счёт № 142",kind="invoice",number="142",orders=["20","22","25"],balance=1350000,applied=1350000),
        dict(label="Наряд № 31",kind="order",number="31",orders=["31"],balance=450000,applied=450000),
        dict(label="Наряд № 32",kind="order",number="32",orders=["32"],balance=450000,applied=200000)]
    detail=dict(count=5,matches=refs,text=purpose,assigned=2000000)
    planned=[dict(t,explicit=True,amount=200000 if n==4 else 450000,purpose_label=refs[max(0,n-2)]["label"])
        for n,t in enumerate(targets)]
    def serve(route):
        req=route.request
        url=urlsplit(req.url)
        if url.netloc!=urlsplit(ORIGIN).netloc:
            return route.abort()
        if url.path!="/api.php":
            if req.method=="GET" and (url.path=="/" or url.path.startswith(("/assets/","/fonts/"))):
                if stage:
                    path=(Path(stage)/(url.path.strip("/") or "index.html")).resolve()
                    assert path.is_relative_to(Path(stage).resolve())
                    return route.fulfill(path=path)
                return route.continue_()
            return route.abort()
        params=parse_qs(url.query)
        action=params["action"][0]
        if req.method=="GET":
            if action=="session":
                return route.fulfill(json=dict(csrf="test-only",user=user,staff_workspaces=[]))
            if action=="notifications":
                return route.fulfill(json=dict(unread=0))
            if action=="finance-clinics":
                return route.fulfill(json=[clinic,dict(id=f["order"],name="Другая клиника")])
            if action=="clinic-advances":
                return route.fulfill(json=dict(available=0,count=len(recorded),rows=recorded))
            if action=="receipt-targets":
                term=params.get("q",[""])[0]
                searches.append(term)
                if term=="123":
                    return route.fulfill(status=503,json=dict(error="Список временно недоступен"))
                return route.fulfill(json=dict(count=5,rows=targets))
            if action=="advance-moves":
                return route.fulfill(json=[])
        else:
            body=req.post_data_json
            sent.append((action,body))
            if action=="receipt-plan":
                if body.get("purpose")!=purpose:
                    return route.fulfill(status=409,json=dict(error="Проверьте назначение платежа"))
                return route.fulfill(json=dict(version="checked",purpose=detail,rows=planned,amount=2000000,free=0,reference=body["reference"]))
            if action=="receipt-confirm":
                recorded.append(dict(id=f["order"],method="bank",reference=body["reference"],payment_purpose=detail,
                    received_on=body["received_on"],amount=2000000,available=0,note=body["note"]))
                return route.fulfill(json=dict(id=f["order"]))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})
    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(7000)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def capture(panel,name):
        check(p,panel)
        panel.screenshot(path=folder/("Dental-purpose-"+name+"-mobile.png"))
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-purpose-"+name+".png"))

    p.goto(ORIGIN+"/#/finance/advances?clinic="+clinic["id"])
    p.get_by_role("combobox").click()
    p.get_by_role("option",name="Другая клиника").click()
    expect(p.get_by_role("button",name="Учесть платёж")).to_have_count(0)
    p.get_by_role("combobox").click()
    p.get_by_role("option",name=clinic["name"]).click()
    p.get_by_role("button",name="Учесть платёж").click()
    dialog=p.get_by_role("dialog")
    expect(dialog).to_contain_text(clinic["name"])
    search=dialog.get_by_label("Найти наряд",exact=True)
    dialog.get_by_label("Сумма оплаты, ₽").fill("1500")
    dialog.locator("[name=reference]").fill("ПП-581")
    selected=dialog.get_by_role("checkbox").first
    selected.check()
    for width in (1366,390):
        p.set_viewport_size(dict(width=width,height=820))
        for term in ("1","123",""):
            search.fill(term)
            if term=="123":
                expect(dialog.get_by_text("Список временно недоступен")).to_be_visible()
                before=len(searches)
                dialog.get_by_role("button",name="Повторить",exact=True).click()
                expect(dialog.get_by_text("Список временно недоступен")).to_be_visible()
                assert len(searches)==before+1
            else:
                expect(selected).to_be_checked()
            expect(search).to_have_value(term)
            assert searches[-1]==term and not sent and not errors,(searches,sent,errors)
            expect(dialog.get_by_label("Сумма оплаты, ₽")).to_have_value("1500")
            expect(dialog.locator("[name=reference]")).to_have_value("ПП-581")
    selected.uncheck()
    print("PASS UX-01/30 receipt search, failed list, one retry, no submit")
    dialog.get_by_label("Сумма оплаты, ₽").fill("20000")
    dialog.locator("[name=reference]").fill("ПП-581")
    dialog.get_by_text("По назначению",exact=True).click()
    field=dialog.locator("[name=purpose]")
    field.fill("Счёт 142 и наряд 73")
    dialog.get_by_role("button",name="Проверить распределение").click()
    expect(dialog.get_by_role("alert")).to_be_visible()
    expect(dialog.locator("[name=amount]")).to_have_value("20000")
    field.fill(purpose)
    dialog.get_by_role("button",name="Проверить распределение").click()
    expect(dialog).to_contain_text("Наряды · 20, 22, 25")
    expect(dialog).to_contain_text("По назначению · 5 нарядов")
    assert not recorded
    capture(dialog,"preview")
    dialog.get_by_role("button",name="Показать по работам").click()
    expect(dialog.get_by_text("№ 32 · Коронка ZrO₂ · 15")).to_be_visible()
    dialog.get_by_role("button",name="Скрыть разбивку").click()
    dialog.get_by_role("button",name="Изменить").click()
    expect(field).to_have_value(purpose)
    capture(dialog,"input")
    dialog.get_by_role("button",name="Проверить распределение").click()
    dialog.get_by_role("button",name="Записать оплату").click()
    p.get_by_role("button",name="История").click()
    expect(dialog).to_contain_text("При регистрации")
    expect(dialog).to_contain_text(purpose)
    capture(dialog,"history")
    assert [a for a,b in sent]==["receipt-plan"]*3+["receipt-confirm"]
    body=sent[-1][1]
    assert body["method"]=="bank" and body["lines"]==[] and not body["auto"] and body["clinic"]==clinic["id"]
    assert body==dict(sent[-2][1],version="checked") and body["purpose"]==purpose and len(recorded)==1
    assert not errors,errors
    print("Local API responses",p.locator("script[type=module]").first.get_attribute("src"))
    print("PASS bank purpose, error, five orders, editable preview, one confirm, history, 6 sizes")
    browser.close()
