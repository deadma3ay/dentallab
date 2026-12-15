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


with tempfile.TemporaryDirectory(prefix="autointake-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Владелец",
        lab_name="Учебная лаборатория",journal=True)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    sent=[]
    recorded=[]
    clinic=dict(id=f["clinic"],name="Клиника «Белая линия»",address="Тестовая, 1",contact="Регистратура",
        accrual_basis="handoff",accrual_revision=1,allow_partial_handoff=True,intake_rule=None)
    branch=dict(id="40000000-0000-4000-8000-000000000004",contact="Регистратура",name="Центральный",
        address="Тестовая, 1",opens_at="09:00",closes_at="17:00")
    items=[dict(id=str(n),name="Коронка ZrO₂",teeth=str(n),quantity=1,unit="шт.",unit_price=450000,
        price_adjustment=0,shade="А2",quality_checked_at="2026-12-13T04:11:00+05:00",input_kind="digital",
        used_lots=[],cad_blocked=n==12) for n in (11,12)]
    product=dict(id=f["order"],number=1,clinic=clinic["name"],clinic_id=f["clinic"],title="Коронка ZrO₂",
        status="ready",due_on="2026-12-17",source="digital",items=items,next=[],operations=[],reserves=[],history=[],
        messages=[],total=900000,pause_history=[],warranty_item_ids=[],active=True,handover_mode="self",allow_partial_handoff=True,
        lead_history=[],planned_production=True,has_files=True,handed_count=0,checked_count=2,item_count=2,cad_blocked_count=1,
        can_handoff_independent=True,command="files",next_action="Проверить CAD",today="2026-12-13",samples=[],documents=[],
        handoffs=[],waits=[],teeth="11, 12",shades="A2",works="Коронка ZrO₂",responsible="Владелец",accrual_basis="handoff")
    pickup=dict(visit_date="2026-12-16",window_from="09:00",window_to="17:00",contact="Регистратура",shipment_count=2)
    for item in items:
        item.update(input_kind=None,quality_checked_at=None,cad_blocked=False)
    product.update(number=12,doctor="Смирнова",status="new",command="accept",planned_production=False,
        handover_mode=None,source="physical",next_action="Принять заказ",checked_count=0,has_files=False,
        cad_blocked_count=0,priority="normal",branch=branch["name"],total=840000,
        intake_decision=dict(outcome="terms",revision=1,collection=pickup),
        intake=dict(version="review",question=None,missing=[],recipients=[],pending=False,priced=True,missing_plans=0,
            requires_handover=True,accrual_basis="handoff",accrual_revision=2,collection=pickup))
    for item in items:
        item.update(unit_price=420000)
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
            if action=="clinic-branches":
                return route.fulfill(json=[branch,dict(branch,id="40000000-0000-4000-8000-000000000005",
                    name="Второй",address="Тестовая, 2",contact="Новый контакт",opens_at="10:00",closes_at="16:00")])
            if action=="clinics" and user["role"]=="owner":
                return route.fulfill(json=[clinic])
            if action=="journal":
                return route.fulfill(json=product if "id" in params else dict(count=1,page=1,debt=0,rows=[product]))
            if action=="clinic-doctors":
                return route.fulfill(json=[])
            if action=="catalog":
                return route.fulfill(json=dict(rows=[],count=0,page=1))
        else:
            body=req.post_data_json
            if action=="clinic-directory":
                return route.fulfill(json=dict(count=1,page=1,size=20,rows=[clinic]))
            sent.append((action,body))
            if action=="journal-auto-intake":
                clinic["intake_rule"]=dict(mode=body["mode"],accrual=1,revision=1,partial=True)
                return route.fulfill(json=dict(revision=1))
            if action=="status":
                return route.fulfill(status=409,json=dict(error="Обновите заявку"))
            if action=="new-order":
                return route.fulfill(status=409,json=dict(error="Сверьте расчёт"))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})
    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(7000)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def capture(panel,name):
        check(p,panel)
        panel.screenshot(path=folder/("Dental-autointake-"+name+"-mobile.png"))
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-autointake-"+name+".png"))

    def choose(label,value):
        p.get_by_role("combobox",name=label,exact=True).click()
        p.get_by_role("option",name=value,exact=True).click()
    def button(label):
        return p.get_by_role("button",name=label,exact=True)
    p.goto(ORIGIN+"/#/clinics")
    button("Действия: "+clinic["name"]).click()
    p.get_by_text("Автоприём заявок",exact=True).click()
    dialog=p.get_by_role("dialog")
    choose("Как принимать новые заявки","Автоматически · доставка в филиал")
    expect(button("Сохранить")).to_be_disabled()
    dialog.get_by_role("checkbox").click()
    capture(dialog,"settings")
    button("Сохранить").click()
    expect(p.get_by_text("Автоприём · доставка",exact=True)).to_be_visible()
    assert sent==[("journal-auto-intake",dict(clinic=f["clinic"],mode="delivery",confirmed=True,revision=0,accrual=1,partial=True))],sent
    p.goto(ORIGIN+"/#/journal/"+f["order"])
    expect(p.get_by_text("Ручная проверка.",exact=True)).to_be_visible()
    choose("Способ выдачи","Самовывоз")
    p.get_by_text("Забор при приёмке",exact=True).scroll_into_view_if_needed()
    expect(p.get_by_text("[object Object]",exact=False)).to_have_count(0)
    capture(p.locator("body"),"decision")
    button("Принять заказ").last.click()
    expect(p.get_by_text("Обновите заявку",exact=True)).to_be_visible()
    assert sent[-1][0]=="status" and sent[-1][1]["intake_version"]=="review" and sent[-1][1]["handover_mode"]=="self"
    p.goto("about:blank")
    user.update(name="Врач",role="clinic",journal=False,portal_pricing=True,clinic_id=f["clinic"],clinic_doctor_id="doctor")
    p.goto(ORIGIN+"/#/orders/new")
    choose("Что передаёт клиника","Слепок или модель")
    choose("Филиал","Центральный · Тестовая, 1")
    p.get_by_role("checkbox",name="Заказать забор при приёмке наряда").click()
    for key,value in dict(name0="Коронка",shipment_count="3").items():
        p.locator("input[name="+key+"]").fill(value)
    p.get_by_label("Срок",exact=True).fill("17122026")
    p.get_by_label("Дата забора",exact=True).fill("16122026")
    choose("Филиал","Второй · Тестовая, 2")
    expect(p.get_by_role("checkbox",name="Заказать забор при приёмке наряда")).to_be_checked()
    expect(p.locator("[name=shipment_count]")).to_have_value("3")
    expect(p.locator("[name=visit_date]")).to_have_value("2026-12-16")
    expect(p.locator("[name=collection_contact]")).to_have_value("Новый контакт")
    expect(p.locator("[name=window_from]")).to_have_value("10:00")
    expect(p.locator("[name=window_to]")).to_have_value("16:00")
    expect(button("Создать заказ")).to_be_disabled()
    p.get_by_role("checkbox",name="Адрес, время и контакт проверены").click()
    choose("Филиал","Центральный · Тестовая, 1")
    p.get_by_role("checkbox",name="Адрес, время и контакт проверены").click()
    p.get_by_label("Единица расчёта",exact=True).click()
    p.get_by_role("option",name="Отдельные изделия",exact=True).click()
    capture(p.locator("form").first,"pickup")
    p.locator("form").first.evaluate("f=>f.requestSubmit()")
    expect(p.get_by_text("Сверьте расчёт",exact=True)).to_be_visible()
    assert sent[-1][0]=="new-order" and sent[-1][1]["collection"]==dict(pickup,shipment_count="3"),sent[-1]
    assert not errors,errors
    print("Local API responses",p.locator("script[type=module]").first.get_attribute("src"))
    print("PASS auto intake UI: owner permission, review and pickup, doctor window, 6 viewport sizes, no site writes")
    browser.close()
