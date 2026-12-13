"""Real technician sessions in the synthetic shared-workstation fixture."""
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
with tempfile.TemporaryDirectory(prefix="equipment-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    assert all(f[k].endswith("@example.test") for k in ("technician","second"))
    a,one,_=login("technician")
    b,two,_=login("second")
    p,owner,_=login("email")
    order=f["order"]
    url=ORIGIN+"/#/production?order="
    def view(page,field):
        page.goto(url+f[field])
        page.reload()
        if field=="other":
            page.get_by_label("Код бирки или номер наряда",exact=True).fill(f["other_tag"])
        expect(page.get_by_label("Оборудование задания",exact=True)).to_be_visible()
    def task(actor,field):
        rows=actor("production-queue",tag=f[field+"_tag"])
        return rows[0] if rows else {}
    first=task(one,"order")
    second=task(two,"other")
    if first and not first["started_at"]:
        view(a,"order")
        button(a,"Взять").click()
        expect(button(a,"Освободить станок")).to_be_visible()
        view(b,"other")
        expect(button(b,"Взять")).to_be_disabled()
        expect(b.get_by_text("Ожидает оборудование",exact=False)).to_be_visible()
        b.set_viewport_size(dict(width=390,height=844))
        b.locator(".tech-queue").screenshot(path=folder/"Dental-equipment-busy.png",animations="disabled")
    if first and not task(one,"order")["task_paused_at"] and not second.get("started_at") and second:
        view(a,"order")
        button(a,"Пауза").click()
        dialog=a.get_by_role("dialog")
        dialog.get_by_label("Причина паузы",exact=True).fill("Передача станка коллеге")
        dialog.get_by_role("checkbox",name="Освободить станок до возобновления").click()
        check(a,dialog)
        dialog.screenshot(path=folder/"Dental-equipment-pause.png",animations="disabled")
        button(dialog,"Приостановить").click()
        expect(button(a,"Продолжить")).to_be_enabled()
    if second and not second["started_at"]:
        view(b,"other")
        button(b,"Взять").click()
        expect(button(b,"Освободить станок")).to_be_visible()
        view(a,"order")
        expect(button(a,"Продолжить")).to_be_disabled()
        expect(a.get_by_text("Занято другим заданием",exact=False)).to_be_visible()
    if task(two,"other"):
        view(b,"other")
        if task(two,"other")["equipment"]["held"]:
            button(b,"Освободить станок").click()
            expect(button(b,"Занять станок")).to_be_visible()
        button(b,"Готово").click()
        expect(b.get_by_text(re.compile("Выполнено, ожидает подтверждения"))).to_be_visible()
    if task(one,"order"):
        view(a,"order")
        if task(one,"order")["task_paused_at"]:
            button(a,"Продолжить").click()
            expect(button(a,"Освободить станок")).to_be_visible()
        view(a,"order")
        expect(a.get_by_text(re.compile("Осталось .* мин"))).to_be_visible()
        button(a,"Указать время вручную").click()
        a.get_by_label("Фактическое время, мин",exact=True).fill("45")
        button(a,"Готово").click()
        expect(a.get_by_text(re.compile("Выполнено, ожидает подтверждения"))).to_be_visible()
    p.goto(ORIGIN+"/#/orders/"+order+"?tab=work")
    button(p,"История оборудования").click()
    panel=p.get_by_role("dialog")
    expect(panel).to_contain_text("Возобновление")
    expect(panel).to_contain_text("Пауза задания")
    check(p,panel)
    for w,h,name in [(1440,950,""),(390,844,"-mobile")]:
        p.set_viewport_size(dict(width=w,height=h))
        panel.screenshot(path=folder/("Dental-equipment-history"+name+".png"),animations="disabled")
    result=owner("order",id=order)
    item=result["tasks"][0]
    assert len(item["equipment"]["history"])==2 and item["actual_minutes"]==45
    seconds=item["equipment_seconds"]
    cost=int(result["costs"]["categories"]["equipment"]["actual"])
    assert seconds>0 and cost==seconds*100
    assert result["total"]==450000
    assert not errors,errors
    browser.close()
    print("PASS Edge, assigned A, scanned B, busy, pause, release, resume, reload, two intervals, 45 manual minutes,",
          seconds,"equipment seconds,",cost,"kopecks, 4500 RUB unchanged. 1440 1024 768 844x390 360 390")
