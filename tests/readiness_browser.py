"""Browser check on a temporary lab with readiness.seed(f). Credentials are supplied over stdin."""
import re
from datetime import datetime, timedelta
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
with tempfile.TemporaryDirectory(prefix="readiness-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    p,get,post=login("email")
    target=ORIGIN+"/#/settings/calendar"
    if get("journal-calendar")["calendar"]["revision"]:
        old=get("journal-calendar")["calendar"]
        post("journal-calendar-save",revision=old["revision"],enabled=False)
    p.goto(target)
    expect(p.get_by_text("Рабочие смены",exact=True)).to_be_visible()
    p.get_by_role("checkbox",name="Прогноз срока в новом наряде").click()
    p.get_by_label("Контроль одного изделия, мин").fill("5")
    button(p,"Добавить смену").click()
    button(p,"Сб").click()
    button(p,"Вс").click()
    button(p,"Добавить смену").click()
    button(p,"Сохранить календарь").click()
    expect(p.get_by_text(re.compile("пересекаются смены"))).to_be_visible()
    button(p,"Удалить смену 2").click()
    button(p,"Добавить филиал").click()
    p.get_by_role("combobox",name="Филиал").click()
    p.get_by_role("option",name=re.compile("Центральный")).click()
    p.get_by_label("До клиники, мин").fill("30")
    p.get_by_label("Обратно, мин").fill("45")
    button(p,"Сохранить календарь").click()
    expect(p.get_by_text("Календарь сохранён")).to_be_visible()
    editor=p.locator("fieldset").filter(has_text="Рабочие смены").first
    check(p,editor)
    p.set_viewport_size(dict(width=1440,height=950))
    editor.screenshot(path=folder/"Dental-calendar.png",animations="disabled")
    p.reload()
    expect(p.get_by_label("До клиники, мин")).to_have_value("30")
    employee,read,submit=login("administrator")
    def clear():
        draft=read("journal-draft")
        if draft["revision"]:
            submit("journal-draft-clear",revision=draft["revision"])
    clear()
    today=datetime.fromisoformat(employee.evaluate("""()=>new Intl.DateTimeFormat("sv-SE",
        {timeZone:"Asia/Yekaterinburg"}).format(new Date())""")).date()
    tomorrow=today+timedelta(days=1)
    available=tomorrow.isoformat()+"T09:00"
    body=dict(clinic=f["clinic"],branch=f["branch"],doctor=f["doctors"][0],
        item=dict(id=f["catalog"]),teeth=["11","12"],kind="single",shade="A2",due=today.isoformat(),
        mode="delivery",input="digital",available_at=available)
    submit("journal-draft-save",body=body)
    employee.goto(ORIGIN+"/#/journal/new")
    estimate=employee.get_by_role("region",name="Прогноз срока")
    expect(estimate).to_contain_text("09:25")
    expect(estimate).to_contain_text("10:00")
    expect(estimate).to_contain_text("раньше расчётной даты")
    expect(employee.get_by_label("Срок",exact=True)).to_have_value(today.strftime("%d.%m.%Y"))
    estimate.locator("summary").click()
    expect(estimate.locator("li")).to_have_count(4)
    check(employee,estimate)
    for w,h,name in [(1440,950,""),(390,844,"-mobile")]:
        employee.set_viewport_size(dict(width=w,height=h))
        estimate.screenshot(path=folder/("Dental-readiness"+name+".png"),animations="disabled")
    estimate.get_by_role("button",name=re.compile("Выбрать срок")).click()
    expect(employee.get_by_label("Срок",exact=True)).to_have_value(tomorrow.strftime("%d.%m.%Y"))
    expect(button(employee,"Удалить черновик")).to_be_enabled()
    employee.reload()
    expect(estimate).to_contain_text("09:25")
    expect(employee.get_by_label("Срок",exact=True)).to_have_value(tomorrow.strftime("%d.%m.%Y"))
    expect(employee.get_by_label("Исходники будут готовы в лаборатории")).to_have_value(tomorrow.strftime("%d.%m.%Y 09:00"))
    expect(estimate).not_to_contain_text("раньше расчётной даты")
    assert read("journal")["count"]==0 and not errors,errors
    clear()
    browser.close()
    print("PASS Edge, weekly rota and route, overlap rejected, 1440 1024 768 844x390 360 390, QC at 09:25, clinic at 10:00, staff review, date preserved, explicit choice and reload")
