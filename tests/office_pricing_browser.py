"""Verify ordinary entry without enabling the journal. Disposable PostgreSQL only."""
import re
import uuid


def fixture():
    from incoming_scans import fixture as incoming
    from journal_shift import toggle
    from smoke import ORIGIN,Client
    from supply_roles import sign_in
    assert ORIGIN=="https://dental.invalid"
    users,f=incoming()
    toggle(f["lab"],False)
    owner,admin,tech=[users[k] for k in ("email","administrator","technician")]
    clinic=f["clinic"]
    first,second=f["doctors"]
    def product(sku,name,price):
        i=owner.request("catalog-item",dict(name=name,sku=sku,price=price,unit="шт.",journal_kind="single",
            material="Диоксид циркония"))["id"]
        owner.request("production-template",dict(id=i,steps=[dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
        return i
    crown=product("RX-C","Коронка стандарт","4500")
    veneer=product("RX-V","Винир тест","100.05")
    contract=dict(clinic=clinic,item=crown,price="4300")
    owner.request("clinic-catalog-price",contract)
    rule=owner.request("clinic-discount",dict(clinic=clinic,discount="10"))
    rate=dict(clinic=clinic,doctor_id=first,catalog_id=crown,valid_from="2020-01-01",price="4200",revision=0)
    admin.request("clinic-doctor-rate",rate,expect=403)
    admin.request("catalog",clinic=clinic,clinic_context="1",expect=403)
    owner.request("clinic-doctor-rate",dict(rate,doctor_id=str(uuid.uuid4())),expect=404)
    owner.request("clinic-doctor-rate",rate)
    owner.request("clinic-doctor-rate",rate,expect=409)
    def entry(sku,doctor=first):
        item,=admin.request("catalog",q=sku,clinic=clinic,active="1",doctor_id=doctor,portal="1")["rows"]
        return dict(catalog_id=item["id"],catalog_price=item["price"],entry_revision=item["entry_revision"],
            unit_mode="single",quantity=2,teeth="11 12",shade="A2")
    def form(lines,**args):
        return dict(clinic=clinic,doctor_id=first,branch=f["branch"],priority="normal",source="digital",
            entry_units=True,title="Сверка цен",due_on="2031-02-05",items=lines,**args)
    note="Артикул: RX-C\nЗубы: 11, 12\nОттенок: A2\nСрок: 05.02.2031"
    personal=entry("RX-C")
    assert personal["catalog_price"]==420000 and entry("RX-C",second)["catalog_price"]==430000
    for who,price in [(first,420000),(second,430000)]:
        preview=admin.request("office-assignment",dict(assignment=note,doctor_id=who,clinic=clinic))
        assert preview["works"][0]["item"]["price"]==price
    owner.request("clinic-doctor-rate",dict(rate,revision=1))
    admin.request("new-order",form([personal]),expect=409)
    saved=admin.request("new-order",form([entry("RX-C")],accept_now=True,expected_total=840000))
    owner.request("clinic-doctor-rate",dict(rate,revision=2,valid_to="2021-01-01"))
    assert entry("RX-C")["catalog_price"]==430000
    card=owner.request("order",id=saved["id"])
    assert card["total"]==840000 and all(r["price_source"]=="doctor" for r in card["items"])
    print("PASS doctor, contract, expired rate, same-price conflict, assignments, owner only and accepted price frozen",flush=True)
    line=entry("RX-V")
    assert line["catalog_price"]==9004
    request=form([line],accept_now=True,expected_total=18009)
    admin.request("new-order",dict(request,expected_total=18010),expect=409)
    pair=admin.request("new-order",request)
    items=owner.request("order",id=pair["id"])["items"]
    assert pair["total"]==18009 and [i["price_adjustment"] for i in items]==[-1001,-1000]
    one=admin.request("new-order",form([dict(line,quantity=1,teeth="11")]))["id"]
    extra=admin.request("catalog",clinic=clinic,doctor_id=first,basket=veneer+":1",extend=one)
    assert extra["total"]==18009 and extra["change"]==9005
    add=dict(id=one,basket_version=extra["version"],items=[dict(line,quantity=1,teeth="12")])
    admin.request("order-catalog",add)
    admin.request("order-catalog",dict(add,items=[dict(line,quantity=1,teeth="13")]),expect=409)
    assert owner.request("order",id=one)["total"]==18009
    print("PASS one plus one keeps 180.09, outdated preview refused",flush=True)
    manual=dict(name="Ручная работа",price="12",quantity=1,unit_mode="service")
    pending=admin.request("new-order",form([line,manual,dict(entry("RX-C"),teeth="13 14")]))
    assert owner.request("order",id=pending["id"])["total"]==18009+1200+860000
    token=owner.request("invite",dict(id=clinic,clinic_doctor_id=first))["token"]
    login=Client().register("doctor",token,f["password"])
    doctor=sign_in(login,f["password"])
    doctor.request("catalog",doctor_id=second,expect=403)
    visible,=doctor.request("catalog",reprice=veneer,portal="1")["rows"]
    assert "entry_revision" not in visible and "list_price" not in visible and "doctor_rate" not in visible
    claim=doctor.request("new-order",form([dict(line,entry_revision=None)]))
    assert owner.request("order",id=claim["id"])["total"]==18009
    markup=owner.request("clinic-discount",dict(clinic=clinic,direction="markup",percent="10",revision=rule["revision"]))
    higher=admin.request("new-order",form([entry("RX-V")]))
    assert owner.request("order",id=higher["id"])["total"]==22011
    owner.request("clinic-discount",dict(clinic=clinic,discount="10",revision=markup["revision"]))
    print("PASS two crowns 180.09, allocation -10.01 and -10.00, markup 220.11, manual and negotiated amounts unchanged, clinic role",flush=True)
    return users,dict(clinic=clinic,note=note)


def run(pw,peer,folder):
    from isolated_browser_client import button,check,choose,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","clinics/"+f["clinic"]+"?mode=pricing")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    try:
        choose(p,"Цены для","Ким")
        row=p.get_by_role("row").filter(has_text="RX-C")
        button(row,"Цена врача").click()
        dialog=p.get_by_role("dialog")
        dialog.get_by_label("Цена за единицу, ₽",exact=True).fill("4200")
        check(p,dialog,folder,"rate","price")
        button(dialog,"Сохранить").click()
        expect(row).to_contain_text("Тариф врача")
        p=visit("administrator","orders/new")
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Ким")
        button(p,"Вставить задание врача").click()
        p.get_by_label("Текст задания врача",exact=True).fill(f["note"])
        button(p,"Заполнить наряд").click()
        total=p.get_by_role("region",name="Приёмка наряда")
        work=p.get_by_role("region",name="Работа 1",exact=True)
        expect(total).to_contain_text(re.compile(r"8\s*400,00"))
        expect(work).to_contain_text("Тариф врача")
        choose(p,"Врач","Смирнова")
        expect(total).to_contain_text(re.compile(r"8\s*600,00"))
        expect(work).to_contain_text("Прайс клиники")
        expect(work.get_by_label("Оттенок",exact=True)).to_have_value("A2")
        expect(work.get_by_label("Материал",exact=True)).to_have_value("Диоксид циркония")
        expect(work.get_by_label("Зубы FDI",exact=True)).to_have_value("11 12")
        check(p,work,folder,"switch","price")
        choose(p,"Врач","Ким")
        expect(total).to_contain_text(re.compile(r"8\s*400,00"))
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        assert saved[-1][2]["total"]==840000
        print("PASS owner edits doctor rate, switching doctors 8400 → 8600 → 8400 without losing shade, material, FDI or quantity",flush=True)
        p=visit("administrator","orders/new")
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        button(p,"Вставить задание врача").click()
        p.get_by_label("Текст задания врача",exact=True).fill(f["note"].replace("RX-C","RX-V"))
        button(p,"Заполнить наряд").click()
        total=p.get_by_role("region",name="Приёмка наряда")
        expect(total).to_contain_text("180,09")
        expect(total).to_contain_text("Скидка 10%")
        check(p,total,folder,"total","price")
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        assert len(saved)==2 and saved[-1][2]["total"]==18009 and not errors,(saved,errors)
        print("PASS displayed and accepted totals 180.09, desktop and mobile",flush=True)
    except Exception:
        print("page errors",errors,flush=True)
        p.screenshot(path=folder/"Dental-price-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
