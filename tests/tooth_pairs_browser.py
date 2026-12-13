"""Run against Vite and the isolated PHP/PostgreSQL peer, including actual saves.
Pass the peer command as arguments. It may run locally or on a QA host over stdio.
No writes to the asset origin are allowed.
"""
import json
import os
from pathlib import Path
import re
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


def button(page,label):
    return page.get_by_role("button",name=label,exact=True)


def choose(page,label,value):
    page.get_by_role("combobox",name=label,exact=True).click()
    page.get_by_role("option",name=value,exact=True).click()


def add(page,title,apply):
    button(page,"Каталог").click()
    page.get_by_role("checkbox",name="Выбрать "+title,exact=True).click()
    button(page,apply+" · 1").click()


def check(page,block,folder,stem):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        page.set_viewport_size(dict(width=w,height=h))
        page.evaluate("()=>document.fonts.ready")
        expect(block).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",stem,w)
        assert block.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("section",stem,w)
        if w in (1440,390):
            name="Dental-tooth-"+stem+("-mobile" if w==390 else "")+".png"
            block.screenshot(path=str(folder/name))
    page.set_viewport_size(dict(width=1440,height=950))


def run(pw,peer,folder):
    f=read_peer(peer)
    expect.set_options(timeout=12000)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    options=dict(headless=True)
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
            allowed=("x-request-id","x-csrf-token","x-dental-workspace","content-type")
            args=dict(user=role,headers={k:v for k,v in req.headers.items() if k in allowed},query=url.query,body=req.post_data)
            print(json.dumps(args),file=peer.stdin,flush=True)
            data=read_peer(peer)
            if data["status"]>=400:
                print("HTTP",role,action,data["status"],data["body"][:180])
            if data["status"]==200 and action in ("journal-tooth-pair","new-order","journal-create"):
                saved.append((role,action,json.loads(data["body"])))
            return route.fulfill(status=data["status"],content_type="application/json",body=data["body"])
        ctx.route("**/*",serve)
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        p.goto(ORIGIN+"/#/"+path)
        return p
    owner=visit("email","catalog/"+f["P-ZR"])
    heading=owner.get_by_text("Работы на одном зубе",exact=True)
    expect(heading).to_be_visible()
    print("UI",owner.locator('script[src*="assets/index-"]').get_attribute("src"))
    add(owner,"Мост","Выбрать работу")
    panel=heading.locator("../..")
    check(owner,panel,folder,"allow")
    button(owner,"Разрешить сочетание").click()
    expect(owner.locator('[aria-label="Разрешённые сочетания"]')).to_contain_text("P-BR")
    owner.goto(ORIGIN+"/#/catalog/"+f["P-BR"])
    owner.reload()
    expect(owner.locator('[aria-label="Разрешённые сочетания"]')).to_contain_text("P-ZR")
    print("PASS owner pair persisted and read from the other item")
    doctor=visit("doctor","orders/new")
    doctor.get_by_label("Название заказа").fill("Две работы из каталога")
    doctor.get_by_label("Срок",exact=True).fill(f["due"])
    for n,(name,teeth) in enumerate([("Коронка из циркония","14"),("Мост","14 15 16")],1):
        add(doctor,name,"Добавить в заказ")
        row=doctor.get_by_role("region",name="Работа "+str(n))
        row.get_by_label("Зубы FDI").fill(teeth)
        row.get_by_label("Оттенок",exact=True).fill("A2")
    total=doctor.get_by_role("region",name="Расчёт по каталогу")
    expect(total).to_contain_text(re.compile(r"16\s*200,00"))
    check(doctor,doctor.locator("form").filter(has=total),folder,"portal")
    button(doctor,"Создать заказ").click()
    doctor.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
    print("PASS doctor submitted at personal price 16200")
    admin=visit("administrator","journal/new")
    choose(admin,"Клиника","Белая линия")
    choose(admin,"Врач","Ким")
    admin.get_by_label("Срок",exact=True).fill(f["due"])
    for n,(name,teeth) in enumerate([("Коронка из циркония",["14"]),("Мост",["14","15","16"])]):
        if n:
            button(admin,"Добавить работу").click()
        add(admin,name,"Выбрать")
        admin.get_by_label("Оттенок",exact=True).fill("А2")
        for t in teeth:
            button(admin,t).click()
    confirm=button(admin,"Принять наряд")
    expect(confirm).to_be_enabled()
    block=admin.locator('[aria-label="Состав наряда"]')
    check(admin,block,folder,"works")
    button(owner,"Запретить").click()
    button(owner,"Запретить сочетание").click()
    expect(owner.get_by_text(re.compile("Удалено разрешение"))).to_be_visible()
    doctor.goto(ORIGIN+"/#/orders/new")
    for n,(name,teeth) in enumerate([("Мост","14 15 16"),("Коронка из циркония","14")],1):
        add(doctor,name,"Добавить в заказ")
        row=doctor.get_by_role("region",name="Работа "+str(n))
        row.get_by_label("Зубы FDI").fill(teeth)
    expect(total).to_contain_text("Зуб 14 выбран дважды. Для этой пары нет разрешения")
    expect(button(doctor,"Создать заказ")).to_be_disabled()
    row.get_by_label("Зубы FDI").fill("13")
    expect(total).to_contain_text(re.compile(r"16\s*200,00"))
    print("PASS portal warns about the conflict and recalculates after changing the tooth")
    button(admin,"Сверить работы с каталогом").click()
    expect(block).to_contain_text("нет разрешения")
    expect(confirm).to_be_disabled()
    check(admin,block,folder,"conflict")
    add(owner,"Коронка из циркония","Выбрать работу")
    button(owner,"Разрешить сочетание").click()
    expect(owner.locator('[aria-label="Разрешённые сочетания"]')).to_contain_text("P-ZR")
    button(admin,"Сверить работы с каталогом").click()
    expect(confirm).to_be_enabled()
    confirm.click()
    admin.wait_for_url(re.compile(r".*#/journal/[0-9a-f-]{36}"))
    assert [a for _,a,_ in saved]==["journal-tooth-pair","new-order","journal-tooth-pair","journal-tooth-pair","journal-create"]
    assert not errors,errors
    browser.close()
    print("PASS administrator recheck blocked and released. Two orders, three rule changes, six viewport sizes.")


if __name__=="__main__":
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
