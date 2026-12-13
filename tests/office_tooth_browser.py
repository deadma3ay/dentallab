"""Ordinary form, pending admission and catalogue permissions. Isolated lab only."""
import re
import uuid


def fixture():
    from incoming_scans import fixture as incoming
    from journal_shift import toggle
    from smoke import ORIGIN,Client
    assert ORIGIN=="https://dental.invalid"
    users,f=incoming()
    toggle(f["lab"],False)
    owner,admin,tech=[users[k] for k in ("email","administrator","technician")]
    clinic=f["clinic"]
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=clinic,clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    users["doctor"]=doctor
    def product(sku,name,kind,price):
        i=owner.request("catalog-item",dict(name=name,sku=sku,price=price,unit="шт.",journal_kind=kind,
            material="Керамика"))["id"]
        owner.request("production-template",dict(id=i,steps=[dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
        return i
    crown=product("CHK-A","Коронка стандарт","single","4200")
    bridge=product("CHK-B","Мост","bridge","4000")
    third=product("CHK-C","Винир тест","single","2000")
    def line(sku,teeth):
        c,=admin.request("catalog",clinic=clinic,q=sku,active="1")["rows"]
        return dict(catalog_id=c["id"],entry_revision=c["entry_revision"],catalog_price=c["price"],
            unit_mode=c["journal_kind"],quantity=len(teeth.split()),teeth=teeth,shade="A2")
    a,b,c=line("CHK-A","14"),line("CHK-B","14 15 16"),line("CHK-C","14")
    form=dict(clinic=clinic,doctor_id=f["doctors"][0],branch=f["branch"],priority="normal",source="digital",
        entry_units=True,title="Сверка состава",due_on="2031-02-05",items=[a,b])
    accept=dict(form,accept_now=True,expected_total=1620000)
    admin.request("new-order",accept,expect=422)
    admin.request("new-order",form,expect=422)
    doctor.request("new-order",form,expect=422)
    manual=dict(name="Ручная работа",price="12",quantity=1,unit_mode="single",teeth="14")
    for pair in [[a,a],[manual,b],[manual,manual]]:
        admin.request("new-order",dict(form,items=pair),expect=422)
    assert not admin.request("orders")["count"]
    print("PASS ordinary intake, request and clinic submission blocked for incompatible 14, repeated SKU and manual overlaps",flush=True)
    def grant(x,y,allow):
        i=owner.request("catalog",id=x)
        j=owner.request("catalog",id=y)
        return dict(id=x,peer=y,tariff_revision=i["tariff_revision"],peer_revision=j["tariff_revision"],
            tooth_revision=i["tooth_revision"],allow=allow)
    rule="journal-tooth-pair"
    initial=grant(crown,bridge,True)
    for who in [admin,tech,doctor]:
        who.request(rule,initial,expect=403)
    owner.request(rule,dict(initial,peer=str(uuid.uuid4())),expect=404)
    owner.request(rule,initial)
    owner.request(rule,initial,expect=409)
    lookup=dict(pair_ids=crown+","+bridge)
    assert doctor.request("catalog",**lookup)==dict(together={crown:[bridge],bridge:[crown]})
    assert not admin.request("catalog",pair_ids=crown+","+third)["together"]
    admin.request("catalog",pair_ids=",".join([crown]*21),expect=422)
    owner.request(rule,grant(bridge,third,True))
    admin.request("new-order",dict(form,items=[a,b,c]),expect=422)
    owner.request(rule,grant(bridge,third,False))
    accepted=admin.request("new-order",accept)["id"]
    pending=admin.request("new-order",form)["id"]
    def card(order):
        return owner.request("order",id=order)
    version=card(pending)["inquiry"]["version"]
    owner.request(rule,grant(bridge,crown,False))
    stale=card(pending)
    assert "14" in stale["inquiry"]["tooth_conflict"] and "accepted" not in stale["next"]
    for patch in [{},{"inquiry_version":version},{"inquiry_version":stale["inquiry"]["version"]}]:
        admin.request("status",dict(id=pending,status="accepted",**patch),expect=409)
    assert not card(pending)["planned_production"] and card(pending)["status"]=="new"
    assert not tech.request("production-queue",order=pending)
    locked=card(accepted)
    assert locked["total"]==1620000 and len(tech.request("production-queue",order=accepted))==2 and len(locked["items"])==2
    print("PASS owner-only, stale edits, both directions, no transitive grant, pending order held, accepted order unaffected",flush=True)
    oid=admin.request("new-order",dict(form,items=[a]))["id"]
    admin.request("order-catalog",dict(id=oid,items=[b]),expect=422)
    assert len(card(oid)["items"])==1 and card(oid)["total"]==420000
    legacy=dict(form,entry_units=False)
    admin.request("new-order",legacy,expect=422)
    free=admin.request("new-order",dict(form,items=[dict(manual,price="0")]))["id"]
    item=card(free)
    assert not item["inquiry"]["priced"] and "accepted" not in item["next"]
    owner.request("status",dict(id=free,status="accepted"),expect=409)
    owner.request("order-price-override",dict(id=free,price_version=item["price_version"],prices=["400"],reason="Оценка работы"))
    assert "accepted" in card(free)["next"]
    print("PASS legacy create and append blocked atomically, zero-price acceptance through status blocked until owner valuation",flush=True)
    note="Артикул: CHK-A\nЗубы: 14\nОттенок: A2\nАртикул: CHK-B\nЗубы: 14, 15, 16\nОттенок: A2\nСрок: 05.02.2031"
    return users,dict(crown=crown,bridge=bridge,pending=pending,note=note)


def run(pw,peer,folder):
    from isolated_browser_client import add,button,check,choose,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","orders/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    try:
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Ким")
        button(p,"Вставить задание врача").click()
        note=p.get_by_label("Текст задания врача",exact=True)
        proposal=p.get_by_role("region",name="Задание врача")
        note.fill(f["note"])
        expect(proposal).to_contain_text("Зуб 14 выбран в работах № 1 и № 2")
        expect(button(p,"Заполнить наряд")).to_have_count(0)
        note.fill(f["note"].replace("Зубы: 14\n","Зубы: 13\n"))
        button(p,"Заполнить наряд").click()
        row=p.get_by_role("region",name="Работа 1",exact=True)
        other=p.get_by_role("region",name="Работа 2",exact=True)
        total=p.get_by_role("region",name="Приёмка наряда")
        teeth=row.get_by_label("Зубы FDI",exact=True)
        teeth.fill("14")
        for r in [row,other]:
            expect(button(r,"14")).to_have_attribute("aria-invalid","true")
        expect(button(p,"Сохранить заявку")).to_be_disabled()
        expect(button(p,"Принять наряд")).to_have_count(0)
        check(p,other,folder,"duplicate","same")
        button(other,"14").click()
        expect(button(p,"Принять наряд")).to_be_enabled()
        expect(other.get_by_label("Зубы FDI",exact=True)).to_have_value("15 16")
        expect(total).to_contain_text(re.compile(r"12\s*200,00"))
        button(other,"14").click()
        expect(button(p,"Сохранить заявку")).to_be_disabled()
        expect(button(p,"Отложить")).to_be_enabled()
        print("PASS assignment and manual change flagged in both rows, one click to fix, held draft still available",flush=True)
        pending=visit("email","orders/"+f["pending"])
        hold=pending.get_by_role("region",name="Проверка состава")
        expect(hold).to_contain_text("Зуб 14")
        expect(button(pending,"Принять наряд")).to_have_count(0)
        check(pending,hold,folder,"hold","same")
        owner=visit("email","catalog/"+f["crown"])
        expect(owner.get_by_text("Работы на одном зубе",exact=True)).to_be_visible()
        def allow():
            add(owner,"Мост","Выбрать работу")
            button(owner,"Разрешить сочетание").click()
            expect(owner.get_by_label("Разрешённые сочетания")).to_contain_text("CHK-B")
        allow()
        button(hold,"Проверить ещё раз").click()
        expect(button(pending,"Принять наряд")).to_be_visible()
        button(p,"Проверить сочетание ещё раз").click()
        expect(total).to_contain_text("разрешены в прайсе")
        expect(total).to_contain_text(re.compile(r"16\s*200,00"))
        check(p,total,folder,"allowed","same")
        button(owner,"Запретить").click()
        button(owner,"Запретить сочетание").click()
        expect(owner.get_by_text(re.compile("Удалено разрешение"))).to_be_visible()
        button(p,"Принять наряд").click()
        expect(p.get_by_text(re.compile("нет разрешения в каталоге"))).to_be_visible()
        button(p,"Проверить сочетание ещё раз").click()
        expect(button(other,"14")).to_have_attribute("aria-invalid","true")
        expect(teeth).to_have_value("14")
        expect(row.get_by_label("Оттенок",exact=True)).to_have_value("A2")
        allow()
        button(p,"Проверить сочетание ещё раз").click()
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(p.get_by_role("table",name="Позиции заказа").locator("tbody tr")).to_have_count(2)
        assert [x[2]["total"] for x in saved if x[1]=="new-order"]==[1620000] and not errors,(saved,errors)
        print("PASS stale grant revoked before submit, no lost fields, refresh and one accepted order with two constructions for 16200",flush=True)
    except Exception:
        print("page errors",errors,flush=True)
        for i,page in enumerate([p,locals().get("pending"),locals().get("owner")]):
            if page: page.screenshot(path=folder/f"Dental-same-error-{i}.png")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
