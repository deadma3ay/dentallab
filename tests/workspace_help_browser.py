"""Test on an isolated pilot with three synthetic logins supplied as JSON on stdin.

Use the keys email (owner), technician, doctor, lab and password. Add administrator,
accountant, courier, storekeeper and purchaser profiles to the technician via
staff-role-add. The doctor belongs to "Клиника проверки". No order data is required.
Leave DENTAL_STAGED_UI unset to check the actual deployed JavaScript and CSS.
"""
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
assert all(f[k].startswith("synthetic-") and f[k].endswith("@example.test") for k in ("email","technician","doctor"))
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
        if w<768:
            for target in ['.topline button','.topline a']:
                assert p.locator(target).evaluate_all("""els=>els.length>0&&els.every(el=>{
                  const r=el.getBoundingClientRect()
                  return r.width>=44&&r.height>=44&&r.right<=innerWidth+1&&r.left>=-1
                })"""),("mobile target",w,target,p.locator(target).evaluate_all("els=>els.map(el=>el.getBoundingClientRect().toJSON())"))

with tempfile.TemporaryDirectory(prefix="help-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
        assert auth["user"]["role"]==dict(email="owner",doctor="clinic",technician="technician")[role] and auth["user"]["lab_id"]==f["lab"]
        if os.environ.get("DENTAL_STAGED_UI"):
            base=Path(os.environ["DENTAL_STAGED_UI"]).resolve()
            def staged(route):
                path=route.request.url.split("?",1)[0].split("#",1)[0].removeprefix(ORIGIN+"/")
                if not path or path.startswith("assets/"):
                    target=(base/(path or "index.html")).resolve()
                    assert target.is_relative_to(base) and target.is_file()
                    route.fulfill(path=target)
                else:
                    route.continue_()
            ctx.route(ORIGIN+"/**",staged)
        p=ctx.new_page()
        def checked(response):
            if "/api.php?" in response.url and response.status>=400:
                errors.append((response.url.split("?")[1].split("&")[0],response.status))
        p.on("response",checked)
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,get,post

    def workspace(p):
        return p.get_by_role("button",name=re.compile("^Рабочее место · "))
    def switch(p,to):
        workspace(p).click()
        p.get_by_role("menuitem",name=to,exact=True).click()
        expect(workspace(p)).to_have_accessible_name(re.compile(" · "+to+"$"))
        print("Workspace",to,flush=True)
    def header(p):
        expect(p.get_by_role("button",name="Помощь",exact=True)).to_have_count(0)
        if workspace(p).count():
            workspace(p).click()
            expect(p.get_by_role("menu")).to_be_visible()
            expect(p.get_by_role("menuitem",name="Где это теперь?",exact=True)).to_have_count(0)
            p.keyboard.press("Escape")

    p,get,post=login("email")
    p.goto(ORIGIN+"/#/journal")
    expect(button(p,"Выбрать наряды")).to_be_visible()
    header(p)
    check(p,p.locator(".topline"))
    p.set_viewport_size(dict(width=1366,height=768))
    p.goto(ORIGIN+"/#/journal?select=print")
    expect(button(p,"Печать нарядов")).to_be_disabled()
    button(p,"Как печатать и собирать наряды?").click()
    expect(p.get_by_text(re.compile("Выбор сохраняется на других страницах журнала"))).to_be_visible()
    p.keyboard.press("Escape")
    button(p,"Отмена").click()
    journal=p.get_by_label("Найти наряд",exact=True)
    journal.fill("тех-наряд")
    expect(p.get_by_text("Перейти к действию")).to_have_count(0)
    print("Owner OK. Header, six viewport sizes, print and inline hint.",flush=True)
    p.context.close()

    p,get,post=login("technician")
    p.goto(ORIGIN+"/#/production")
    header(p)

    switch(p,"Администратор")
    expect(button(p,"Выбрать наряды")).to_be_visible()
    assert p.locator('[aria-label="Разделы"] a:visible').all_text_contents()==["Наряды","Клиники","Прайс","Расчёты"]
    q=p.get_by_label("Найти наряд",exact=True)
    q.fill("оплата труда")
    expect(p.get_by_text("Перейти к действию")).to_have_count(0)
    q.fill("заказчик")
    expect(p.locator(".journal-list a[href='#/clinics']")).to_have_count(0)
    q.clear()
    header(p)

    switch(p,"Бухгалтер")
    header(p)

    switch(p,"Закупщик")

    switch(p,"Кладовщик")
    header(p)

    p.set_viewport_size(dict(width=390,height=844))
    workspace(p).click()
    expect(p.get_by_role("menuitem",name="Курьер",exact=True)).to_be_visible()
    expect(p.get_by_role("menu")).to_have_css("opacity","1")
    p.screenshot(path=folder/"Dental-workspace-roles.png",animations="disabled")
    p.keyboard.press("Escape")
    switch(p,"Курьер")
    header(p)

    assert get("session")["user"]["role"]=="courier"
    switch(p,"Техник")
    expect(p.get_by_role("heading",name="Мои задания")).to_be_visible()
    header(p)
    print("Employee OK. Six roles and administrator navigation.",flush=True)
    p.context.close()

    p,get,post=login("doctor")
    p.goto(ORIGIN+"/#/orders")
    expect(p.locator(".topline")).to_contain_text("Клиника проверки")
    header(p)

    assert not errors,errors
    print("Doctor OK. Correct clinic. No JS or HTTP errors.")
    browser.close()
