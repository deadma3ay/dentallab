"""Run against Vite and the isolated PHP/PostgreSQL peer, including actual saves.
Pass the peer command as arguments. It may run locally or on a QA host over stdio.
No writes to the asset origin are allowed.
"""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from urllib.parse import urlsplit, parse_qs

from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN


def read_peer(proc):
    for line in proc.stdout:
        if line.startswith("BROWSER "):
            return json.loads(line[8:])
        print(line.rstrip())
    raise RuntimeError("Test database stopped")


def check_dialog_actions(dialog):
    """Measure title and actions in the same frame, even during the opening animation."""
    expect(dialog.locator('[data-slot="dialog-footer"]')).to_be_visible()
    left, first, last, stacked, overflow = dialog.evaluate("""node => {
        const title = node.querySelector('[data-slot="dialog-title"]')
        const footer = node.querySelector('[data-slot="dialog-footer"]')
        const actions = footer.querySelectorAll('button')
        const box = el => el.getBoundingClientRect().toJSON()
        return [box(title).left, box(actions[0]), box(actions[actions.length - 1]),
                innerWidth < 640, node.scrollWidth - node.clientWidth]
    }""")
    assert overflow <= 1 and abs(left-first["left"]) < 1, (left, first, overflow)
    if stacked:
        assert abs(left-last["left"]) < 1 and last["bottom"] <= first["top"], (left, first, last)
    else:
        assert first["right"] <= last["left"] and abs(first["top"]-last["top"]) < 1, (first, last)


def button(page,label):
    return page.get_by_role("button",name=label,exact=True)


def choose(page,label,value):
    page.get_by_role("combobox",name=label,exact=True).click()
    page.get_by_role("option",name=value,exact=True).click()


def add(page,title,apply):
    journal=apply=="Выбрать"
    button(page,"Добавить из прайса" if journal else "Каталог").click()
    page.get_by_role("checkbox",name="Выбрать "+title,exact=True).click()
    button(page,("Добавить" if journal else apply)+" · 1").click()


def check(page,block,folder,stem,prefix="tooth"):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        page.set_viewport_size(dict(width=w,height=h))
        page.evaluate("()=>document.fonts.ready")
        expect(block).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",stem,w)
        assert block.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("section",stem,w)
        if w in (1440,390):
            name="Dental-"+prefix+"-"+stem+("-mobile" if w==390 else "")+".png"
            block.screenshot(path=str(folder/name))
    page.set_viewport_size(dict(width=1440,height=950))


def session(pw,peer):
    f=read_peer(peer)
    expect.set_options(timeout=12000)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    options=dict(headless=True,args=["--enable-unsafe-swiftshader"])
    if os.getenv("DENTAL_BROWSER_CHANNEL"):
        options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
    browser=pw.chromium.launch(**options)
    errors=[]
    saved=[]
    def visit(role,path):
        ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
        def serve(route):
            req=route.request
            url=urlsplit(req.url)
            if url.netloc!=urlsplit(ORIGIN).netloc:
                return route.abort()
            if url.path!="/api.php":
                if req.method=="GET" and (url.path=="/" or url.path.startswith(("/assets/","/fonts/"))):
                    if stage:
                        asset=(Path(stage)/(url.path.strip("/") or "index.html")).resolve()
                        assert asset.is_relative_to(Path(stage).resolve())
                        return route.fulfill(path=asset)
                    return route.continue_()
                return route.abort()
            assert req.method in ("GET","POST")
            action=parse_qs(url.query)["action"][0]
            allowed=("x-request-id","x-csrf-token","x-dental-workspace","x-dental-clock","content-type")
            args=dict(user=role,headers={k:v for k,v in req.headers.items() if k in allowed},query=url.query)
            if req.headers.get("content-type","").startswith("multipart/form-data;"):
                from base64 import b64encode
                args["binary"]=b64encode(req.post_data_buffer).decode("ascii")
            else:
                args["body"]=req.post_data
            print(json.dumps(args),file=peer.stdin,flush=True)
            data=read_peer(peer)
            if "mesh" in data:
                from base64 import b64decode
                assert action=="quality-model-download" and data["status"]==200
                return route.fulfill(status=200,content_type="application/octet-stream",body=b64decode(data["mesh"]))
            if "archive" in data:
                from base64 import b64decode
                assert action=="journal-month-zip" and data["status"]==200
                return route.fulfill(status=200,content_type="application/zip",body=b64decode(data["archive"]))
            if data["status"]>=400:
                print("HTTP",role,action,data["status"],data["body"][:180])
            if data["status"]==200 and action in ("journal-tooth-pair","new-order","journal-create","journal-sample-distribute","routing-calculate","routing-reconcile","routing-publish","routing-shift","courier-publish","routing-day-save","dispatch-assign","routing-visit","logistics-reschedule"):
                saved.append((role,action,json.loads(data["body"])))
            return route.fulfill(status=data["status"],content_type="application/json",body=data["body"])
        ctx.route("**/*",serve)
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        p.goto(ORIGIN+"/#/"+path)
        return p
    return f,visit,saved,errors,browser


def launch(run):
    with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as tmp,subprocess.Popen(
            sys.argv[1:],stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True,encoding="utf-8") as peer:
        try:
            with sync_playwright() as pw:
                run(pw,peer,Path(os.getenv("DENTAL_EVIDENCE",tmp)))
        finally:
            if peer.poll() is None:
                print("exit",file=peer.stdin,flush=True)
                for line in peer.stdout:
                    print(line.rstrip())
                assert peer.wait(timeout=45)==0
