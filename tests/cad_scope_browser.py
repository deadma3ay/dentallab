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


with tempfile.TemporaryDirectory(prefix="order-notes-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Администратор смены",
        lab_name="Учебная лаборатория",journal=True)
    clinic=dict(name="Белая линия",id=f["clinic"])
    items=[dict(id=str(n),name="Коронка ZrO₂",teeth=str(n),quantity=1,unit="шт.",unit_price=450000,
        price_adjustment=0,shade="А2",quality_checked_at="2026-12-13T04:11:00+05:00",input_kind="digital",
        used_lots=[],cad_blocked=n==12) for n in (11,12)]
    product=dict(id=f["order"],number=1,clinic=clinic["name"],clinic_id=f["clinic"],title="Коронка ZrO₂",
        status="ready",due_on="2026-12-17",source="digital",items=items,next=[],operations=[],reserves=[],history=[],
        messages=[],total=900000,pause_history=[],warranty_item_ids=[],active=True,handover_mode="self",allow_partial_handoff=True,
        lead_history=[],planned_production=True,has_files=True,handed_count=0,checked_count=2,item_count=2,cad_blocked_count=1,
        can_handoff_independent=True,command="files",next_action="Проверить CAD",today="2026-12-13",samples=[],documents=[],
        handoffs=[],waits=[],teeth="11, 12",shades="A2",works="Коронка ZrO₂",responsible="Владелец",accrual_basis="handoff")
    files=[dict(id="scan",title="scan-11-12",format="stl",version_id="cad-"+str(n),version=n,current_version=2,
        decision="approved" if n==1 else "pending",can_scope=n==2,bytes=1000000,uploaded_by="Администратор смены",
        uploaded_at="2026-12-13T04:11:00+05:00") for n in (2,1)]
    def get(action,params):
        if action=="session":
            return dict(csrf="test-only",user=user,staff_workspaces=[])
        if action=="notifications":
            return dict(unread=0)
        if action=="order":
            return dict(product,tasks=[])
        if action=="journal":
            return product if "id" in params else dict(count=1,page=1,debt=0,rows=[product])
        if action=="fittings":
            return dict(options=[],history=[])
        if action=="cad-files":
            return dict(files=files,editable=True,can_upload=True,can_review=True,work_started=True,review_positions=items)
        raise AssertionError(action)

    saved=[]
    def serve(route):
        request=route.request
        url=urlsplit(request.url)
        if url.netloc!=urlsplit(ORIGIN).netloc:
            return route.abort()
        if url.path!="/api.php":
            if request.method=="GET" and (url.path=="/" or url.path.startswith(("/assets/","/fonts/"))):
                return route.continue_()
            return route.abort()
        action=parse_qs(url.query)["action"][0]
        if request.method=="GET":
            return route.fulfill(json=get(action,parse_qs(url.query)))
        data=request.post_data_json
        assert data["item_ids"]==["12"] and data["id"]=="cad-2"
        if action=="cad-scope":
            assert data["confirmed"] and data["note"]=="Изменился только скан 12"
            files[0].update(can_scope=False,scope_names=["Коронка ZrO₂ · 12"],scope_note=data["note"],review_items=["12"],
                scoped_by="Владелец",scoped_at="2026-12-13T04:20:00+05:00")
        else:
            assert action=="cad-decision" and data["decision"]=="approved" and data["existing_work_confirmed"]
            assert data["scoped_at"]==files[0]["scoped_at"] and data["note"]=="Повторить контроль"
            files[0].update(decision="approved",affected_names=["Коронка ZrO₂ · 12"])
        saved.append(action)
        route.fulfill(json=dict(id=data["id"]))

    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(9000)
    p.on("pageerror",lambda e: errors.append(str(e)))
    p.goto(ORIGIN+"/#/orders/"+f["order"]+"?tab=files")
    print("Public assets, all API responses local",p.locator('script[src*="assets/index-"]').first.get_attribute("src"))
    panel=p.locator("article").filter(has_text="Версия 2")
    button=panel.get_by_role("button",name="Зафиксировать состав без согласования")
    expect(button).to_be_disabled()
    panel.get_by_role("textbox").fill("Изменился только скан 12")
    box=panel.get_by_role("checkbox",name="Замена касается")
    tooth=lambda n:panel.get_by_role("checkbox",name="Коронка ZrO₂ · "+str(n))
    tooth(12).check()
    box.check()
    expect(button).to_be_enabled()
    tooth(11).check()
    expect(box).not_to_be_checked()
    tooth(11).uncheck()
    box.check()
    check(p,panel)
    panel.screenshot(path=folder/"Dental-cad-scope-mobile.png",animations="disabled")
    p.set_viewport_size(dict(width=1440,height=950))
    panel.screenshot(path=folder/"Dental-cad-scope.png",animations="disabled")
    button.click()
    expect(panel).to_contain_text("Состав замены · Коронка ZrO₂ · 12")
    expect(tooth(11)).to_have_count(0)
    expect(panel.get_by_role("button",name="Согласовать",exact=True)).to_be_disabled()
    panel.get_by_role("textbox").fill("Повторить контроль")
    panel.get_by_role("checkbox",name="Проверил, как новая версия").check()
    panel.get_by_role("button",name="Согласовать",exact=True).click()
    expect(panel).to_contain_text("Затронутые позиции · Коронка ZrO₂ · 12")
    assert saved==["cad-scope","cad-decision"] and not errors,errors
    print("PASS 6 sizes, changed scope clears consent, fixed 12 on decision, mandatory confirmation and timestamp.")
    p.goto(ORIGIN+"/#/journal/"+f["order"])
    dialog=p.get_by_role("dialog")
    expect(dialog.get_by_text("Ждём согласования CAD",exact=True)).to_be_visible()
    zone=dialog.get_by_role("region",name="Готовые изделия")
    expect(zone).to_contain_text("Коронка ZrO₂ · 11")
    expect(zone).not_to_contain_text("Коронка ZrO₂ · 12")
    expect(zone.get_by_role("button",name="Сдать")).to_be_disabled()
    expect(dialog.get_by_role("link",name="Все файлы наряда")).to_have_attribute("href","#/orders/"+f["order"]+"?tab=files")
    check(p,zone)
    p.set_viewport_size(dict(width=1440,height=1150))
    dialog.screenshot(path=folder/"Dental-cad-scope-handoff.png",animations="disabled")
    assert not errors,errors
    print("PASS journal, 6 sizes, independent handoff only for 11, 12 held, no page errors.")
    browser.close()
