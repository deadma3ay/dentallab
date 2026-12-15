"""Interaction measurements in a single tab on the disposable --stock-search peer."""
import os
from urllib.parse import parse_qs, urlsplit
from isolated_browser_client import button, expect, session, launch


def run(pw, peer, folder):
    _, visit, _, errors, browser = session(pw, peer)
    requests=[]
    try:
        p=visit("email","stock")
        expect(p.get_by_text("SYN-ZR",exact=True)).to_be_visible()
        p.on("request", lambda r: requests.append(parse_qs(urlsplit(r.url).query).get("action",[r.resource_type])[0]))
        baseline=os.getenv("DENTAL_BASELINE")=="1"
        def show(trigger,selector):
            trigger.wait_for()
            return trigger.evaluate("""(e,selector)=>new Promise(resolve=>{
                const start=performance.now()
                e.click()
                function frame(){
                    const node=document.querySelector(selector)
                    if(node&&node.getBoundingClientRect().width) resolve(Math.round(performance.now()-start))
                    else if(performance.now()-start>3000) resolve(-1)
                    else requestAnimationFrame(frame)
                }
                requestAnimationFrame(frame)
            })""",selector)
        trigger=button(p,"Добавить материал")
        initial=trigger.evaluate("e=>getComputedStyle(e).backgroundColor")
        trigger.hover()
        if not baseline:
            expect(trigger).to_have_css("background-color","rgb(29, 62, 182)")
            assert initial!="rgb(29, 62, 182)"
            print("Primary button hover verified",flush=True)
        dialog=p.get_by_role("dialog")
        times=[]
        for _ in range(3):
            times.append(show(button(p,"Добавить материал"),'[data-slot="dialog-content"]'))
            expect(dialog).to_be_visible()
            assert dialog.evaluate("e=>getComputedStyle(e).backgroundColor")=="rgb(255, 255, 255)"
            if not baseline:
                assert dialog.evaluate("e=>getComputedStyle(e).animationName")!="none"
            p.keyboard.press("Escape")
            expect(dialog).to_be_hidden()
        assert min(times)>=0,times
        print("Material dialog first visible frame (ms)",times,flush=True)
        p.emulate_media(reduced_motion="reduce")
        button(p,"Фильтры").click()
        expect(dialog).to_be_visible()
        if not baseline:
            assert dialog.evaluate("e=>parseFloat(getComputedStyle(e).animationDuration)<0.001")
        p.keyboard.press("Escape")
        expect(dialog).to_be_hidden()
        p.emulate_media(reduced_motion="no-preference")
        requests.clear()
        target=p.locator('a[href="#/production"]:visible').first
        target.hover()
        if not baseline:
            p.wait_for_function("""()=>performance.getEntriesByType('resource').some(r=>r.name.includes('/production-')&&r.name.endsWith('.js'))""")
            assert "production-queue" not in requests,requests
        started=show(target,".tech-queue tbody tr")
        expect(p.locator(".tech-queue tbody tr").first).to_be_visible()
        assert started>=0 and requests.count("production-queue")==1,(started,requests)
        print("Production table first row (ms, includes test transport)",started,requests,flush=True)
        root=p.url.split("#")[0]
        requests.clear()
        p.goto(root+"#/suppliers/new")
        expect(p.locator('input[name="name"]')).to_be_visible()
        print("New supplier",requests,flush=True)
        if not baseline:
            assert "session" not in requests,requests
        p.goto(root+"#/stock")
        expect(p.locator("table.stock-register tbody tr")).to_have_count(3)
        requests.clear()
        p.goto(root+"#/orders/new")
        expect(p.locator("form.order-entry")).to_be_visible()
        if not baseline: assert "session" not in requests,requests
        print("New order",requests,flush=True)
        p.goto(root+"#/clinics")
        button(p,"Добавить клинику").click()
        expect(dialog.locator('input[name="name"]')).to_be_visible()
        assert dialog.evaluate("e=>getComputedStyle(e).backgroundColor")=="rgb(255, 255, 255)"
        assert dialog.locator('input[name="name"]').evaluate("e=>getComputedStyle(e).backgroundColor") in ("rgba(0, 0, 0, 0)","rgb(255, 255, 255)")
        dialog.screenshot(path=folder/"Dental-clinic-white.png",animations="disabled")
        p.keyboard.press("Escape")
        expect(dialog).to_be_hidden()
        assert not errors,errors
        print("PASS interface speed, hover, motion preference and new supplier",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
