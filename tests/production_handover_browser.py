"""Two technician sessions and the owner. Requires production_handover.prepare on a synthetic shift."""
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
with tempfile.TemporaryDirectory(prefix="handover-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    a,one,start=login("technician")
    b,two,_=login("second")
    p,owner,write=login("email")
    order=f["order"]
    url=ORIGIN+"/#/production?order="+order
    first=one("production-queue",order=order)
    if not first and not two("production-shifts",order=order) and not two("production-queue",order=order):
        # Repeat on a different synthetic item in this same isolated lab.
        scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
        quote=owner("journal-quote",**scope)
        new=write("journal-create",**scope,branch=f["branch"],version=quote["version"],kind="single",
            handover_mode="self",due_on=f["due"],teeth=["12"],shade="A2",source="digital")
        order=new["id"]
        url=ORIGIN+"/#/production?order="+order
        write("production-source",order_id=order,reference="QA-"+new["case_code"])
        job=one("production-queue",order=order)[0]
        start("production-start",id=job["id"],order_id=order,start_version=job["start_version"])
        first=one("production-queue",order=order)
    if first and not first[0].get("shift_pending"):
        a.goto(url)
        button(a,"Передать смену").click()
        dialog=a.get_by_role("dialog")
        dialog.get_by_role("combobox").click()
        a.get_by_role("option",name="Техник Б").click()
        dialog.get_by_label("Выполнено за эту смену, %").fill("40")
        dialog.get_by_label("Что осталось сделать").fill("Проверить край и закончить моделирование")
        check(a,dialog)
        for w,h,name in [(1440,950,""),(390,844,"-mobile")]:
            a.set_viewport_size(dict(width=w,height=h))
            dialog.screenshot(path=folder/("Dental-handover"+name+".png"),animations="disabled")
        button(dialog,"Предложить передачу").click()
        expect(button(a,"Запрос передачи")).to_be_visible()
        expect(button(a,"Готово")).to_have_count(0)
        if not one("production-queue",order=order)[0]["task_paused_at"]:
            job=one("production-queue",order=order)[0]
            start("production-task-pause",id=job["id"],order_id=order,reason="Ожидание приёмки")
    if two("production-shifts",order=order):
        assert not two("production-queue",order=order)
        b.goto(url)
        card=b.get_by_role("article",name="Входящая передача")
        expect(card).to_contain_text("Проверить край")
        expect(card).to_contain_text("60 %")
        expect(card).not_to_contain_text("₽")
        check(b,card)
        expect(card).to_contain_text("пауза закончится")
        card.screenshot(path=folder/"Dental-handover-offer.png",animations="disabled")
        button(card,"Принять смену").click()
        expect(button(b,"Готово")).to_be_visible()
        expect(card).to_have_count(0)
    assert not one("production-queue",order=order)
    if two("production-queue",order=order):
        b.goto(url)
        b.reload()
        expect(b.get_by_text("распределено 40 %",exact=False)).to_be_visible()
        assert two("production-queue",order=order)[0]["shift_allocated"]==4000
        button(b,"Готово").click()
        expect(b.get_by_text(re.compile("Выполнено, ожидает подтверждения"))).to_contain_text("210")
    p.goto(ORIGIN+"/#/orders/"+order+"?tab=work")
    button(p,"История смен").click()
    history=p.get_by_role("dialog")
    expect(history).to_contain_text("Принято")
    expect(history).to_contain_text("доля 40 %")
    expect(history).to_contain_text("ожидание")
    expect(history).to_contain_text("Техник Б")
    check(p,history)
    p.set_viewport_size(dict(width=1440,height=950))
    history.screenshot(path=folder/"Dental-handover-history.png",animations="disabled")
    rows=owner("piecework")["rows"]
    current=[r for r in rows if r["order_id"]==order]
    assert len(current)==2 and sorted(r["amount"] for r in current)==[14000,21000]
    assert not errors,errors
    browser.close()
    print("PASS Edge, A offers 40%, B accepts and finishes after reload, A no longer assigned, history for owner, 140+210. 1440 1024 768 844x390 360 390")
