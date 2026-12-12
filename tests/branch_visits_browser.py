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
with tempfile.TemporaryDirectory(prefix="branch-visits-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(invite=None):
        ctx=browser.new_context(viewport=dict(width=1366,height=850),locale="ru-RU")
        token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
        def post(action,**data):
            response=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert response.ok,(action,response.status)
            return response.json()
        if invite:
            post("register",token=invite,email="qa-courier-"+uuid.uuid4().hex[:12]+"@example.test",
                password=fixture["password"],name="Курьер смены",lab="Смена")
        else:
            post("login",email=fixture["email"],password=fixture["password"])
        auth=ctx.request.get(ORIGIN+"/api.php?action=session").json()
        token=auth["csrf"]
        assert auth["user"]["lab_id"]==fixture["lab"] and (invite or auth["user"]["journal"])
        p=ctx.new_page()
        p.set_default_timeout(10000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,post
    def read(p,action):
        r=p.context.request.get(ORIGIN+"/api.php?action="+action)
        assert r.ok
        return r.json()
    owner,post=login()
    from datetime import datetime, timezone, timedelta
    def get(action,**values):
        from urllib.parse import urlencode
        return read(owner,action+"&"+urlencode(values))

    tag=uuid.uuid4().hex[:6]
    day=datetime.now(timezone(timedelta(hours=5))).date().isoformat()
    import re
    p=owner
    def goto(path):
        p.goto(ORIGIN+"/#/"+path)
    def pick(label,text):
        p.get_by_role("combobox",name=label,exact=True).click()
        p.get_by_role("option",name=text,exact=True).click()
    def field(name):
        return p.locator('[name="'+name+'"]')
    a,b="Клиника «Линия» "+tag,"Клиника «Контур» "+tag
    clinic,other=[post("clinic",name=name)["id"] for name in (a,b)]
    goto("logistics/new")
    pick("Клиника",a)
    for name,value in [("address","Кабинет А"),("contact","Стойка А"),("comment","Вход А"),
                       ("shipment_count","2"),("visit_date",day)]:
        field(name).fill(value)
    field("shipment_contents").last.fill("Только для А")
    pick("Клиника",b)
    for name in ["address","contact","comment","visit_date","shipment_contents"]:
        expect(field(name)).to_have_value("")
    expect(field("shipment_count")).to_have_value("1")
    goto("orders/new")
    pick("Клиника",a)
    field("title").fill("Только для А")
    field("case_code").fill("QA-42")
    field("name0").fill("Коронка А")
    pick("Клиника",b)
    button(p.get_by_role("dialog"),"Отмена").click()
    expect(field("title")).to_have_value("Только для А")
    pick("Клиника",b)
    button(p.get_by_role("dialog"),"Очистить форму").click()
    for name in ["title","case_code","name0"]:
        expect(field(name)).to_have_value("")
    goto("messages/clinic?clinic="+clinic)
    field("body").fill("Черновик для первой клиники")
    field("photo").set_input_files(dict(name="fixture.png",mimeType="image/png",buffer=b"fixture"))
    goto("messages/clinic?clinic="+other)
    expect(p.get_by_text(b,exact=True)).to_be_visible()
    expect(field("body")).to_have_value("")
    assert field("photo").evaluate("e => e.files.length")==0
    print("UX17 OK. Cleared manual fields, visit contents, order, chat text and attachment on clinic switch.")
    courier,_=login(post("invite-courier")["token"])
    driver=read(courier,"session")["user"]["id"]
    details=dict(name="Центральный",clinic=clinic,address="Тестовая, 1",contact="Регистратура",
        phone="100",opens_at="09:00",closes_at="18:00",latitude="56.84",longitude="60.63")
    branch=post("clinic-branch",**details)
    visit=post("logistics-new",kind="pickup",clinic=clinic,branch=branch["id"],visit_date=day,
        window_from="14:00",window_to="16:00",shipment_count=1)["id"]
    post("logistics-status",id=visit,status="scheduled",courier_id=driver)
    scope=dict(courier=driver,date=day)
    post("courier-publish",**scope,points=[visit],validator=get("courier-route",**scope)["validator"])
    details.update(address="Учебный проспект, 8",contact="Стойка на втором этаже",phone="200",courier_note="Вход со двора")
    moved=post("clinic-branch",**branch,**details)
    goto("clinics/"+clinic+"?mode=branches")
    p.get_by_role("link",name="Сверить визиты · 1").click()
    p.get_by_role("link",name="Сверить филиал").click()
    card=p.locator('[aria-label="Сверка филиала"]')
    expect(card).to_contain_text("Тестовая, 1")
    expect(card).to_contain_text("Учебный проспект, 8")
    courier.set_viewport_size(dict(width=390,height=844))
    courier.goto(ORIGIN+"/#/logistics?date="+day)
    hold=courier.get_by_text("Филиал изменился.",exact=False)
    expect(hold).to_be_visible()
    def save_route(name):
        response=courier.context.request.get(ORIGIN+"/api.php?action=courier-route-pdf&date="+day)
        assert response.ok and response.body().startswith(b"%PDF-")
        (folder/("Dental-branch-"+name+".pdf")).write_bytes(response.body())
    save_route("hold")
    expect(courier.get_by_role("link",name="На карте")).to_have_count(0)
    hold.scroll_into_view_if_needed()
    courier.screenshot(path=folder/"Dental-branch-hold.png")
    pick("Решение по этому визиту","Обновить по филиалу")
    field("reason").fill("Переезд подтверждён регистратурой")
    confirm=button(card,"Подтвердить и обновить маршрут")
    # Another edit must invalidate the confirmation before the route can be replaced.
    details.update(contact="Администратор",latitude="",longitude="")
    post("clinic-branch",**moved,**details)
    confirm.click()
    expect(card).to_contain_text("повторите сверку")
    assert get("courier-route",**scope)["published"]["revision"]==1
    button(card,"Обновить заявку").click()
    expect(card).to_contain_text("Администратор")
    pick("Решение по этому визиту","Обновить по филиалу")
    field("reason").fill("Новый адрес подтверждён клиникой")
    expect(field("contact")).to_have_value("Администратор · 200")
    card.screenshot(path=folder/"Dental-branch-review.png")
    p.set_viewport_size(dict(width=390,height=844))
    assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
    card.screenshot(path=folder/"Dental-branch-review-mobile.png")
    confirm.click()
    expect(card).to_have_count(0)
    expect(p.get_by_text("Обновлены данные визита",exact=False)).to_be_visible()
    route=get("courier-route",**scope)
    assert route["published"]["revision"]==2
    assert route["points"][0]["address"]==details["address"] and not route["points"][0]["branch_check"]
    courier.reload()
    address=courier.get_by_text(details["address"],exact=True).first
    expect(address).to_be_visible()
    expect(courier.get_by_role("link",name="На карте")).to_be_visible()
    expect(hold).to_have_count(0)
    save_route("republished")
    address.scroll_into_view_if_needed()
    courier.screenshot(path=folder/"Dental-branch-republished.png")
    assert not errors,errors
    print("Branch OK. Owner 1366 + 390 and courier 390, conflict, revision 1 held, revision 2 updated.")
    browser.close()
