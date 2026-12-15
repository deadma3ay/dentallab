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


with tempfile.TemporaryDirectory(prefix="project-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    next_tech=dict(id="tech2",name="Второй техник")
    project="40000000-0000-4000-8000-000000000004"
    row=dict(id=project,clinic_id=clinic["id"],clinic=clinic["name"],technician=member["name"],technician_enabled=False,
        technician_id=member["id"],assignment_revision=0,state="pending",revision=2,created_at="2026-12-13T04:11:00+05:00",
        guid="11111111-bbbb-4444-9999-000000000022",teeth=[dict(type="AnatomicCrown",tooth="12",active=True,shade="A2",material="Zr")],
        draft=dict(revision="initial",mode="compatible"),transfers=[])
    alert=dict(type="project_transfer",id="alert",target="dental_project",reference_id=project,read_at=None,
        deliver_at="2026-12-13T04:15:00+05:00",reference_label=clinic["name"]+" · DentalCAD · версия 2")
    actions=[]
    draft=dict(clinic=clinic["id"],branch="",doctor="doctor",due="2026-12-17",reference="М-145")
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
                return route.fulfill(json=dict(unread=int(not alert["read_at"]),messages=True,total=1,rows=[alert]))
            if action=="dental-projects":
                if "focus" in params:
                    assert params["focus"]==[project]
                elif params.get("id")!=[project]:
                    errors.append("missing focus")
                return route.fulfill(json=dict(rows=[] if user["role"]=="technician" and row["state"]!="pending" else [row],
                    more=False,technicians=[next_tech],catalog=[item]))
            payloads={"catalog":dict(rows=[item],total=1),"journal-draft":dict(body=draft,revision="next"),"journal-suggestions":dict(doctors=[],works=[]),
                "journal-leads":[member],"clinics":[clinic],"clinic-branches":[],"clinic-doctors":[dict(id="doctor",name="Смирнова")],
                "journal-reference":dict(reference="М-145",matches=[]),"journal-calendar":dict(enabled=False),
                "journal-quote":dict(item=dict(name=item["name"],unit="шт.",price=450000,base_price=450000,source="catalog",clinic_bp=0,eligible=True))}
            if action in payloads:
                return route.fulfill(json=payloads[action])
        else:
            body=req.post_data_json
            if action=="journal-forecast":
                return route.fulfill(json=dict(enabled=False))
            if action=="journal-draft-save":
                assert body["body"]["reference"]==draft["reference"] and body["body"]["project_id"]==project
                return route.fulfill(json=dict(revision="last"))
            actions.append(action)
            if action=="notification-read":
                assert body["id"]==alert["id"]
                alert.update(read_at="2026-12-13T04:22:00+05:00")
                return route.fulfill(json=dict(ok=True))
            if action=="dental-project-transfer":
                assert body["technician_id"]=="tech2" and body["assignment_revision"]==0 and body["reason"]=="Смена исполнителя"
                row.update(technician=next_tech["name"],technician_id="tech2",assignment_revision=1,technician_enabled=True,
                    transfer_reason=body["reason"],transfers=[dict(previous=member["name"],technician=next_tech["name"],
                    reason=body["reason"],revision=1,author="Владелец",changed_at="2026-12-13T04:20:00+05:00")])
                return route.fulfill(json=dict(id=project))
            if action=="dental-project-review":
                assert body["assignment_revision"]==1 and body["confirmed"] and body["works"][0]["teeth"]==["12"]
                row.update(state="approved",note=body["note"],mapping=[dict(kind="single",item=item,teeth=["12"],shade="A2",material="Zr")])
                return route.fulfill(json=dict(id=project))
            if action=="dental-project-open":
                assert body==dict(id=project,draft_revision="initial")
                draft.update(project_id=project,works=[dict(row["mapping"][0],key=project,input="digital")])
                return route.fulfill(json=dict(revision="next"))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})
    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(7000)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def follow(role,kind,title):
        user.update(role=role,journal=role!="technician",piecework=True)
        alert.update(type=kind,id=kind,read_at=None)
        p.goto(ORIGIN+"/#/notifications")
        p.reload()
        link=p.get_by_role("link",name=title)
        expect(link).to_be_visible()
        assert link.get_attribute("href").endswith("?project="+project)
        link.click()
    def capture(panel,name):
        check(p,panel)
        panel.screenshot(path=folder/("Dental-notice-"+name+"-mobile.png"),animations="disabled")
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-notice-"+name+".png"),animations="disabled")

    follow("owner","project_transfer","Выбрать нового техника")
    print("Local API responses",p.locator('script[src*="assets/index-"]').first.get_attribute("src"),flush=True)
    office=p.get_by_role("region",name="Сверка проекта")
    expect(office).to_contain_text("доступа")
    move=office.get_by_role("button",name="Передать сверку")
    expect(move).to_be_disabled()
    office.get_by_label("Основание передачи").fill("Смена исполнителя")
    capture(office,"transfer")
    move.click()
    expect(office).to_contain_text("Сверка передана")
    office.locator("summary").filter(has_text="История передач").click()
    expect(office).to_contain_text("Смена исполнителя")
    print("PASS owner transfer, required reason, revision, history",flush=True)
    follow("technician","project_review","Сверить работы DentalCAD")
    panel=p.get_by_role("region",name="Сверка DentalCAD")
    expect(panel).to_contain_text("Смена исполнителя")
    panel.get_by_role("combobox",name="Зуб 12").click()
    p.get_by_role("option",name="Коронка").click()
    panel.get_by_label("Результат сверки").fill("Материал подтверждён")
    panel.get_by_role("checkbox").check()
    capture(panel,"tech")
    panel.get_by_role("button",name="Подтвердить сверку").click()
    expect(p.get_by_text("Результат отправлен",exact=False)).to_be_visible()
    print("PASS technician deep link, one assigned version, confirmation",flush=True)
    row["draft"]["mode"]="busy"
    follow("administrator","project_approved","Техник подтвердил")
    expect(office.get_by_role("link",name="Продолжить черновик")).to_be_visible()
    expect(office.get_by_role("button",name="В отдельный черновик")).to_be_enabled()
    expect(office.get_by_role("button",name="Перенести в черновик")).not_to_be_visible()
    row["draft"]["mode"]="compatible"
    p.reload()
    expect(office).to_contain_text("Материал подтверждён")
    capture(office,"result")
    office.get_by_role("button",name="Перенести в черновик").click()
    expect(p.get_by_role("region",name="Импорт DentalCAD")).to_contain_text("Работы из DentalCAD")
    expect(p.get_by_label("Оттенок",exact=True)).to_have_value("A2")
    expect(p.get_by_label("Срок",exact=True)).to_have_value("17.12.2026")
    p.wait_for_timeout(650)
    assert actions==["notification-read","dental-project-transfer","notification-read","dental-project-review",
        "notification-read","dental-project-open"] and not errors,(actions,errors)
    print("PASS three inbox links, 6 sizes, busy protected and same-clinic draft opened once. No new order.")
    browser.close()
