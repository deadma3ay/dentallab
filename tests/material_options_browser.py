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


with tempfile.TemporaryDirectory(prefix="material-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Администратор смены",
        lab_name="Учебная лаборатория",journal=True)
    clinic=dict(id=f["clinic"],name="Белая линия")
    member=dict(id="tech",name="Техник смены")
    item=dict(id="item",sku="ZR-1",name="Коронка ZrO₂",unit="шт.",journal_kind="ask",
        production_revision=1,material="Zr",implant_required=False)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    items=[dict(id=str(n),name="Коронка ZrO₂",teeth=str(n),quantity=1,unit="шт.",unit_price=450000,
        price_adjustment=0,shade="А2",quality_checked_at=None,input_kind="digital",
        used_lots=[],cad_blocked=False) for n in (11,12)]
    product=dict(id=f["order"],number=1,clinic=clinic["name"],clinic_id=f["clinic"],title="Коронка ZrO₂",
        status="production",shortage=True,paused=False,due_on="2026-12-17",source="digital",items=items,next=[],operations=[],reserves=[],history=[],
        messages=[],total=900000,pause_history=[],warranty_item_ids=[],active=True,handover_mode="self",allow_partial_handoff=True,
        lead_history=[],planned_production=True,has_files=True,handed_count=0,checked_count=0,item_count=2,cad_blocked_count=0,
        can_handoff_independent=True,command="open",next_action="Открыть",today="2026-12-13",samples=[],documents=[],
        handoffs=[],waits=[],teeth="11, 12",shades="A2",works="Коронка ZrO₂",responsible="Владелец",accrual_basis="handoff")
    materials=[dict(id=sku,name=name,unit=unit,sku=sku,available=free) for sku,name,unit,free in [
        ("ZR-1","Цирконий A2","г",0),("ZR-2","Цирконий A2 Plus","г",2250),
        ("ZR-3","Цирконий A2 Classic","г",750),("PR-1","Праймер","мл",0),("PR-2","Праймер Pro","мл",250)]]
    step=dict(name="Фрезеровка",minutes=12,assignee="",technician_id=member["id"],material_id="ZR-1",quantity=2000,
        replacement_ids=[],extra_materials=[dict(material_id="PR-1",quantity=500,replacement_ids=[])])
    item.update(production_template=[step],price=450000,active=True,quality_checks=[])
    task=dict(id="task",name=step["name"],item_name=item["name"],item_teeth="12",material="Цирконий A2",
        material_id="ZR-1",material_sku="ZR-1",unit="г",required_quantity=2000,reserved_quantity=1000,
        material_options=materials[:2],material_revision=1,extra_materials=[
          dict(material="Праймер",material_id="PR-1",material_sku="PR-1",unit="мл",ordinal=1,
              material_options=materials[3:],required_quantity=500,reserved_quantity=0)])
    sent=[]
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
            if action=="journal":
                return route.fulfill(json=product if "id" in params else dict(count=1,page=1,debt=0,rows=[product]))
            if action=="production-queue":
                assert params.get("order")==[f["order"]]
                return route.fulfill(json=[task])
            payloads={"notifications":dict(unread=0),"journal-leads":[member],"fittings":dict(options=[],history=[]),
                "catalog":item,"technicians":[member],"piecework-settings":dict(codes=[]),"stock":materials,
                "stock-units":[["шт.","Штука (шт.)"]]}
            if action in payloads:
                return route.fulfill(json=payloads[action])
        else:
            body=req.post_data_json
            sent.append((action,body))
            if action=="production-template":
                return route.fulfill(json=dict(id=item["id"],production_revision=2))
            if action=="production-material-change":
                if body["material_id"]=="ZR-2":
                    task.update(material_id="ZR-2",material_sku="ZR-2",material=materials[1]["name"],
                                material_revision=2,reserved_quantity=2000)
                else:
                    task["extra_materials"][0].update(material_id="PR-2",material_sku="PR-2",material=materials[4]["name"],
                        reserved_quantity=250)
                return route.fulfill(json=dict(id="task",material_revision=task["material_revision"]))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})
    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(7000)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def capture(panel,name):
        check(p,panel)
        panel.screenshot(path=folder/("Dental-swap-"+name+"-mobile.png"))
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-swap-"+name+".png"))

    p.goto(ORIGIN+"/#/catalog/item")
    p.locator("summary").filter(has_text="Замены для ZR-1").click()
    template=p.locator("details").filter(has_text="Замены для ZR-1")
    assert template.get_by_role("checkbox").count()==2
    template.get_by_role("checkbox",name="Цирконий A2 Plus",exact=False).check()
    capture(template,"rule")
    p.locator("summary").filter(has_text="Замены для PR-1").click()
    p.get_by_role("checkbox",name="Праймер Pro",exact=False).check()
    p.get_by_role("button",name="Сохранить шаблон").click()
    expect(p.get_by_text("Шаблон сохранён")).to_be_visible()
    saved=sent[0][1]
    assert saved["steps"][0]["replacement_ids"]==["ZR-2"] and saved["production_revision"]==1
    assert saved["steps"][0]["extra_materials"][0]["replacement_ids"]==["PR-2"]
    print("PASS per-line material rules, matching units and template revision",flush=True)
    p.goto(ORIGIN+"/#/journal/"+f["order"])
    shortage=p.get_by_role("region",name="Дефицит материалов")
    expect(shortage).to_contain_text("Хватает на всё задание · ZR-2")
    capture(shortage,"waiting")
    def choose(sku):
        shortage.get_by_role("button",name="Проверить замены").first.click()
        dialog=p.get_by_role("dialog",name="План материала")
        dialog.get_by_role("combobox").click()
        expect(p.get_by_role("option")).to_have_count(2)
        p.get_by_role("option",name=sku,exact=False).click()
        dialog.get_by_label("Причина изменения").fill("Согласовано при приёмке")
        return dialog
    dialog=choose("ZR-2")
    expect(dialog).to_contain_text("В новый резерв попадёт 2 из 2 г")
    capture(dialog,"full")
    dialog.get_by_role("button",name="Подтвердить замену").click()
    expect(shortage.get_by_role("button",name="Проверить замены")).to_have_count(1)
    assert sent[1][1]["expected_reserve"]==2000 and not sent[1][1]["accept_shortage"]
    dialog=choose("PR-2")
    submit=dialog.get_by_role("button",name="Подтвердить замену")
    expect(submit).to_be_disabled()
    dialog.get_by_role("checkbox").check()
    expect(submit).to_be_enabled()
    amount=dialog.get_by_label("Норма на всё задание",exact=False)
    amount.fill("0,6")
    expect(submit).to_be_disabled()
    amount.fill("0,5")
    capture(dialog,"partial")
    dialog.get_by_role("checkbox").check()
    submit.click()
    expect(shortage).to_contain_text("Не хватает 0,25 мл")
    change=sent[2][1]
    assert change["previous_material_id"]=="PR-1" and change["accept_shortage"] and change["expected_reserve"]==250
    assert change["material_revision"]==2 and change["order_id"]==f["order"] and change["id"]=="task"
    assert len(sent)==3 and not errors,errors
    print("Local API responses",p.locator("script[type=module]").first.get_attribute("src"))
    print("PASS journal, full and partial replacement, changed quantity resets consent, 6 sizes")
    browser.close()
