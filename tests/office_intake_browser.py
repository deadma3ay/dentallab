"""Ordinary office flow. Only run with the disposable PostgreSQL/CGI peer."""
import re
import uuid


def fixture():
    from incoming_scans import fixture as with_scanner
    from journal_shift import toggle
    from smoke import Client, ORIGIN
    assert ORIGIN=="https://dental.invalid"
    users,f=with_scanner()
    owner,admin,tech=users.values()
    toggle(f["lab"],False)
    assert not admin.session().get("journal")
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    sku=owner.request("catalog-item",dict(name="Коронка из циркония",sku="TWO",unit="шт.",price="4500",
        journal_kind="single",material="Диоксид циркония"))["id"]
    stock=owner.request("material",dict(name="Цирконий",sku="TEST",unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=stock,quantity="10",unit_cost="100",lot="T-1",note="Тест"))
    step=dict(name="Обработка",technician_id=tech.session()["id"],minutes=8,material_id=stock,quantity="1.5")
    def template(**patch):
        owner.request("production-template",dict(id=sku,steps=[dict(step,**patch)]))
    def form():
        work,=admin.request("catalog",clinic=f["clinic"],active="1",q="TWO")["rows"]
        return dict(clinic=f["clinic"],branch=f["branch"],doctor_id=f["doctors"][0],title=work["name"],
            entry_units=True,source="digital",priority="normal",due_on="2031-02-01",accept_now=True,
            expected_total=900000,items=[dict(catalog_id=sku,quantity=2,unit_mode="single",teeth="11 12",
                shade="A2",entry_revision=work["entry_revision"],catalog_price=work["price"])])
    assert "entry_revision" not in doctor.request("catalog",active="1",q="TWO")["rows"][0]
    admin.request("new-order",form(),expect=409)
    template(billing_included=False,billing_rate="200")
    admin.request("new-order",form(),expect=409)
    template()
    old=form()
    template(minutes=12)
    admin.request("new-order",old,expect=409)
    data=form()
    doctor.request("new-order",data,expect=403)
    admin.request("new-order",dict(data,entry_units=False),expect=409)
    admin.request("new-order",dict(data,expected_total=899999),expect=409)
    line,=data["items"]
    for patch,status in [({"teeth":"11 11"},422),({"teeth":"11"},422),({"shade":""},422),({"catalog_price":1},409)]:
        admin.request("new-order",dict(data,items=[dict(line,**patch)]),expect=status)
    admin.request("new-order",dict(data,items=[line,line],expected_total=1800000),expect=422)
    assert not owner.request("orders")["rows"]
    assert owner.request("material",id=stock)["reserved"]==0
    key=str(uuid.uuid4())
    created=admin.request("new-order",data,key=key)
    assert created==admin.request("new-order",data,key=key)
    card=owner.request("order",id=created["id"])
    assert created["status"]==card["status"]=="accepted" and card["number"]==1
    assert card["total"]==created["total"]==900000 and card["planned_production"]
    assert sorted(i["teeth"] for i in card["items"])==["11","12"]
    assert [r["status"] for r in card["history"]]==["accepted","new"]
    assert len(tech.request("production-queue",order=created["id"]))==2
    assert owner.request("material",id=stock)["reserved"]==3000
    assert len(owner.request("orders")["rows"])==1
    notices=owner.request("notifications")["rows"]
    assert len([n for n in notices if n["type"]=="order_accepted"])==1
    assert not any(n["type"]=="order_new" for n in notices)
    print("PASS ordinary intake, permissions, stale plan, price and rollback, one notification, two tasks, 3 g reserved once",flush=True)
    req=admin.request("new-order",dict(data,accept_now=False))
    card=admin.request("order",id=req["id"])
    assert card["status"]=="new" and not card["planned_production"]
    template(minutes=14)
    admin.request("status",dict(id=req["id"],status="accepted",inquiry_version=card["inquiry"]["version"]),expect=409)
    assert owner.request("material",id=stock)["reserved"]==3000
    print("PASS held request remains new and uses no stock after stale acceptance",flush=True)
    owner.request("catalog-item",dict(name="Временная коронка",sku="TEMP-RQ",unit="шт.",price="1800",journal_kind="single"))
    return users,dict(clinic=f["clinic"])


def run(pw,peer,folder):
    from order_menu import order_step
    from isolated_browser_client import button,check,choose,expect,session
    from scan_replacement_browser import mesh
    _,visit,saved,errors,browser=session(pw,peer)
    try:
        def form(sku="TWO"):
            p=visit("administrator","orders/new")
            choose(p,"Клиника","Белая линия")
            choose(p,"Филиал","Центральный · Тестовая, 1")
            choose(p,"Врач","Смирнова")
            p.get_by_label("Срок",exact=True).fill("03022031")
            work=p.get_by_label("Работа из прайса",exact=True)
            work.fill(sku)
            p.get_by_role("option",name=re.compile(sku)).click()
            button(p,"11").click()
            button(p,"12").click()
            return p
        p=form()
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        region=p.get_by_role("region",name="Приёмка наряда")
        expect(region).to_contain_text("оттенок")
        expect(button(region,"Принять наряд")).to_have_count(0)
        check(p,region,folder,"request","office")
        def file(name,content=mesh):
            return dict(name=name,mimeType="application/octet-stream",buffer=content)
        picker=p.locator('input[type=file]')
        attempt=[]
        def fail_second(route):
            attempt.append("lower" if b"lower.stl" in route.request.post_data_buffer else "upper")
            if attempt==["upper","lower"]:
                return route.fulfill(status=503,content_type="application/json",body='{"error":"Ошибка связи"}')
            route.fallback()
        p.route("**/api.php?action=office-draft-upload",fail_second)
        picker.set_input_files([file("upper.stl"),file("lower.stl",mesh.replace(b"vertex 1",b"vertex 3"))])
        picker.set_input_files(file("upper.stl"))
        expect(p.get_by_text("В списке уже есть файл",exact=False)).to_be_visible()
        button(p,"Оставить только файлы из списка").click()
        picker.set_input_files(file("extra.stl"))
        button(p,"Убрать extra.stl").click()
        choose(p,"Что передаёт клиника","Слепок или модель")
        warning=p.get_by_role("dialog",name="Перейти к слепку или модели?")
        expect(warning).to_contain_text("Из черновика будут удалены сканы")
        button(warning,"Отмена").click()
        expect(p.get_by_label("Что передаёт клиника",exact=True)).to_have_value("Скан или файл")
        expect(button(p,"Убрать upper.stl")).to_be_visible()
        choose(p,"Оттенок","A2")
        expect(region).to_contain_text(re.compile(r"2 изделия на 9\s*000,00"))
        expect(p.locator("body")).to_contain_text("lower.stl — Ошибка связи")
        expect(button(p,"Открыть 3D · upper.stl")).to_be_visible()
        expect(button(p,"Открыть 3D · lower.stl")).to_have_count(0)
        expect(p.get_by_role("link",name="Скачать lower.stl")).to_have_count(0)
        expect(button(region,"Принять наряд")).to_be_disabled()
        expect(button(region,"Отложить")).to_be_disabled()
        assert not saved
        button(p,"Повторить загрузку").click()
        expect(p.locator("body")).to_contain_text("Сканов в черновике · 2 из 2")
        check(p,region,folder,"ready","office")
        button(region,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(p.locator(".page-heading")).to_contain_text("Принят")
        expect(p.get_by_role("region",name="Исполнители")).to_contain_text("Техник смены")
        expect(p.get_by_role("table",name="Позиции заказа").locator("tbody tr")).to_have_count(2)
        p.get_by_role("link",name=re.compile("Загружено сканов · 2 из 2")).click()
        expect(p.locator("body")).to_contain_text("Загружено сканов · 2 из 2")
        for filename in ["upper.stl","lower.stl"]:
            expect(p.get_by_text(filename,exact=True)).to_be_visible()
        assert len(saved)==1 and saved[0][2]["total"]==900000 and attempt==["upper","lower","lower"]
        assert saved[0][2]["id"] in p.url
        print("PASS administrator accepted 2 crowns at 9000 RUB in one action, only second scan retried, both in same order",flush=True)
        p=form()
        button(p,"Сохранить заявку").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(p.locator(".page-heading")).to_contain_text("Новый")
        expect(button(p,"Принять наряд")).to_have_count(0)
        expect(p.locator("body")).to_contain_text("Оттенок")
        p=form()
        choose(p,"Оттенок","A2")
        choose(p,"Что передаёт клиника","Слепок или модель")
        button(p,"Сохранить заявку").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(p.locator(".page-heading")).to_contain_text("Новый")
        number=p.url
        button(p,"Принять наряд").click()
        expect(p.locator(".page-heading")).to_contain_text("Принят")
        assert p.url==number and saved[-1][2]["id"] in p.url and len(saved)==3 and not errors,(number,p.url,saved,errors)
        print("PASS missing shade, voluntary hold, physical intake in place, three distinct orders",flush=True)
        p=form("TEMP-RQ")
        choose(p,"Оттенок","A2")
        button(p,"Сохранить заявку").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(button(p,"Проверить ещё раз")).to_be_visible()
        expect(p.get_by_role("link",name="Открыть в прайсе")).to_have_count(0)
        oid=saved[-1][2]["id"]
        owner=visit("email","orders?status=unplanned")
        row=owner.get_by_role("row").filter(has_text="Временная коронка")
        expect(row).to_contain_text("Владелец")
        order_step(owner,"Нужен план",row=row,select=True)
        why=owner.get_by_role("region",name="Приёмка наряда")
        expect(why).to_contain_text("Нет плана работ")
        check(owner,why,folder,"plan","office")
        why.get_by_role("link",name="Открыть в прайсе").click()
        button(owner,"Операция").click()
        owner.get_by_label("Название",exact=True).first.fill("Обработка")
        owner.get_by_label("Норматив, мин.",exact=True).fill("10")
        choose(owner,"Техник по умолчанию","Техник смены")
        button(owner,"Сохранить шаблон").click()
        owner.wait_for_url(re.compile(r"#/orders/"+oid+"$"))
        expect(button(owner,"Принять наряд")).to_be_enabled()
        button(p,"Проверить ещё раз").click()
        button(p,"Принять наряд").click()
        expect(p.get_by_role("region",name="Исполнители")).to_contain_text("Техник смены")
        assert p.url.endswith(oid) and len(saved)==4 and not errors,errors
        print("PASS owner opens unplanned request before intake, adds route and returns, admin accepts same order",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
