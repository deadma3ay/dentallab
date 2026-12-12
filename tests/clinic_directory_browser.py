"""Live clinic directory. Use journal_shift.setup(), clinic_directory.seed(f), then add 21 numbered 'Клиника проверки' cards."""
import json
import os
import re
import sys
import tempfile
import uuid
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert all(f[k].startswith("synthetic-") and f[k].endswith("@example.test") for k in ("email",))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]

def button(p,text):
    return p.get_by_role("button",name=text,exact=True)

def check(p,panel):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        p.set_viewport_size(dict(width=w,height=h))
        p.evaluate("()=>document.fonts.ready")
        expect(panel).to_be_visible()
        p.evaluate("""async()=>{await new Promise(r=>requestAnimationFrame(r))
          await Promise.all(document.getAnimations().filter(a=>a.effect.getTiming().iterations!==Infinity)
            .map(a=>a.finished.catch(()=>{}))) }""")
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)

with tempfile.TemporaryDirectory(prefix="clinics-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU")
        def get(action,**params):
            res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
            assert res.ok,(action,res.status)
            return res.json()
        token=get("session")["csrf"]
        def post(action,**data):
            res=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert res.ok,(action,res.status)
            return res.json()
        post("login",email=f[role],password=f["password"])
        auth=get("session")
        token=auth["csrf"]
        assert auth["user"]["role"]==("owner" if role=="email" else "administrator") and auth["user"]["lab_id"]==f["lab"]
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,get,post
    assert f["administrator"].endswith("@example.test")
    p,get,post=login("administrator")
    seen=[]
    def record(request):
        if "action=clinic-directory" in request.url:
            seen.append((request.method,request.url))
    p.on("request",record)
    p.goto(ORIGIN+"/#/clinics")
    panel=p.get_by_role("region",name="Реестр клиник")
    q=panel.get_by_label("Найти клинику",exact=True)
    dialog=p.get_by_role("dialog")
    rows=panel.locator("tbody tr")
    def lookup(text,number):
        q.fill(text)
        expect(panel).to_contain_text("Найдено · "+str(number))
        expect(rows).to_have_count(min(number,20))
    def back():
        p.get_by_role("link",name="Назад",exact=True).first.click()
        expect(panel).to_be_visible()
    def type_value(label,value):
        dialog.get_by_label(label,exact=True).fill(value)
    def submit(label="Сохранить",status=409):
        with p.expect_response(lambda r:r.url.endswith("action=clinic") and r.request.method=="POST") as reply:
            button(dialog,label).click()
        assert reply.value.status==status,(reply.value.status,reply.value.json().get("error"))
    expect(rows).to_have_count(20)
    # A previous run's separate clinic also matches through its contact "Сотрудник проверки".
    before=post("clinic-directory",q="Клиника при филиале")["count"]
    lookup("клиника проверки",21+before)
    button(panel,"Далее").click()
    expect(rows).to_have_count(1+before)
    expect(panel).to_contain_text("2 из 2")
    panel.get_by_role("link",name="Клиника проверки 20",exact=True).click()
    expect(p.get_by_role("heading",name="Клиника проверки 20",exact=True)).to_be_visible()
    expect(p.get_by_text("Финансы за всё время")).to_have_count(0)
    back()
    expect(q).to_have_value("клиника проверки")
    expect(panel).to_contain_text("2 из 2")
    lookup("Артем",1)
    doctor=panel.get_by_role("link",name="Врач · Артём Петров",exact=True)
    expect(doctor).to_be_visible()
    p.screenshot(path=folder/"Dental-clinic-doctor.png",animations="disabled")
    doctor.click()
    expect(p.get_by_role("heading",name="Врачи",exact=True)).to_be_visible()
    expect(p.get_by_text("Артём Петров",exact=True)).to_be_visible()
    back()
    expect(q).to_have_value("Артем")
    lookup("Березовая",1)
    branch=panel.get_by_role("link",name=re.compile("Филиал · Южный"))
    expect(branch).to_be_visible()
    check(p,panel)
    assert panel.locator('[data-slot="table-container"]').evaluate("el=>el.scrollWidth<=el.clientWidth+1")
    assert rows.first.locator('button').first.evaluate("el=>el.offsetWidth>=44&&el.offsetHeight>=44")
    p.screenshot(path=folder/"Dental-clinic-mobile.png",animations="disabled")
    branch.click()
    expect(p.get_by_role("heading",name="Филиалы",exact=True)).to_be_visible()
    back()
    p.set_viewport_size(dict(width=1366,height=930))
    lookup("неизвестный врач",0)
    expect(panel).to_contain_text("Клиники не найдены")
    lookup("8 900 000 01 02",1)
    expect(panel).to_contain_text("Белая линия")
    assert len(seen)>=6 and all(verb=="POST" and url.endswith("?action=clinic-directory") for verb,url in seen)
    print("Directory OK. Administrator, 20 +",1+before,"saved filter and page, doctor, branch, phone, empty search. No query in URL.",flush=True)
    button(panel,"Сбросить").click()
    expect(rows).to_have_count(20)
    button(p,"Добавить клинику").click()
    type_value("Название клиники","ООО «Медцентр-Север»")
    submit()
    similar=dialog.get_by_role("region",name="Похожие клиники")
    expect(similar).to_contain_text("Совпадение · Название")
    similar.get_by_role("link",name="Белая линия",exact=True).click()
    expect(p.get_by_role("heading",name="Белая линия",exact=True)).to_be_visible()
    back()
    target="Клиника при филиале"
    existing=post("clinic-directory",q=target)
    button(p,"Добавить клинику").click()
    type_value("Название клиники",target)
    assert dialog.locator('[name="name"]').evaluate("el=>el.offsetTop===el.form.querySelector('[name=legal_name]').offsetTop")
    type_value("ИНН","7712345678")
    submit()
    expect(similar).to_contain_text("Совпадение · ИНН")
    confirm=similar.get_by_role("checkbox")
    create=button(dialog,"Создать отдельную клинику")
    expect(create).to_be_disabled()
    expect(similar).to_be_focused()
    assert create.evaluate("el=>el.getBoundingClientRect().bottom<=el.closest('[role=dialog]').getBoundingClientRect().bottom+1")
    p.screenshot(path=folder/"Dental-clinic-review.png",animations="disabled")
    check(p,dialog)
    p.set_viewport_size(dict(width=1366,height=930))
    create.scroll_into_view_if_needed()
    expect(create).to_be_in_viewport(ratio=0.98)
    confirm.click()
    expect(create).to_be_enabled()
    type_value("Контактное лицо","Сотрудник проверки")
    expect(similar).to_have_count(0)
    submit()
    expect(create).to_be_disabled()
    confirm.click()
    if existing["count"]:
        button(dialog,"Отмена").click()
    else:
        submit("Создать отдельную клинику",200)
        expect(p.get_by_role("heading",name=target,exact=True)).to_be_visible()
        back()
    lookup("ИНН 7712345678",2)
    assert post("clinic-directory",q=target)["count"]==1
    print("Duplicate OK. Existing link, six screen sizes, explicit confirmation reset after edit, one separate clinic.",flush=True)
    button(panel,"Действия: Белая линия").click()
    p.get_by_role("menuitem",name="Редактировать",exact=True).click()
    expect(dialog.get_by_label("ИНН",exact=True)).to_have_value("7712345678")
    button(dialog,"Дополнительные реквизиты").click()
    expect(dialog.get_by_label("Расчётный счёт",exact=True)).to_have_value("40702000000000000001")
    owner,fetch,save=login("email")
    new_contact="QA-"+uuid.uuid4().hex[:8]
    save("clinic",id=f["clinic"],contact=new_contact)
    type_value("Контактное лицо","Устаревшая запись")
    submit()
    expect(dialog).to_contain_text("Карточка уже изменена")
    assert fetch("clinic-overview",clinic=f["clinic"])["party"]["contact"]==new_contact
    button(dialog,"Отмена").click()
    owner.goto(ORIGIN+"/#/clinics")
    owner.get_by_label("Найти клинику",exact=True).fill("ИНН 7712345678")
    expect(owner.locator(".clinic-directory tbody tr")).to_have_count(2)
    button(owner,"Действия: Белая линия").click()
    expect(owner.get_by_role("menuitem",name="Прайс",exact=True)).to_be_visible()
    assert not errors,errors
    print("Edit OK. Bank details loaded, stale change refused, owner data intact, owner price action available, no JS errors.")
    browser.close()
