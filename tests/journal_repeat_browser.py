"""Browser check on a temporary lab with journal_repeat.seed(f). Credentials are supplied over stdin."""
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
        if w<1024:
            small=panel.locator('button:not([role="checkbox"]), label').evaluate_all("""els=>els.filter(e=>{
                const r=e.getBoundingClientRect()
                return r.width<44||r.height<44
            }).map(e=>[e.textContent,e.offsetWidth,e.offsetHeight])""")
            assert not small,(w,small)

with tempfile.TemporaryDirectory(prefix="repeat-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    def clear():
        draft=get("journal-draft")
        if draft["revision"]:
            post("journal-draft-clear",revision=draft["revision"])
    clear()
    p.goto(ORIGIN+"/#/journal/new")
    button(p,"Белая линия").click()
    expect(p.get_by_text("Для расчёта выберите врача и работу из каталога.")).to_be_visible()
    expect(button(p,"Удалить черновик")).to_be_enabled()
    assert not get("journal-draft")["body"].get("doctor")
    p.goto(ORIGIN+"/#/journal/"+f["order"])
    trigger=button(p,"Повторить состав")
    expect(trigger).to_be_visible()
    clear()
    trigger.click()
    panel=p.locator('[data-slot="dialog-content"]')
    expect(panel).to_be_visible()
    button(panel,"Выбрать все").click()
    expect(button(panel,"В новый наряд · 2")).to_be_enabled()
    panel.get_by_role("checkbox",name="Оттенок · A2").first.click()
    panel.get_by_role("checkbox",name="Материал · Керамика").first.click()
    panel.get_by_role("checkbox",name="Система импланта · QA 01").last.click()
    p.keyboard.press("Escape")
    expect(panel).not_to_be_visible()
    trigger.click()
    expect(button(panel,"В новый наряд · 2")).to_be_enabled()
    expect(panel.get_by_role("checkbox",name="Оттенок · A2").first).to_be_checked()
    check(p,panel)
    for w,h,name in [(1440,950,""),(390,844,"-mobile")]:
        p.set_viewport_size(dict(width=w,height=h))
        panel.screenshot(path=folder/("Dental-repeat"+name+".png"),animations="disabled")
    button(panel,"В новый наряд · 2").click()
    p.wait_for_url("**/#/journal/new?draft=*")
    expect(button(p,"Сохранить заявку")).to_be_disabled()
    expect(button(p,"Принять наряд")).to_have_count(0)
    expect(p.locator("body")).to_contain_text(re.compile(r"10\s*400"))
    expect(button(p,"Удалить черновик")).to_be_enabled()
    body=get("journal-draft")["body"]
    a,b=body["works"]
    assert a["teeth"]==["11"] and a["shade"]=="A2" and not a["implant_system"] and a["material"]=="Керамика"
    assert b["teeth"]==["12"] and not b["shade"] and b["implant_system"]=="QA 01" and not b["material"]
    assert not a.get("note") and not b.get("note") and not body.get("due")
    p.reload()
    expect(p.locator("body")).to_contain_text(re.compile(r"10\s*400"))
    expect(button(p,"Удалить черновик")).to_be_enabled()
    assert get("journal-draft")["body"]==body
    p.goto(ORIGIN+"/#/journal/"+f["order"])
    trigger.click()
    button(panel,"Выбрать все").click()
    button(panel,"В новый наряд · 2").click()
    p.wait_for_url("**/#/journal/new?draft=*")
    expect(button(p,"Удалить черновик")).to_be_enabled()
    assert get("journal-draft&list=1")["count"]==2
    clear()
    assert get("journal-draft")["body"]==body
    clear()
    assert not errors,errors
    browser.close()
    print("PASS Edge, 1440 1024 768 844x390 360 390, 44px targets, recent clinic without doctor, separate fields on 11 and 12, Esc, 10400, reload, independent repeat")
