"""UX17, OR13, CR04 on the disposable --branch-visits peer, including saves."""
import base64
import json
import re
import uuid
from urllib.parse import urlencode


def fixture():
    from datetime import datetime
    from zoneinfo import ZoneInfo
    from journal_shift import setup
    from smoke import Client
    from supply_roles import sign_in
    f=setup()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
    users["second"]=sign_in(f["email"],f["password"])
    courier=users["courier"]=Client()
    courier.register("Курьер смены",users["email"].request("invite-courier",{})["token"],f["password"])
    context={k:f[k] for k in ("clinic","branch","doctors")}
    context.update(driver=courier.session()["id"],day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat())
    return users,context


def support(users,action,params):
    # Fixture setup and assertions use the same local CGI clients as the UI.
    if action=="courier-route-pdf":
        from smoke import ORIGIN
        url=ORIGIN+"/api.php?"+urlencode(dict(action=action,date=params["date"]))
        with users["courier"].http.open(url,timeout=20) as response:
            assert response.headers["Content-Type"]=="application/pdf"
            return {"pdf":base64.b64encode(response.read()).decode("ascii")}
    if action in ("order","journal-draft","logistics-item","courier-route"):
        return users["email"].request(action,**params)
    if action in ("clinic","new-order","order-price-override","clinic-branch","logistics-new","logistics-status","courier-publish"):
        return users["email"].request(action,params)
    raise ValueError("Unexpected branch check action")


def compare_contacts(owner,admin,folder):
    from isolated_browser_client import button,expect
    for page in (owner,admin):
        button(page,"Редактировать").click()
    owner.locator('[name=address]').fill("Тестовая, 2")
    owner.locator('[name=contact]').fill("Стойка 1")
    admin.locator('[name=contact]').fill("Стойка 2")
    admin.locator('[name=courier_note]').fill("Вход с торца")
    button(owner,"Сохранить").click()
    expect(owner.get_by_text("Стойка 1",exact=False)).to_be_visible()
    with admin.expect_response(lambda r:"action=clinic-branch&" in r.url or r.url.endswith("action=clinic-branch")) as reply:
        button(admin,"Сохранить").click()
    assert reply.value.status==409
    compare=admin.get_by_role("heading",name="Сравнение версий филиала")
    expect(compare).to_be_visible()
    apply=button(admin,"Перенести выбор в форму")
    expect(apply).to_be_disabled()
    expect(button(admin,"Сохранить")).to_have_count(0)
    expect(admin.locator("[name=contact]")).to_have_value("Стойка 2")
    compare.locator("..").screenshot(path=folder/"Dental-conflict.png")
    button(admin,"Контакт и телефон · Моя версия").click()
    apply.click()
    for name,value in [("address","Тестовая, 2"),("contact","Стойка 2"),("courier_note","Вход с торца")]:
        expect(admin.locator('[name="'+name+'"]')).to_have_value(value)
    button(admin,"Сохранить").click()
    expect(admin.get_by_text("Стойка 2",exact=False)).to_be_visible()
    owner.reload()
    expect(owner.get_by_text("Стойка 2",exact=False)).to_be_visible()
    button(owner,"Редактировать").click()
    expect(owner.locator("[name=courier_note]")).to_have_value("Вход с торца")
    expect(owner.locator("[name=address]")).to_have_value("Тестовая, 2")
    admin.context.close()
    print("CR04 OK. Contact choice required, concurrent address and courier note preserved after reload.",flush=True)


def run(pw,peer,folder):
    from isolated_browser_client import session,button,expect,read_peer,ORIGIN
    f,visit_as,_,errors,browser=session(pw,peer)
    def request(action,**params):
        print(json.dumps(dict(branch_action=action,params=params)),file=peer.stdin,flush=True)
        return read_peer(peer)
    tag=uuid.uuid4().hex[:6]
    a,b="Клиника «Линия» "+tag,"Клиника «Контур» "+tag
    clinic,other=[request("clinic",name=name)["id"] for name in (a,b)]
    owner=visit_as("email","logistics/new")
    owner.set_viewport_size(dict(width=1366,height=850))
    print("UI",owner.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    day=f["day"]
    p=owner
    def goto(path):
        p.goto(ORIGIN+"/#/"+path)
    def pick(label,text):
        p.get_by_role("combobox",name=label,exact=True).click()
        p.get_by_role("option",name=text,exact=True).click()
    def field(name):
        if name=="visit_date":
            return p.get_by_label("Дата визита",exact=True)
        return p.locator('[name="'+name+'"]')
    pick("Клиника",a)
    button(p,"Добавить комментарий").click()
    button(p,"Указать содержимое").click()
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
    field("teeth0").fill("11, 12")
    field("material0").fill("Диоксид циркония")
    field("shade0").fill("A2")
    expect(p.get_by_role("group",name="Зубная формула").locator('[aria-pressed=true]')).to_have_count(2)
    pick("Клиника",b)
    button(p.get_by_role("dialog"),"Отмена").click()
    expect(field("teeth0")).to_have_value("11, 12")
    expect(field("shade0")).to_have_value("A2")
    expect(field("material0")).to_have_value("Диоксид циркония")
    expect(field("title")).to_have_value("Только для А")
    pick("Клиника",b)
    button(p.get_by_role("dialog"),"Очистить форму").click()
    expect(p.get_by_role("group",name="Зубная формула").locator('[aria-pressed=true]')).to_have_count(0)
    for name in ["title","case_code","name0","teeth0","material0","shade0"]:
        expect(field(name)).to_have_value("")
    goto("messages/clinic?clinic="+clinic)
    field("body").fill("Черновик для первой клиники")
    field("photo").set_input_files(dict(name="fixture.png",mimeType="image/png",buffer=b"fixture"))
    goto("messages/clinic?clinic="+other)
    expect(p.get_by_text(b,exact=True)).to_be_visible()
    expect(field("body")).to_have_value("")
    assert field("photo").evaluate("e => e.files.length")==0
    print("UX17 OK. Preserved on cancel, cleared FDI, material, shade, visit contents, order, chat text and attachment on clinic switch.")

    # Two authorized browser sessions review the very same price revision.
    order=request("new-order",clinic=f["clinic"],branch=f["branch"],doctor_id=f["doctors"][0],
        source="digital",priority="normal",title="Цены "+tag,due_on=day,
        items=[dict(name="Модель",price="2500",quantity=1)])["id"]
    second=visit_as("second","orders/"+order)
    second.set_viewport_size(dict(width=1366,height=850))
    def price_editor(page,value,reason):
        if page==owner:
            page.goto(ORIGIN+"/#/orders/"+order)
        button(page,"Скорректировать цены").click()
        dialog=page.get_by_role("dialog")
        dialog.get_by_label("Модель, ₽ за ед.").fill(value)
        dialog.get_by_label("Причина корректировки").fill(reason)
        return dialog
    before=request("order",id=order)
    first=price_editor(owner,"2400","По договору")
    stale=price_editor(second,"2100","Уточнение тарифа")
    button(first,"Сохранить цены").click()
    expect(first).to_have_count(0)
    with second.expect_response(lambda r: "action=order-price-override" in r.url) as reply:
        button(stale,"Сохранить цены").click()
    assert reply.value.status==409
    expect(stale.get_by_text("Изменились цены",exact=False)).to_be_visible()
    expect(stale.get_by_label("Модель, ₽ за ед.")).to_have_value("2100")
    compare=stale.get_by_role("region",name="Сравнение цен",exact=True)
    expect(compare).to_contain_text(re.compile(r"До изменения · 2\s*500,00"))
    expect(compare).to_contain_text("По договору")
    expect(compare).to_contain_text(re.compile(r"Сохранено · 2\s*400,00"))
    expect(compare).to_contain_text(re.compile(r"Моя цена · 2\s*100,00"))
    expect(button(stale,"Сохранить цены")).to_have_count(0)
    transfer=button(compare,"Перенести выбор в форму")
    expect(transfer).to_be_disabled()
    stale.screenshot(path=folder/"Dental-price-conflict.png")
    second.set_viewport_size(dict(width=390,height=844))
    expect(compare).to_be_visible()
    assert stale.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
    stale.screenshot(path=folder/"Dental-price-conflict-mobile.png")
    compare.get_by_role("button",name=re.compile("^Моя цена")).click()
    transfer.click()
    expect(stale.get_by_label("Модель, ₽ за ед.")).to_have_value("2100")
    expect(stale.get_by_label("Причина корректировки")).to_have_value("Уточнение тарифа")
    assert request("order",id=order)["total"]==240000
    # Another write after comparison must invalidate even an explicit choice.
    current=request("order",id=order)
    request("order-price-override",id=order,prices=["2350"],reason="Второе решение",intake_version=current["intake"]["version"])
    button(stale,"Сохранить цены").click()
    expect(compare).to_contain_text("Второе решение")
    expect(compare).to_contain_text(re.compile(r"Сохранено · 2\s*350,00"))
    expect(transfer).to_be_disabled()
    expect(stale.get_by_label("Причина корректировки")).to_have_value("Уточнение тарифа")
    button(stale,"Загрузить сохранённые цены").click()
    expect(stale).to_have_count(0)
    expect(second.get_by_role("table",name="Позиции заказа")).to_contain_text(re.compile(r"2\s*350,00"))
    second.get_by_role("combobox",name="Раздел наряда").click()
    second.get_by_role("option",name="История",exact=True).click()
    expect(second.get_by_role("region",name="История цен")).to_contain_text("По договору")
    after=request("order",id=order)
    assert after["total"]==235000 and after["intake"]["version"]!=before["intake"]["version"]
    assert len(after["price_history"])==len(before["price_history"])+2
    assert [row["reason"] for row in after["price_history"][:2]]==["Второе решение","По договору"]
    print("OR13 OK. 2500 to 2400 to 2350, stale 2100 and reason preserved, second conflict requires a new decision.")

    # Changes to separate items merge by ID. Include a free item so that
    # a numeric zero cannot erase the owner's no-charge decision.
    pair=request("new-order",clinic=f["clinic"],branch=f["branch"],doctor_id=f["doctors"][0],
        source="digital",priority="normal",title="Цены двух работ",due_on=day,
        items=[dict(name="Модель",price="2500",quantity=1),dict(name="Основа",price="1500",quantity=1)])["id"]
    second.goto(ORIGIN+"/#/orders/"+pair)
    button(second,"Скорректировать цены").click()
    stale.get_by_label("Модель, ₽ за ед.").fill("2150,55")
    stale.get_by_label("Причина корректировки").fill("Новая стоимость модели")
    current=request("order",id=pair)
    request("order-price-override",id=pair,prices=["2500","0"],reason="Основа по гарантии",
            no_charge_items=[str(current["items"][1]["id"])],intake_version=current["intake"]["version"])
    button(stale,"Сохранить цены").click()
    expect(compare).to_contain_text("Без оплаты")
    expect(transfer).to_be_enabled()
    transfer.click()
    expect(stale.get_by_label("Модель, ₽ за ед.")).to_have_value("2150,55")
    expect(stale.get_by_label("Основа, ₽ за ед.")).to_have_value("0.00")
    expect(stale.get_by_role("checkbox").nth(1)).to_be_checked()
    expect(stale.get_by_label("Причина корректировки")).to_have_value("Новая стоимость модели")
    button(stale,"Сохранить цены").click()
    expect(stale).to_have_count(0)
    merged=request("order",id=pair)
    assert merged["total"]==215055 and merged["items"][1]["no_charge"]
    assert [row["reason"] for row in merged["price_history"]]==["Новая стоимость модели","Основа по гарантии"]
    print("OR13 OK. Independent price 2150.55 and no-charge decision merged and explicitly saved, both reasons kept.")
    second.context.close()
    driver=f["driver"]
    details=dict(name="Центральный",clinic=clinic,address="Тестовая, 1",contact="Регистратура",
        phone="100",opens_at="09:00",closes_at="18:00",latitude="56.84",longitude="60.63")
    branch=request("clinic-branch",**details)
    visit=request("logistics-new",kind="pickup",clinic=clinic,branch=branch["id"],visit_date=day,
        window_from="14:00",window_to="16:00",shipment_count=1)["id"]
    goto("logistics/"+visit)
    p.get_by_role("link",name="Создать по заявке",exact=True).click()
    saved=p.get_by_text("Черновик сохранён",exact=False)
    expect(saved).to_be_visible()
    initial=request("journal-draft")["body"]
    assert initial["pickup"]==visit and initial["branch"]==branch["id"]
    pick("Клиника",b)
    with p.expect_response(lambda r: "action=journal-draft-save" in r.url) as changed:
        button(p.get_by_role("dialog"),"Очистить форму").click()
    assert changed.value.ok and "pickup=" not in p.url
    expect(saved).to_be_visible()
    p.reload()
    expect(p.get_by_role("combobox",name="Клиника",exact=True)).to_have_value(re.compile(re.escape(b)))
    fresh=request("journal-draft")["body"]
    assert fresh["clinic"]==other and not fresh.get("branch") and not fresh.get("pickup")
    assert visit not in json.dumps(fresh) and not request("logistics-item",id=visit)["order_id"]
    button(p,"Удалить черновик").click()
    button(p.get_by_role("dialog"),"Удалить").click()
    expect(p.get_by_role("dialog")).to_have_count(0)
    print("UX17 OK. Switched from a real pickup draft and reopened without its branch or pickup.")
    request("logistics-status",id=visit,status="scheduled",courier_id=driver)
    scope=dict(courier=driver,date=day)
    request("courier-publish",**scope,points=[visit],validator=request("courier-route",**scope)["validator"])
    details.update(address="Учебный проспект, 8",contact="Стойка на втором этаже",phone="200",courier_note="Вход со двора")
    moved=request("clinic-branch",**branch,**details)
    goto("clinics/"+clinic+"?mode=branches")
    p.get_by_role("link",name="Сверить визиты · 1").click()
    p.get_by_role("link",name="Сверить филиал").click()
    card=p.locator('[aria-label="Сверка филиала"]')
    expect(card).to_contain_text("Тестовая, 1")
    expect(card).to_contain_text("Учебный проспект, 8")
    courier=visit_as("courier","logistics?date="+day)
    courier.set_viewport_size(dict(width=390,height=844))
    hold=courier.get_by_text("Филиал изменился.",exact=False)
    expect(hold).to_be_visible()
    def save_route(name):
        pdf=base64.b64decode(request("courier-route-pdf",date=day)["pdf"],validate=True)
        assert pdf.startswith(b"%PDF-")
        (folder/("Dental-branch-"+name+".pdf")).write_bytes(pdf)
    save_route("hold")
    expect(courier.get_by_role("link",name="На карте")).to_have_count(0)
    hold.scroll_into_view_if_needed()
    courier.screenshot(path=folder/"Dental-branch-hold.png")
    pick("Решение по этому визиту","Обновить по филиалу")
    field("reason").fill("Переезд подтверждён регистратурой")
    confirm=button(card,"Подтвердить и обновить маршрут")
    # Another edit must invalidate the confirmation before the route can be replaced.
    details.update(contact="Администратор",latitude="",longitude="")
    request("clinic-branch",**moved,**details)
    confirm.click()
    expect(card).to_contain_text("повторите сверку")
    assert request("courier-route",**scope)["published"]["revision"]==1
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
    route=request("courier-route",**scope)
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
    path="clinics/"+f["clinic"]+"?mode=branches"
    goto(path)
    compare_contacts(p,visit_as("administrator",path),folder)
    assert not errors,errors
    print("Branch OK. Owner 1366 + 390 and courier 390, conflict, revision 1 held, revision 2 updated.")
    browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
