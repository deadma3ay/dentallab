"""Exercise an isolated journal_shift.setup() fixture on stdin. No customer data."""
import json
import os
import sys
import tempfile
import uuid
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

fixture=json.load(sys.stdin)
assert fixture["email"].endswith("@example.test")
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
def button(root,name):
    return root.get_by_role("button",name=name,exact=True)
with tempfile.TemporaryDirectory(prefix="journal-view-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role,register=None):
        ctx=browser.new_context(viewport=dict(width=1366,height=850) if role=="email" else dict(width=1440,height=900),locale="ru-RU")
        token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
        def post(action,**data):
            response=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert response.ok,(action,response.status,response.json().get("error") if action=="journal-create" else "")
            return response.json()
        if register:
            post("register",token=register,name="Врач",email=fixture[role],password=fixture["password"])
        else:
            post("login", email=fixture[role],password=fixture["password"])
        auth=ctx.request.get(ORIGIN+"/api.php?action=session").json()
        token=auth["csrf"]
        assert auth["user"]["lab_id"]==fixture["lab"] and (role!="email" or auth["user"]["journal"])
        p=ctx.new_page()
        p.set_default_timeout(10000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,post
    def read(p,action):
        r=p.context.request.get(ORIGIN+"/api.php?action="+action)
        assert r.ok
        return r.json()
    owner,post=login("email")
    from datetime import datetime, timezone, timedelta
    def get(action,**values):
        from urllib.parse import urlencode
        return read(owner,action+"&"+urlencode(values))

    tag=uuid.uuid4().hex[:6]
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    import re
    p=owner
    scope=dict(clinic=fixture["clinic"],catalog_id=fixture["catalog"])
    count=get("journal",filter="all")["count"]
    assert count<=32
    rates=[get("journal-quote",**scope,doctor_id=d) for d in fixture["doctors"]]
    for i in range(count,32):
        post("journal-create",**scope,branch=fixture["branch"],doctor_id=fixture["doctors"][i%2],version=rates[i%2]["version"],
             kind="single",source="digital",handover_mode="self",due_on=day,shade="A"+str(1+i%3),
             teeth=["11","12"] if i%2==0 else ["21"])
    p.set_viewport_size(dict(width=1366,height=768))
    listing=get("journal")
    assert listing["count"]==32
    p.goto(ORIGIN+"/#/")
    table=p.get_by_role("table",name="Наряды")
    rows=table.locator("tbody tr")
    keys=table.locator("a[data-journal-id]")
    expect(keys).to_have_count(30)
    button(p,"Столбцы").click()
    p.get_by_role("button",name="Компактная").click()
    expect(table).to_have_class(re.compile("journal-compact"))
    p.evaluate("document.fonts.ready")
    expect(p.get_by_role("menu")).to_have_count(0)
    p.evaluate("window.scrollTo(0,0)")
    def measure():
        return rows.evaluate_all("""rows=>({count:rows.filter(r=>r.getBoundingClientRect().bottom<=innerHeight
            &&r.getBoundingClientRect().top>=0).length, bottom:rows[11].getBoundingClientRect().bottom,
            width:rows[0].parentNode.parentNode.offsetWidth, zoom:window.devicePixelRatio})""")
    metrics=measure()
    print("1366 x 768",metrics,flush=True)
    p.screenshot(path=folder/"Dental-journal-compact.png",animations="disabled")
    assert metrics["count"]>=12 and metrics["zoom"]==1
    assert rows.evaluate_all("rows=>rows.every(r=>r.cells[0].querySelector('span').scrollWidth<=r.cells[0].querySelector('span').clientWidth)")
    assert table.evaluate("el=>el.scrollWidth<=el.parentElement.clientWidth+1")
    button(p,"Столбцы").click()
    for col in ["Дата создания","Техники","Движение","Оплата","Закрытие"]:
        p.get_by_role("checkbox",name=col,exact=True).click()
    p.keyboard.press("Escape")
    expect(table.get_by_role("columnheader")).to_have_count(11)
    p.reload()
    expect(table.get_by_role("columnheader")).to_have_count(11)
    expect(table).to_have_class(re.compile("journal-compact"))
    expect(rows.first).to_contain_text("Техник смены")
    button(p,"Столбцы").click()
    p.get_by_role("checkbox",name="Закрытие",exact=True).wait_for()
    expect(p.get_by_role("dialog",name="Столбцы таблицы")).to_have_css("opacity","1")
    p.screenshot(path=folder/"Dental-journal-columns.png",animations="disabled")
    for col in ["Дата создания","Техники","Движение","Оплата","Закрытие"]:
        p.get_by_role("checkbox",name=col,exact=True).click()
    p.keyboard.press("Escape")
    expect(table.get_by_role("columnheader")).to_have_count(6)
    search=p.get_by_role("searchbox",name="Найти наряд")
    search.fill("Белая линия")
    p.get_by_role("tab",name="Все",exact=True).click()
    p.wait_for_timeout(350)
    expect(keys).to_have_count(30)
    keys.nth(18).focus()
    p.keyboard.press("ArrowDown")
    expect(keys.nth(19)).to_be_focused()
    p.keyboard.press("ArrowUp")
    expect(keys.nth(18)).to_be_focused()
    top=keys.nth(18).bounding_box()["y"]
    p.keyboard.press("Enter")
    dialog=p.get_by_role("dialog")
    expect(dialog).to_contain_text("Наряд № "+str(listing["rows"][18]["number"]))
    p.keyboard.press("Escape")
    expect(keys.nth(18)).to_be_focused()
    assert abs(keys.nth(18).bounding_box()["y"]-top)<=2
    expect(search).to_have_value("Белая линия")
    keys.last.focus()
    p.keyboard.press("ArrowDown")
    expect(keys).to_have_count(2)
    expect(keys.first).to_be_focused()
    p.keyboard.press("Enter")
    expect(dialog).to_contain_text("Наряд № 2")
    dialog.get_by_role("link",name="Предыдущий").click()
    expect(dialog).to_contain_text("Наряд № 3")
    dialog.get_by_role("link",name="Следующий").click()
    expect(dialog).to_contain_text("Наряд № 2")
    p.keyboard.press("Escape")
    expect(keys).to_have_count(2)
    expect(keys.first).to_be_focused()
    p.keyboard.press("ArrowUp")
    expect(keys).to_have_count(30)
    expect(keys.last).to_be_focused()
    p.reload()
    expect(search).to_have_value("Белая линия")
    expect(p.get_by_role("tab",name="Все",exact=True)).to_have_attribute("aria-selected","true")
    admin,ap=login("administrator")
    admin.goto(ORIGIN+"/#/")
    admin_table=admin.get_by_role("table",name="Наряды")
    expect(admin_table.locator("tbody tr")).to_have_count(30)
    expect(admin_table).not_to_have_class(re.compile("journal-compact"))
    expect(admin.get_by_role("tab",name="В работе")).to_have_attribute("aria-selected","true")
    button(admin,"Столбцы").click()
    expect(admin.get_by_role("button",name="Обычная")).to_have_attribute("aria-pressed","true")
    expect(admin.get_by_role("checkbox",name="Оплата")).to_have_count(0)
    admin.keyboard.press("Escape")
    p.set_viewport_size(dict(width=390,height=844))
    expect(button(p,"Столбцы")).to_be_hidden()
    assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    p.locator("li a[data-journal-id]").first.click()
    expect(dialog).to_contain_text("Наряд № 32")
    dialog.get_by_role("link",name="Следующий").click()
    expect(dialog).to_contain_text("Наряд № 31")
    expect(dialog).to_contain_text("Белая линия")
    p.keyboard.press("Escape")
    expect(p.locator("li a[data-journal-id]").nth(1)).to_be_focused()
    p.set_viewport_size(dict(width=1366,height=768))
    search.fill("")
    p.get_by_role("tab",name="С долгом",exact=True).click()
    expect(p.get_by_text("Нарядов по этим условиям нет")).to_be_visible()
    p.goto(ORIGIN+"/#/journal/"+listing["rows"][0]["id"])
    expect(dialog).to_contain_text("Наряд № 32")
    expect(dialog.get_by_role("link",name="Следующий")).to_have_count(0)
    p.keyboard.press("Escape")
    expect(p.get_by_text("Наряд не подходит под фильтр «С долгом».",exact=False)).to_be_visible()
    expect(p.locator("[data-missing-order]")).to_be_focused()
    p.locator("[data-missing-order]").click()
    expect(dialog).to_contain_text("Наряд № 32")
    assert not errors,errors
    browser.close()
    print("OK density, optional fields, keyboard, search and filter, scroll, two-way across 30/31, desktop, mobile, separate role")
