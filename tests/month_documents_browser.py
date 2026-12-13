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


with tempfile.TemporaryDirectory(prefix="monthdocs-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Владелец",
        lab_name="Учебная лаборатория",journal=True)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    sent=[]
    recorded=[]
    clinic=dict(id=f["clinic"],name="Клиника «Белая линия»",address="Тестовая, 1")
    doctor=dict(id="d1",name="Смирнова",active=True)
    office=dict(name="Учебная лаборатория")
    day="2026-12-10"
    def preview(params):
        credit=params["use_credit"]==["1"]
        acts=params["with_acts"]==["1"]
        line=dict(name="Коронка ZrO₂ · 11",quantity=1,unit="шт.",unit_price=450000,price_adjustment=0)
        base=dict(client=clinic,seller=office,title="Коронки",operations=[],order_number=41)
        row=dict(doctor=doctor["name"],basis="handoff",first_charge=day,last_charge=day)
        rows=[dict(row,id="A",number=41,amount=900000,state="included",handoffs=[dict(id="r1",day=day,act_id="prior",act_number=25)]),
              dict(row,id="B",number=42,amount=450000,state="partial",handoffs=[dict(id="r2",day=day)]),
              dict(row,id="C",number=43,amount=900000,state="issued",handoffs=[],invoice_number=10,invoice_id="doc",basis="ready")]
        inv=dict(base,period="2026-12",orders=[dict(id="A",number=41,doctor=doctor["name"])],accrual_basis="handoff",
            items=[dict(line,order_number=41),dict(line,name="Коронка ZrO₂ · 12",order_number=41)],
            advance_at_issue=300000 if credit else 0,paid_before_issue=400000 if credit else 100000)
        papers=[dict(kind="invoice",snapshot=inv,total=900000,apply=[dict(reference="ПП-881",amount=300000)] if credit else [])]
        if acts:
            act=dict(base,order_number=42,items=[line],handoff=dict(mode="self",handed_on=day,recipient="Ким"))
            papers.append(dict(kind="act",handoff_id="r2",snapshot=act,total=450000))
        return dict(rows=rows,sets=[],papers=papers,step=1,preview_hash="credit" if credit else "none",invoices=1,acts=int(acts),
            total=900000,advance=inv["advance_at_issue"],paid=100000,balance=900000-inv["paid_before_issue"])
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
            if action=="clinics":
                return route.fulfill(json=[clinic])
            if action=="clinic-doctors":
                return route.fulfill(json=[doctor])
            if action=="journal-month-documents":
                recorded.append(params)
                return route.fulfill(json=preview(params))
        elif action=="journal-month-prepare":
            payload=req.post_data_json
            assert payload["offset"] in (0,1)
            assert payload["offset"]==0 or payload["preparation"]=="verified"
            return route.fulfill(json=dict(offset=payload["offset"]+1,count=2,preparation="verified"))
        elif action=="journal-month-issue":
            sent.append(req.post_data_json)
            if len(sent)==1:
                return route.fulfill(status=409,json=dict(error="Оплаты изменились"))
            return route.fulfill(json=dict(id="pack",files=[dict(id="inv1",kind="invoice",number=12,current=True),
                dict(id="act1",kind="act",number=26,current=True)]))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})
    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(7000)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def capture(panel,name):
        check(p,panel)
        panel.screenshot(path=folder/("Dental-monthdocs-"+name+"-mobile.png"))
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-monthdocs-"+name+".png"))

    def choose(label,value):
        p.get_by_role("combobox",name=label,exact=True).click()
        p.get_by_role("option",name=value,exact=True).click()
    def button(label):
        return p.get_by_role("button",name=label,exact=True)
    p.goto(ORIGIN+"/#/documents/preparation?mode=month&period=2026-12")
    choose("Клиника",clinic["name"])
    expect(p.get_by_text("Ждём полного начисления")).to_be_visible()
    expect(p.get_by_role("link",name="Акт № 25")).to_have_attribute("href","#/documents/prior")
    expect(p.get_by_role("link",name="Счёт № 10")).to_have_attribute("href","#/documents/doc")
    assert recorded[-1]["use_credit"]==["1"]
    expect(p.get_by_text("Зачёт аванса · ПП-881",exact=False)).to_be_visible()
    expect(p.get_by_role("button",name="Счёт по наряду № 41")).to_contain_text("9 000,00")
    capture(p.locator("body"),"preview")
    choose("Документ","2. Акт · № 42 · 10.12.2026 · Ким")
    expect(p.get_by_text("Получатель Ким",exact=False)).to_be_visible()
    capture(p.get_by_role("region",name="Предпросмотр комплекта"),"act")
    choose("Врач",doctor["name"])
    expect(p.get_by_text("Без зачёта общего аванса клиники")).to_be_visible()
    expect(p.get_by_text("Зачёт аванса · ПП-881",exact=False)).to_have_count(0)
    expect(button("Выпустить комплект")).to_be_visible()
    assert recorded[-1]["doctor"]==["d1"] and recorded[-1]["use_credit"]==["0"]
    choose("Врач","Все врачи")
    expect(p.get_by_text("Зачёт аванса · ПП-881",exact=False)).to_be_visible()
    p.get_by_label("Оплатить до").fill("2026-12-29")
    button("Выпустить комплект").click()
    expect(p.get_by_text("Оплаты изменились")).to_be_visible()
    button("Обновить подборку").click()
    expect(p.get_by_text("Оплаты изменились")).to_have_count(0)
    button("Выпустить комплект").click()
    expect(p.get_by_role("link",name="Скачать ZIP")).to_have_attribute("href","/api.php?action=journal-month-zip&id=pack")
    expect(p.get_by_role("link",name="Акт № 26")).to_have_attribute("href","#/documents/act1")
    capture(p.locator("body"),"issued")
    assert len(sent)==2 and sent[0]==sent[1]==dict(clinic=f["clinic"],period="2026-12",doctor="all",use_credit="1",
        with_acts="1",pay_due_on="2026-12-29",preview_hash="credit",preparation="verified"),sent
    assert not errors,errors
    print("Local API responses",p.locator("script[type=module]").first.get_attribute("src"))
    print("PASS monthly UI: scope, exceptions, invoices and act, credit, stale data, ZIP and document links, six sizes")
    browser.close()
