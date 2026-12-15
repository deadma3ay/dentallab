"""Ordinary physical jobs in a disposable lab with courier and production checks."""
import re
import uuid


def fixture():
    from journal_shift import setup,toggle
    from supply_roles import sign_in
    from smoke import Client,ORIGIN
    assert ORIGIN=="https://dental.invalid"
    f=setup()
    toggle(f["lab"],False)
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner,admin,tech=users.values()
    clinic,branch=f["clinic"],f["branch"]
    admin.request("journal-sample-options",clinic=clinic,branch=branch,expect=403)
    tech.request("order-sample-options",clinic=clinic,branch=branch,expect=403)
    sku=owner.request("catalog-item",dict(name="Коронка для слепка",sku="CAST",unit="шт.",price="4500",
        journal_kind="single",material="Керамика"))["id"]
    owner.request("production-template",dict(id=sku,steps=[
        dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
    work,=admin.request("catalog",clinic=clinic,active="1",q="CAST")["rows"]
    form=dict(clinic=clinic,branch=branch,doctor_id=f["doctors"][0],title=work["name"],
        entry_units=True,source="physical",priority="normal",due_on="2031-02-01",accept_now=True,
        expected_total=900000,items=[dict(catalog_id=sku,quantity=2,unit_mode="single",teeth="12 11",
            shade="A2",entry_revision=work["entry_revision"],catalog_price=work["price"])])
    here=dict(mode="here",received_from="Регистратура",positions=[[0],[0]])
    admin.request("new-order",dict(form,source="digital",office_samples=here),expect=409)
    admin.request("new-order",dict(form,office_samples=dict(here,positions=[[0],[]])),expect=422)
    site,=admin.request("clinic-branches",clinic=clinic)
    review=dict(date="2031-01-31",ready=True,branch=branch,revision=site["revision"],count=2)
    review.update({"from":"10:00","to":"14:00"})
    collect=dict(mode="collect",shipment_count=2,shipment_contents=["Для 12","Для 11"],positions=[[0],[1]],
        address=site["address"],contact="Стойка",visit_date=review["date"],window_from="10:00",window_to="14:00")
    for patch,status in [({"revision":-1},409),({"ready":False},422),({"count":1},409)]:
        admin.request("new-order",dict(form,office_samples=dict(collect,pickup_review=dict(review,**patch))),expect=status)
    assert not owner.request("orders")["rows"] and not owner.request("logistics")
    key=str(uuid.uuid4())
    request=dict(form,office_samples=dict(collect,pickup_review=review))
    order=admin.request("new-order",request,key=key)["id"]
    assert admin.request("new-order",request,key=key)["id"]==order
    def filtered(state):
        return [r["id"] for r in admin.request("orders",sample_state=state)["rows"]]
    def actions():
        return {r["id"]:r["office_action"] for r in admin.request("orders",status="attention")["rows"]}
    assert filtered("pickup")==[order] and not filtered("review")
    assert order not in actions()
    admin.request("orders",sample_state="mistake",expect=422)
    doctor=Client()
    doctor.register("Смирнова",owner.request("invite",dict(id=clinic,clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    doctor.request("orders",sample_state="receive",expect=403)
    private,=doctor.request("orders")["rows"]
    assert "sample_states" not in private and "team" not in private
    card=lambda:admin.request("order",id=order)["office_samples"]
    a,b=card()["samples"]
    rid=a["request_id"]
    assert b["request_id"]==rid and len(admin.request("logistics",order=order))==1
    assert [(i["teeth"],i["sample_ids"]) for i in card()["items"]]==[("12",a["id"]),("11",b["id"])]
    assert len(admin.request("logistics-item",id=rid)["linked_samples"])==2
    assert not admin.request("order-sample-options",clinic=clinic,branch=branch)
    admin.request("logistics-new",dict(order_id=order,kind="pickup"),expect=409)
    tasks=lambda:tech.request("production-queue",order=order)
    job=lambda t:dict(order_id=order,id=t["id"])
    assert len(tasks())==2 and not any(t["source_ready"] for t in tasks())
    tech.request("production-start",job(tasks()[0]),expect=409)
    box=dict(id=order,shipment_id=a["id"])
    admin.request("order-sample-accept",box,expect=409)
    for state in ("scheduled","on_way","picked_up"):
        owner.request("logistics-status",dict(id=rid,status=state,courier="Тестовый курьер",
            shipment_ids=[a["id"],b["id"]]))
    admin.request("order-sample-accept",box)
    assert filtered("receive")==filtered("review")==[order] and not filtered("pickup")
    assert actions()[order]=="receive"
    assert not any(t["source_ready"] for t in tasks())
    tech.request("order-sample-review",dict(box,decision="approved",checked=True),expect=403)
    admin.request("order-sample-review",dict(box,decision="approved",checked=True))
    assert filtered("receive")==[order] and not filtered("checked") and not filtered("review")
    admin.request("order-sample-review",dict(box,decision="approved",checked=True),expect=409)
    ready,=[t for t in tasks() if t["source_ready"]]
    blocked,=[t for t in tasks() if not t["source_ready"]]
    tech.request("production-start",job(blocked),expect=409)
    tech.request("production-start",job(ready))
    tech.request("production-finish",job(ready))
    print("PASS two physical units, pickup replay, stale branch, rollback, permissions, per-unit start and inspection",flush=True)

    pending=admin.request("new-order",form)["id"]
    assert filtered("link")==[pending]
    assert actions()[pending]=="link"
    later=admin.request("order",id=pending)["office_samples"]
    link=dict(id=pending,version=later["version"],samples=here)
    admin.request("order-sample-link",dict(link,version="old"),expect=409)
    admin.request("order-sample-link",link)
    admin.request("order-sample-link",link,expect=409)
    sample,=admin.request("order",id=pending)["office_samples"]["samples"]
    rejected=dict(id=pending,shipment_id=sample["id"])
    admin.request("order-sample-review",dict(rejected,decision="rejected",reason="Скол",checked=True))
    assert filtered("replace")==[pending]
    admin.request("order-sample-replace",dict(rejected,samples=here))
    assert not filtered("replace") and filtered("review")==[pending]
    assert not any(t["source_ready"] for t in tech.request("production-queue",order=pending))
    owner.request("status",dict(id=pending,status="canceled"))
    assert len(owner.request("order",id=pending)["return_draft"]["sample_ids"])==2
    held=admin.request("new-order",dict(request,accept_now=False))["id"]
    places=admin.request("order",id=held)["office_samples"]["samples"]
    add=dict(id=held,items=[dict(catalog_id=sku,quantity=1)])
    admin.request("order-catalog",add,expect=422)
    admin.request("order-catalog",dict(add,sample_ids=[places[0]["id"]]))
    assert admin.request("order",id=held)["office_samples"]["items"][-1]["sample_ids"]==places[0]["id"]
    owner.request("status",dict(id=held,status="canceled"))
    assert owner.request("logistics-item",id=places[0]["request_id"])["status"]=="canceled"
    pickup=admin.request("logistics-new",dict(collect,kind="pickup",clinic=clinic,branch=branch,shipment_count=1,
        shipment_contents=["Синий контейнер"]))["id"]
    unit,=admin.request("order-sample-options",clinic=clinic,branch=branch)
    assert unit["request_id"]==pickup
    print("PASS deferred receipt, replacement, cancellation, return, append, spare pickup",flush=True)
    chain=owner.request("catalog-item",dict(name="Смена исполнителя",sku="ROUTE",unit="шт.",price="4500",
        journal_kind="single",material="Керамика"))["id"]
    owner.request("production-template",dict(id=chain,steps=[
        dict(name="Моделирование",technician_id=tech.session()["id"],minutes=8),
        dict(name="Полировка",assignee="Второй техник",minutes=10)]))
    product,=admin.request("catalog",clinic=clinic,active="1",q="ROUTE")["rows"]
    running=admin.request("new-order",dict(form,source="digital",title=product["name"],expected_total=450000,
        items=[dict(catalog_id=chain,quantity=1,unit_mode="single",teeth="21",shade="A2",
            entry_revision=product["entry_revision"],catalog_price=product["price"])]))["id"]
    owner.request("production-source",dict(order_id=running,reference="SCAN-ROUTE"))
    step=next(t for t in tech.request("production-queue",order=running) if t["name"]=="Моделирование")
    tech.request("production-start",dict(order_id=running,id=step["id"]))
    print("PASS office package filters, clinic privacy, split assignments",flush=True)
    return users,dict(assignment=order,pickup=pickup)


def run(pw,peer,folder):
    from order_menu import order_step
    from isolated_browser_client import button,check,choose,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        def form():
            p=visit("administrator","orders/new")
            choose(p,"Клиника","Белая линия")
            choose(p,"Врач","Смирнова")
            p.get_by_label("Срок",exact=True).fill("03022031")
            p.get_by_label("Работа из прайса",exact=True).fill("CAST")
            p.get_by_role("option",name=re.compile("CAST")).click()
            button(p,"11").click()
            button(p,"12").click()
            choose(p,"Оттенок","A2")
            choose(p,"Что передаёт клиника","Слепок или модель")
            return p
        region=lambda p:p.get_by_role("region",name="Где слепок или модель?")
        approved="Слепок проверен и пригоден"
        p=form()
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        button(p,"Уже в лаборатории").click()
        p.get_by_label("Кто передал").fill("Врач клиники")
        check(p,region(p),folder,"here","office-samples")
        button(p,"Принять наряд").click()
        expect(p.get_by_text("Передал · Врач клиники")).to_be_visible()
        button(p,approved).click()
        expect(p.get_by_text(re.compile("Пригодно · 11, 12"))).to_be_visible()
        p=form()
        button(p,"Нужен забор").click()
        p.get_by_label("Кому позвонить в клинике").fill("Администратор")
        for label,value in [("Дата забора","01022031"),("С","10:00"),("До","11:30")]:
            p.get_by_label(label,exact=True).fill(value)
        p.get_by_role("checkbox",name=re.compile("К указанному времени")).check()
        check(p,region(p),folder,"collect","office-samples")
        button(p,"Принять наряд").click()
        expect(p.get_by_text(re.compile("Ожидает забора · 11, 12"))).to_be_visible()
        expect(button(p,approved)).to_have_count(0)
        p=form()
        button(p,"Забор создан").click()
        p.get_by_role("checkbox",name=re.compile("Синий контейнер")).check()
        check(p,region(p),folder,"existing","office-samples")
        button(p,"Принять наряд").click()
        expect(p.locator('a[href="#/logistics/'+f["pickup"]+'"]')).to_be_visible()
        p=visit("administrator","orders")
        table=p.get_by_role("table",name="Заказы",exact=True)
        current=table.locator("tbody tr").filter(has_text="Смена исполнителя")
        team_label=re.compile("^Исполнители и этапы наряда № ")
        current.get_by_role("button",name=team_label).click()
        team=p.get_by_role("dialog",name=team_label)
        expect(team).to_contain_text("В работе · Моделирование")
        expect(team).to_contain_text("Дальше · Полировка · Второй техник")
        p.keyboard.press("Escape")
        expect(team).to_have_count(0)
        shipment=table.locator("tbody tr").filter(has=p.locator('[data-order-link="'+f["assignment"]+'"]'))
        order_step(p,"Принять у курьера",row=shipment,missing=["Проверить слепок"])
        check(p,current,folder,"current","office-flow")
        button(p,"Фильтры").click()
        field=p.get_by_role("combobox",name="Слепок или модель",exact=True)
        field.click()
        field.press_sequentially("курьер")
        p.get_by_role("option",name="У курьера",exact=True).click()
        button(p,"Применить").click()
        expect(table.locator("tbody tr")).to_have_count(1)
        check(p,table.locator(".."),folder,"receive","office-flow")
        p.set_viewport_size(dict(width=390,height=844))
        order_step(p,"Принять у курьера",order_id=f["assignment"],select=True)
        expect(p.locator('[data-sample-step="receive"]')).to_be_focused()
        button(p,"Принять место 2").click()
        expect(button(p,approved)).to_be_visible()
        p=visit("administrator","orders?sample_state=review")
        order_step(p,"Проверить слепок",order_id=f["assignment"],select=True)
        expect(p.locator('[data-sample-step="review"]')).to_be_focused()
        button(p,approved).click()
        expect(p.get_by_text(re.compile("Пригодно · "))).to_have_count(2)
        print("PASS current vs later, searchable filter, direct receipt and review on desktop and phone",flush=True)
        p=form()
        button(p,"Уже в лаборатории").click()
        p.get_by_label("Кто передал").fill("Старое значение")
        choose(p,"Что передаёт клиника","Скан или файл")
        expect(region(p)).to_have_count(0)
        choose(p,"Что передаёт клиника","Слепок или модель")
        expect(button(p,"Укажу позже")).to_have_attribute("aria-pressed","true")
        button(p,"Принять наряд").click()
        expect(p.get_by_text("Указать, где слепок или модель",exact=True)).to_be_visible()
        p=visit("administrator","orders?sample_state=link")
        order_step(p,"Указать, где слепок",select=True)
        expect(p.get_by_text("Указать, где слепок или модель",exact=True)).to_be_focused()
        button(p,"Уже в лаборатории").click()
        p.get_by_label("Кто передал").fill("Курьер клиники")
        button(p,"Отметить получение").click()
        expect(p.get_by_text("Передал · Курьер клиники")).to_be_visible()
        check(p,p.locator("section").filter(has=button(p,approved)).last,folder,"check","office-samples")
        assert len(saved)==4 and not errors,(len(saved),errors)
        print("PASS administrator local intake, courier request, link existing, receive remaining shipment, switch source, deferred receipt, desktop and phone")
    finally:
        if errors: print(errors)
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
