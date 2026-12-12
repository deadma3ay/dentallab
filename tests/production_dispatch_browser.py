"""Browser check on a temporary lab with production_dispatch.seed(f, browser=True). Credentials are supplied over stdin."""
import re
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
with tempfile.TemporaryDirectory(prefix="dispatch-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
        assert auth["user"]["role"]==("owner" if role=="email" else "technician") and auth["user"]["lab_id"]==f["lab"]
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,get,post
    assert f["technician"].endswith("@example.test")
    p,get,post=login("email")
    order=f["order"]
    url=ORIGIN+"/#/production?order="+order
    calendar=ORIGIN+"/#/settings/calendar"
    if not get("journal-calendar")["calendar"].get("rules"):
        p.goto(calendar)
        button(p,"Добавить правило").click()
        p.get_by_role("combobox",name="Операция",exact=True).click()
        p.get_by_role("option",name=re.compile("CAD")).click()
        p.get_by_role("checkbox",name="Назначать техника автоматически").click()
        p.get_by_label("Оборудование",exact=True).fill("Станция CAD")
        button(p,"Сохранить календарь").click()
        expect(p.get_by_text("Календарь сохранён",exact=True)).to_be_visible()
    p.goto(calendar)
    p.reload()
    expect(p.get_by_role("checkbox",name="Назначать техника автоматически")).to_be_checked()
    rule=p.locator("section").filter(has_text="Назначение техников и оборудование").last
    check(p,rule)
    p.set_viewport_size(dict(width=1440,height=950))
    rule.screenshot(path=folder/"Dental-dispatch-rule.png",animations="disabled")
    crew,read,submit=login("technician")
    crew.goto(url)
    lead=crew.get_by_role("region",name="Координация нарядов")
    button(lead,"Подбор техников").click()
    expect(lead).to_contain_text("Назначение подтверждает владелец")
    expect(lead).not_to_contain_text("₽")
    check(crew,lead)
    crew.set_viewport_size(dict(width=1024,height=810))
    lead.screenshot(path=folder/"Dental-dispatch-lead.png",animations="disabled")
    p.goto(url)
    button(p,"Подобрать техника").first.click()
    dialog=p.get_by_role("dialog")
    expect(dialog).to_contain_text("Рекомендован")
    expect(dialog).to_contain_text("Станция CAD")
    check(p,dialog)
    for w,h,name in [(1440,950,""),(390,844,"-mobile")]:
        p.set_viewport_size(dict(width=w,height=h))
        dialog.screenshot(path=folder/("Dental-dispatch"+name+".png"),animations="disabled")
    button(dialog,"Назначить").click()
    expect(dialog).not_to_be_visible()
    expect(button(p,"Заменить")).to_have_count(1)
    assigned=read("production-queue",order=order)
    assert len(assigned)==1 and assigned[0]["technician_id"]==f["tech"]
    scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    q=get("journal-quote",**scope)
    new=post("journal-create",**scope,branch=f["branch"],version=q["version"],kind="single",
        handover_mode="self",due_on=f["due"],teeth=["14"],shade="A2",source="digital")
    worker=read("production-queue",order=new["id"])
    assert len(worker)==1 and worker[0]["assignment_revision"]==1
    p.goto(ORIGIN+"/#/production?order="+new["id"])
    p.reload()
    button(p,"Заменить").click()
    dialog.locator("summary").click()
    expect(dialog).to_contain_text("Автоматически")
    assert not errors,errors
    browser.close()
    print("PASS Edge, rule saved and reloaded, lead suggestion without money, reviewed assignment, automatic next order, history, 1440 1024 768 844x390 360 390")
