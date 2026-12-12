"""Browser check on a temporary lab with doctor_archive.seed(f). Credentials are supplied over stdin."""
import json
import os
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

with tempfile.TemporaryDirectory(prefix="doctor-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    target=ORIGIN+"/#/clinics/"+f["clinic"]+"?mode=doctors"
    def select(p,name,action):
        button(p,"Действия: "+name).click()
        p.get_by_role("menuitem",name=action,exact=True).click()
        dialog=p.get_by_role("dialog")
        expect(dialog).to_contain_text("Незавершённые наряды")
        return dialog
    admin,_,_=login("administrator")
    admin.goto(target)
    d=select(admin,"Смирнова","В архив")
    expect(d).to_contain_text("только владелец")
    expect(d).not_to_contain_text(f["personal"])
    expect(button(d,"Отправить в архив")).to_have_count(0)
    button(d,"Закрыть").click()
    other=select(admin,"Ким","В архив")
    expect(button(other,"Отправить в архив")).to_be_disabled()
    other.get_by_role("checkbox").check()
    expect(button(other,"Отправить в архив")).to_be_enabled()
    button(other,"Отмена").click()
    print("Administrator OK. Work check required, personal access reserved to owner, no email.",flush=True)
    p,get,post=login("email")
    p.goto(target)
    p.set_viewport_size(dict(width=360,height=800))
    expect(button(p,"Действия: Смирнова")).to_be_visible()
    assert p.locator('.doctor-directory [data-slot="table-container"]').evaluate("el=>el.scrollWidth<=el.clientWidth+1")
    assert button(p,"Действия: Смирнова").evaluate("el=>el.offsetWidth>=44&&el.offsetHeight>=44")
    doctor=f["doctors"][0]
    scope=dict(clinic=f["clinic"],id=doctor)
    current=get("clinic-doctor-review",**scope)
    def restore():
        restore_dialog=select(p,"Смирнова","Восстановить")
        reactivate=button(restore_dialog,"Восстановить врача")
        expect(reactivate).to_be_disabled()
        restore_dialog.get_by_role("checkbox").check()
        reactivate.click()
        expect(restore_dialog).to_have_count(0)
        expect(p.get_by_text("В архиве",exact=True)).to_have_count(0)
    if not current["doctor"]["active"]:
        restore()
    dialog=select(p,"Смирнова","В архив")
    expect(dialog).to_contain_text(f["personal"])
    expect(dialog.get_by_role("link",name="Наряд № 1",exact=False)).to_have_attribute("href","#/orders/"+f["order"])
    archive=button(dialog,"Отправить в архив")
    boxes=dialog.get_by_role("checkbox")
    expect(archive).to_be_disabled()
    boxes.first.check()
    expect(archive).to_be_disabled()
    boxes.last.check()
    expect(archive).to_be_enabled()
    post("invite",id=f["clinic"],clinic_doctor_id=doctor)
    archive.click()
    expect(dialog.get_by_role("alert")).to_contain_text("изменились")
    button(dialog,"Проверить заново").click()
    expect(archive).to_be_disabled()
    expect(boxes.first).not_to_be_checked()
    expect(boxes.last).not_to_be_checked()
    check(p,dialog)
    p.set_viewport_size(dict(width=390,height=844))
    archive.scroll_into_view_if_needed()
    expect(archive).to_be_in_viewport(ratio=0.98)
    assert archive.evaluate("el=>el.offsetHeight>=44")
    assert dialog.locator('label').evaluate_all("els=>els.length===2&&els.every(el=>el.offsetHeight>=44)")
    p.screenshot(path=folder/"Dental-doctor-archive-mobile.png",animations="disabled")
    p.set_viewport_size(dict(width=1366,height=850))
    p.screenshot(path=folder/"Dental-doctor-archive.png",animations="disabled")
    boxes.first.check()
    boxes.last.check()
    archive.click()
    expect(dialog).to_have_count(0)
    expect(p.get_by_text("В архиве",exact=True)).to_be_visible()
    result=get("clinic-doctor-review",**scope)
    assert not result["doctor"]["active"] and result["invitations"]==0 and result["orders"][0]["id"]==f["order"]
    restore()
    assert get("clinic-doctor-review",**scope)["doctor"]["active"]
    assert get("order",id=f["order"])["doctor_id"]==doctor
    assert not errors,errors
    print("Owner OK. Order link, stale invite, renewed checks, archive and restore, history, six viewport sizes and no page errors.")
    browser.close()
