"""An office request must never reserve stock or start production until it is accepted."""
import re
import uuid


def fixture():
    from datetime import date,timedelta
    from journal_shift import setup
    from supply_roles import sign_in
    from smoke import ORIGIN
    assert ORIGIN=="https://dental.invalid"
    f=setup()
    due=(date.today()+timedelta(days=5)).isoformat()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner,admin,tech=users.values()
    stock=owner.request("material",dict(name="Цирконий",sku="ZR-RQ",unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=stock,quantity="10",unit_cost="100",lot="T-1",note="Тест"))
    def reserved():
        return owner.request("material",id=stock)["reserved"]
    pending=owner.request("catalog-item",dict(name="Временная коронка",sku="TEMP-RQ",unit="шт.",price="1800",journal_kind="single"))["id"]
    estimate=owner.request("catalog-item",dict(name="Работа по оценке",sku="EST-RQ",unit="шт.",price="0",journal_kind="single"))["id"]
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0])
    def form(catalog,shade="A2",**kwargs):
        rate=admin.request("journal-quote",**scope,catalog_id=catalog)
        values=dict(**scope,catalog_id=catalog,branch=f["branch"],teeth=["11"],shade=shade,due_on=due,
                    kind="single",source="digital",handover_mode="self",version=rate["version"],save_request=True)
        return dict(values,**kwargs)
    def accept(user,card,**kwargs):
        data=dict(id=card["id"],status="accepted",intake_version=card["intake"]["version"])
        user.request("status",data,**kwargs)
    def card(oid):
        return owner.request("journal",id=oid)
    def blocked(oid):
        c=card(oid)
        assert c["status"]=="new" and not c["planned_production"] and not c["team"] and not c["charged"],c
        assert not tech.request("production-queue",order=oid)
        accept(admin,c,expect=409)
        return c
    admin.request("journal-create",form(f["catalog"]),expect=409)
    admin.request("journal-create",form(pending,save_request=False),expect=409)
    admin.request("journal-create",form(pending,teeth=["11","11"]),expect=422)
    admin.request("journal-create",form(pending,expected_totals=[1]),expect=409)
    key=str(uuid.uuid4())
    data=form(f["catalog"],shade="",note="Проверить цвет")
    req=admin.request("journal-create",data,key=key)
    assert req==admin.request("journal-create",data,key=key)
    oid=req["id"]
    c=blocked(oid)
    assert c["command"]=="clarify" and c["intake"]["missing"][0]["fields"]==["shade"]
    record=dict(id=oid,intake_version=c["intake"]["version"],source="Врач по телефону",confirmed=True,
                answers=[dict(item_id=c["items"][0]["id"],shade="B2")])
    admin.request("order-clarification-record",record)
    accept(admin,c,expect=409)
    revised=card(oid)
    assert revised["command"]=="accept" and revised["items"][0]["shade"]=="B2"
    assert revised["items"][0]["technical_note"]=="Проверить цвет"
    accept(admin,revised)
    accept(admin,revised,expect=403)
    accept(owner,revised,expect=409)
    assert len(tech.request("production-queue",order=oid))==1
    assert not card(oid)["intake"]
    print("PASS deferred shade, idempotent save, invalid composition, stale and duplicate acceptance",flush=True)
    priced=admin.request("journal-create",form(estimate))["id"]
    c=blocked(priced)
    assert c["command"]=="price" and c["total"]==0 and not c["items"][0]["no_charge"]
    prices=dict(id=priced,prices=["1900"],reason="Согласовано с клиникой",intake_version=c["intake"]["version"])
    admin.request("order-price-override",prices,expect=403)
    owner.request("order-price-override",prices)
    owner.request("order-price-override",prices,expect=409)
    c=blocked(priced)
    assert c["command"]=="request-setup" and c["total"]==190000
    owner.request("production-template",dict(id=estimate,steps=[dict(name="Обработка",technician_id=tech.session()["id"],
        minutes=8,material_id=stock,quantity="1.5")]))
    accept(admin,c,expect=409)
    updated=card(priced)
    assert updated["command"]=="accept"
    assert reserved()==0
    admin.request("status",dict(id=priced,status="accepted",handover_mode="delivery",intake_version=updated["intake"]["version"]),expect=409)
    accept(admin,updated)
    result=card(priced)
    assert result["total"]==190000 and result["items"][0]["price_source"]=="override"
    assert result["handover_mode"]=="self" and result["planned_production"]
    assert reserved()==1500
    owner.request("order-price-override",prices,expect=409)
    print("PASS price decision by owner, missing plan, repair, original handover, locked price",flush=True)
    # A physical request can keep its own delivery destination while the
    # clinic's billing rule is under review. Approval uses the new rule.
    revision=owner.request("journal-quote",**scope,catalog_id=f["catalog"])["accrual_revision"]
    policy=owner.request("journal-accrual",dict(clinic=f["clinic"],basis="review",revision=revision))
    destination=dict(kind="custom",address="Тестовая, 9",contact="Стойка",confirmed=True)
    physical=form(f["catalog"],source="physical",samples=dict(mode="pending"),handover_mode="delivery",delivery_to=destination)
    another=admin.request("journal-create",physical)["id"]
    held=blocked(another)
    assert held["request"]["review"] and held["alternate_delivery"] and held["items"][0]["input_kind"]=="physical"
    owner.request("journal-payment",dict(id=another,amount="1"),expect=409)
    owner.request("production-plan",dict(order_id=another),expect=409)
    owner.request("journal-accrual",dict(clinic=f["clinic"],basis="ready",revision=policy["revision"],confirmed=True))
    accept(admin,held,expect=409)
    accept(admin,card(another))
    final=card(another)
    assert final["delivery_point"]["address"]==destination["address"]
    assert final["accrual_basis"]=="ready" and final["handover_mode"]=="delivery" and final["planned_production"]
    print("PASS contract review, retained destination, physical sample, no early billing or production",flush=True)
    # A priced position with stock must wait for the other position, too.
    form_a=form(estimate)
    form_b=form(f["catalog"],shade="",teeth=["22"])
    mixed=admin.request("journal-create",dict(form_a,works=[form_a,form_b]))["id"]
    assert blocked(mixed)["command"]=="clarify"
    assert reserved()==1500
    owner.request("status",dict(id=mixed,status="canceled"))
    assert reserved()==1500 and not card(mixed)["intake"]
    print("PASS material reserve 0 to 1.5 g only after confirmation, mixed request canceled without extra reserves",flush=True)
    return users,dict(due=due,item=pending)


def run(pw,peer,folder):
    from isolated_browser_client import session,button,expect,choose
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("administrator","journal/new?fresh=1")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        doctor=p.get_by_label("Найти врача",exact=True)
        doctor.fill("Смирнова")
        expect(p.locator("[data-doctor-result]")).to_have_count(1)
        doctor.press("Enter")
        p.get_by_label("Срок",exact=True).fill(f["due"])
        work=p.get_by_label("Работа из прайса",exact=True)
        work.fill("TEMP-RQ")
        p.get_by_role("option",name=re.compile("Временная коронка")).click()
        p.get_by_label("Зубы FDI",exact=True).fill("11 12")
        p.get_by_label("Оттенок",exact=True).fill("A2")
        submit=button(p,"Сохранить заявку")
        expect(submit).to_be_enabled()
        expect(button(p,"Принять наряд")).to_have_count(0)
        expect(p.get_by_text("Заявка появится в журнале. Производство пока не начнётся.")).to_be_visible()
        submit.evaluate("e=>e.scrollIntoView({block:'center'})")
        p.screenshot(path=folder/"Dental-request-save.png",animations="disabled")
        submit.click()
        p.wait_for_url(re.compile(r"#/journal/[0-9a-f-]{36}$"))
        oid=p.url.split("/")[-1]
        expect(p.get_by_role("region",name="Что мешает приёмке")).to_be_visible()
        expect(p.get_by_role("link",name="Открыть в прайсе")).to_have_count(0)
        assert len(saved)==1 and saved[0][2]["id"]==oid
        owner=visit("email","journal/"+oid)
        why=owner.get_by_role("region",name="Что мешает приёмке")
        expect(why).to_contain_text("Нет плана работ")
        for width in (390,1366):
            owner.set_viewport_size(dict(width=width,height=820))
            assert why.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
            why.screenshot(path=folder/("Dental-request-reason-"+str(width)+".png"))
        why.get_by_role("link",name="Открыть в прайсе").click()
        button(owner,"Операция").click()
        owner.get_by_label("Название",exact=True).first.fill("Обработка")
        owner.get_by_label("Норматив, мин.",exact=True).fill("10")
        choose(owner,"Техник по умолчанию","Техник смены")
        button(owner,"Сохранить шаблон").click()
        owner.wait_for_url(re.compile(r"#/journal/"+oid+"$"))
        expect(button(owner,"Принять наряд")).to_be_enabled()
        button(p,"Проверить ещё раз").click()
        button(p,"Принять наряд").click()
        expect(p.get_by_text("Всё готово к приёмке.",exact=False)).to_have_count(0)
        expect(p.get_by_text("Техник смены",exact=False).first).to_be_visible()
        assert p.url.endswith(oid) and len(saved)==1 and not errors,errors
        print("PASS administrator saves two crowns, owner adds plan and returns, administrator accepts same order",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
