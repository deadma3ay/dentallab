"""Run public UI assets with local synthetic responses. Never log in or write to the site."""
import os
import io
import hashlib
import zipfile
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
    xml="""<?xml version="1.0"?>
    <Treatment><ProjectGUID>11111111-bbbb-4444-9999-000000000022</ProjectGUID>
    <Patient><PatientName>SECRET_PATIENT</PatientName></Patient><Notes>SECRET_NOTE</Notes>
    <Teeth><Tooth><Number>11</Number><ReconstructionType>AnatomicCrown</ReconstructionType>
    <Material>Zr</Material><ToothShade>A2</ToothShade><MesialConnector>true</MesialConnector></Tooth>
    <Tooth><Number>12</Number><ReconstructionType>AnatomicPontic</ReconstructionType><Material>Zr</Material></Tooth>
    <Tooth><Number>41</Number><ReconstructionType>Antagonist</ReconstructionType></Tooth>
    </Teeth></Treatment>""".encode()
    def archive(path, extra=False):
        result=io.BytesIO()
        with zipfile.ZipFile(result,"w",compression=zipfile.ZIP_DEFLATED) as z:
            z.writestr(path,xml)
            z.writestr("scan.stl",b"ignored")
            if extra:
                z.writestr("extra.dentalProject",xml)
        return result.getvalue()

    saved=[]
    records=[]
    stage=os.getenv("DENTAL_PROJECT_STAGE")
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
            if action=="dental-projects":
                rows=[r for r in records if user["role"]!="technician" or r["state"]=="pending"]
                return route.fulfill(json=dict(rows=rows,more=False,catalog=[item],technicians=[member]))
            options_by_action={"notifications":dict(unread=0),"catalog":dict(rows=[item],total=1),"journal-draft":dict(body=dict(clinic=clinic["id"]),revision=1),
                "journal-suggestions":dict(doctors=[],works=[]),"clinics":[clinic],"clinic-branches":[],
                "clinic-doctors":[dict(id="doctor",name="Врач")],"journal-leads":[member],"production-queue":[],
                "production-coordination":dict(count=0,rows=[]),"production-shifts":[], "journal-calendar":dict(enabled=False)}
            if action in options_by_action:
                return route.fulfill(json=options_by_action[action])
        else:
            assert "SECRET_" not in req.post_data
            data=req.post_data_json
            if action=="journal-draft-save":
                saved.append(data["body"])
                return route.fulfill(json=dict(revision=len(saved)+1,updated_at="2026-12-13T04:11:00+05:00"))
            if action=="journal-forecast":
                return route.fulfill(json=dict(enabled=False))
            if action=="dental-project-submit":
                assert not records and data["source_hash"]==hashlib.sha256(xml).hexdigest()
                assert [t["active"] for t in data["teeth"]]==[True,True,False]
                assert data["technician_id"]=="tech" and data["teeth"][0]["connector"]
                records.append(dict(data,id="project1",revision=1,technician=member["name"],clinic=clinic["name"],
                    state="pending",created_at="2026-12-13T04:11:00+05:00"))
                return route.fulfill(json=dict(id="project1"))
            if action=="dental-project-review":
                assert data["confirmed"] and data["id"]=="project1" and data["decision"]=="approved"
                assert data["works"]==[dict(teeth=["11","12"],catalog_id="item",production_revision=1)]
                records[0].update(state="approved",mapping=[dict(kind="bridge",teeth=["11","12"],item=item,material="Zr",shade="A2")])
                return route.fulfill(json=dict(id="project1"))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})

    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(6500)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def open_form():
        p.goto(ORIGIN+"/#/journal/new")
        p.reload()
        p.get_by_role("button",name="Импорт DentalCAD").click()
    open_form()
    print("Local API responses",p.locator('script[src*="assets/index-"]').first.get_attribute("src"),flush=True)
    panel=p.get_by_role("region",name="Импорт DentalCAD")
    def upload(content,name="case.dentalProject"):
        panel.locator("input[type=file]").set_input_files(dict(name=name,mimeType="application/octet-stream",buffer=content))
    upload(b'<!DOCTYPE test><Treatment/>')
    expect(panel).to_contain_text("внешних ссылок")
    upload(xml.replace(b">12<",b">11<"))
    expect(panel).to_contain_text("повторяющийся")
    upload(archive("../case.dentalProject"),"unsafe.zip")
    expect(panel).to_contain_text("Проверьте ZIP")
    upload(archive("case.dentalProject",True),"two.zip")
    expect(panel).to_contain_text("должен быть один")
    assert not records
    upload(archive("test/case.dentalProject"),"case.zip")
    expect(panel.get_by_text("Промежуточная часть моста",exact=False)).to_be_visible()
    expect(panel.get_by_text("AnatomicPontic",exact=False)).not_to_be_visible()
    panel.get_by_text("Номер проекта",exact=False).click()
    expect(panel.get_by_text("AnatomicPontic",exact=False)).to_be_visible()
    panel.get_by_text("Номер проекта",exact=False).click()
    assert "SECRET_" not in panel.inner_text()
    check(p,panel)
    panel.screenshot(path=folder/"Dental-project-mobile.png")
    p.set_viewport_size(dict(width=1440,height=950))
    panel.screenshot(path=folder/"Dental-project.png")
    panel.get_by_role("button",name="Передать технику").click()
    expect(panel).to_contain_text("На сверке")
    print("PASS XML and ZIP validation, projection and privacy, 6 sizes",flush=True)
    user.update(role="technician",piecework=True,journal=False)
    p.goto(ORIGIN+"/#/production")
    p.reload()
    review=p.get_by_role("region",name="Сверка DentalCAD")
    review.locator(":scope > details > summary").click()
    review.get_by_role("combobox",name="Конструкция · 12").click()
    p.get_by_role("option",name="В мост с 11").click()
    review.get_by_role("combobox",name="Мост · 11, 12").click()
    p.get_by_role("option",name="Коронка",exact=False).click()
    button=review.get_by_role("button",name="Подтвердить сверку")
    expect(button).to_be_disabled()
    review.get_by_role("checkbox").check()
    check(p,review)
    p.set_viewport_size(dict(width=1440,height=950))
    review.screenshot(path=folder/"Dental-project-review.png")
    button.click()
    expect(review).not_to_be_visible()
    user.update(role="owner",piecework=True,journal=True)
    open_form()
    upload(xml)
    expect(panel).to_contain_text("Этот файл уже есть")
    panel.get_by_role("button",name="Заполнить работы").click()
    expect(panel).to_contain_text("Работы из DentalCAD")
    expect(p.get_by_label("Оттенок",exact=True)).to_have_value("A2")
    p.wait_for_timeout(900)
    assert saved[-1]["project_id"]=="project1" and saved[-1]["works"][0]["kind"]=="bridge"
    assert len(records)==1 and not errors,errors
    print("PASS technician bridge, mandatory consent, repeat, prefilled draft. No requests with patient or notes.")
    browser.close()
