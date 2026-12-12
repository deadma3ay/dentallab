"""Opt-in browser timing for the synthetic clinic in clarifications.browser_fixture."""
import json
import math
import os
import statistics
import sys
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert all(f[name].endswith("@example.test") for name in ("administrator","doctor","email"))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]


def measure(browser):
    def login(role):
        ctx=browser.new_context(viewport=dict(width=390,height=844) if role=="doctor" else dict(width=1366,height=850),locale="ru-RU")
        auth_url=ORIGIN+"/api.php?action=session"
        csrf=ctx.request.get(auth_url).json()["csrf"]
        def post(action,**data):
            r=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":csrf,"X-Request-Id":str(uuid.uuid4())})
            assert r.ok,(action,r.status)
            return r.json()
        post("login",email=f[role],password=f["password"])
        auth=ctx.request.get(auth_url).json()
        csrf=auth["csrf"]
        u=auth["user"]
        assert u["lab_id"]==f["lab"] and u["role"]==("clinic" if role=="doctor" else role)
        if role=="doctor":
            assert u["clinic_doctor_id"]==f["doctors"][0] and u["clinic_id"]==f["clinic"]
        else:
            assert u["journal"] and u["lab_name"]=="Приём заявок · тест"
        p=ctx.new_page()
        p.set_default_timeout(12000)
        return p,post,u["id"]
    admin,post,_=login("administrator")
    clinic,send,person=login("doctor")
    due=(datetime.now(timezone(timedelta(hours=5))).date()+timedelta(days=3)).isoformat()
    order=send("new-order",title="Тест времени ответа",source="digital",priority="normal",branch=f["branch"],
        due_on=due,items=[dict(catalog_id=f["item"],quantity=1,teeth="11",shade="A2",implant_system="QA")])["id"]
    samples=[]
    phases=[]
    try:
        for i in range(20):
            card=admin.context.request.get(ORIGIN+"/api.php?action=journal&id="+order).json()
            assert card["command"]=="accept" and card["intake"]["recipients"][0]["id"]==person
            question="Тестовое уточнение "+str(i+1)
            post("order-clarify",id=order,recipient_id=person,question=question,intake_version=card["intake"]["version"])
            admin.goto(ORIGIN+"/#/journal/"+order)
            if i:
                admin.reload()
            waiting=admin.get_by_role("region",name="Запрос врачу")
            expect(waiting).to_contain_text(question)
            clinic.goto(ORIGIN+"/#/orders/"+order)
            if i:
                clinic.reload()
            form=clinic.get_by_role("region",name="Ответ лаборатории")
            expect(form).to_contain_text(question)
            reply="Синтетический ответ "+str(i+1)
            form.get_by_label("Ответ лаборатории",exact=True).fill(reply)
            # Sample different phases of the pending request watcher.
            clinic.wait_for_timeout((i*437)%1250)
            admin.evaluate("""reply=>{
                if(document.visibilityState!=='visible') throw Error('Admin not visible')
                window.arrival=0
                const observer=new MutationObserver(()=>{
                    const el=document.querySelector('[aria-label="Последнее уточнение"]')
                    if(!el || !el.innerText.includes(reply)) return
                    observer.disconnect()
                    requestAnimationFrame(()=>requestAnimationFrame(()=>{window.arrival=Date.now()}))
                })
                observer.observe(document.body,{subtree:true,childList:true,characterData:true})
            }""",reply)
            btn=form.get_by_role("button",name="Ответить лаборатории")
            btn.evaluate("el=>el.addEventListener('click',()=>{window.sent=Date.now()},{once:true})")
            btn.click()
            start=clinic.evaluate("window.sent")
            arrival=admin.wait_for_function("()=>window.arrival>0 && window.arrival").json_value()
            assert 0<arrival-start<12000
            samples.append(arrival-start)
            # The reply can already be visible while actions are still loading.
            expect(admin.get_by_role("button",name="Принять заказ",exact=True)).to_be_visible()
            phase=admin.evaluate("""([start,arrival])=>{
                const events=performance.getEntriesByType('resource')
                const last=(action,card=false)=>events.filter(e=>{
                    const q=new URL(e.name).searchParams
                    return q.get('action')===action && (!card || q.has('id'))
                }).at(-1)
                const poll=last('journal-question-state'),card=last('journal',true)
                const end=e=>Math.round(performance.timeOrigin+e.responseEnd)
                return {detection_ms:end(poll)-start,card_ms:end(card)-end(poll),paint_after_detection_ms:arrival-end(poll)}
            }""",[start,arrival])
            assert min(phase.values())>=0,phase
            phases.append(phase)
            print("Received",i+1,arrival-start,"ms",flush=True)
    finally:
        post("status",id=order,status="canceled")
    data=dict(asset=admin.locator('script[src*="assets/index-"]').first.get_attribute("src"),
        samples_ms=samples,median_ms=statistics.median(samples),p95_ms=sorted(samples)[math.ceil(.95*len(samples))-1],
        max_ms=max(samples),method="Public site, 20 consecutive synthetic questions on one order. Desktop Edge, 390x844 clinic click to rendered admin response at 1366x850.")
    print(json.dumps(data))
    data["phases"]=phases
    if os.getenv("DENTAL_EVIDENCE"):
        Path(os.getenv("DENTAL_EVIDENCE"),"Dental-clarify-timing.json").write_text(json.dumps(data,indent=2))


if __name__=="__main__":
    with sync_playwright() as pw:
        browser=pw.chromium.launch(**options)
        measure(browser)
        browser.close()
