"""Use a disposable lab, no purchase email, no external integrations."""
from datetime import datetime, timedelta
import json
import re
from zoneinfo import ZoneInfo


def fixture(f):
    from journal_shift import toggle
    from smoke import Client, ORIGIN
    from supply_roles import invite,sign_in
    assert ORIGIN=="https://dental.invalid"
    toggle(f["lab"],False)
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner,admin,tech=users.values()
    users["purchaser"],_=invite(owner,"purchaser",f["password"],f["lab"][:8])
    clinic=Client()
    clinic.register("Клиника",owner.request("invite",dict(id=f["clinic"]))["token"],f["password"])
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    due=today+timedelta(days=2)
    expected=due+timedelta(days=1)
    material=owner.request("material",dict(name="Цирконий для фрезеровки",sku="ZR-HT",unit="г",minimum="0",target="0"))["id"]
    supplier=owner.request("supplier",dict(name="Учебный поставщик",email="lab@example.test"))["id"]
    owner.request("supplier-material",dict(supplier_id=supplier,material_id=material,supplier_sku="HT",
        preferred=True,unit_price="100"))
    owner.request("stock-receipt",dict(material=material,quantity="3",unit_cost="100",lot="А",note="Учебный приход"))
    owner.request("production-template",dict(id=f["catalog"],steps=[dict(name="Фрезеровка",minutes=12,
        technician_id=tech.session()["id"],material_id=material,quantity="2")]))
    def create(name,teeth,priority):
        deadline=expected+timedelta(days=1) if priority=="urgent" else due
        order=owner.request("new-order",dict(title=name,clinic=f["clinic"],branch=f["branch"],
            doctor_id=f["doctors"][0],source="digital",priority=priority,due_on=deadline.isoformat(),
            items=[dict(catalog_id=f["catalog"],quantity=1,teeth=t,shade="A2") for t in teeth]))["id"]
        owner.request("status",dict(id=order,status="accepted"))
        owner.request("production-source",dict(order_id=order,reference="SCAN-"+teeth[0]))
        return order
    normal=create("Две коронки",["11","12"],"normal")
    urgent=create("Срочная коронка",["21"],"urgent")
    def gaps(user,oid):
        row,=user.request("orders",q="две" if oid==normal else "срочная")["rows"]
        return [s for t in row["team"] for s in t.get("supply_gaps",[])]
    assert not admin.request("orders",status="attention")["count"]
    assert len(gaps(owner,normal))==1 and gaps(owner,normal)[0]["missing"]==1000
    before,=users["purchaser"].request("purchase-workspace")["alerts"]
    assert before["additional"]==3000 and not before["requests"]
    assert [r["unconfirmed"] for r in before["waiting_orders"]]==[2000,1000]
    assert all(k not in str(before) for k in (normal,urgent,"Две коронки","Срочная коронка"))
    po=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
    assert gaps(admin,normal)[0]["expected_on"] is None
    line,=owner.request("purchase-batch",id=po)["items"]
    assert int(line["quantity"])==3000
    owner.request("purchase-sent",dict(id=po))
    owner.request("supplier-invoice",dict(id=po,invoice_number="Т-1",invoice_date=today.isoformat(),invoice_amount="300"))
    owner.request("purchase-paid",dict(id=po,paid_on=today.isoformat(),payment_reference="УЧ-1"))
    owner.request("purchase-arrival",dict(id=po,revision=0,expected_on=expected.isoformat(),note="Ответ поставщика"))
    assert gaps(admin,normal)==[dict(need_by=due.isoformat(),expected_on=expected.isoformat())]
    assert gaps(owner,urgent)[0]["scheduled"]==2000
    alert,=owner.request("purchase-workspace")["alerts"]
    assert [r["id"] for r in alert["waiting_orders"]]==[urgent,normal]
    assert alert["ahead"]==2000 and alert["shortage"]==3000 and alert["additional"]==0
    assert [r["late"] for r in alert["waiting_orders"]]==[0,1000]
    print("PASS before supplier selection, priority over deadline, order dates, no duplicate",flush=True)
    for data in (clinic.request("orders"),clinic.request("order",id=normal)):
        assert all(key not in str(data) for key in ["supply_gaps",material,po,"ZR-HT"])
    for data in (admin.request("orders"),admin.request("order",id=normal)):
        assert all(key not in str(data) for key in [material,po,"ZR-HT","Цирконий для фрезеровки","Учебный поставщик"])
    print("PASS per-tooth gap, no ETA from draft, admin sees timing only, clinic has no stock data",flush=True)
    return users,dict(normal=normal,urgent=urgent,material=material,po=po,line=line["id"],day=today.isoformat(),
        date=expected.strftime("%d.%m.%Y"),due=due.strftime("%d.%m.%Y"))


def receive(users,f,phase):
    owner=users["email"]
    qty="2.5" if phase=="part" else "0.5"
    owner.request("purchase-check",dict(id=f["po"],checked=True,quantities={f["line"]:qty},
        waybill_number="Т-"+phase,waybill_date=f["day"]))
    assert not any(t.get("supply_gaps") for t in owner.request("order",id=f["urgent"])["team"])
    gaps=[s for t in owner.request("order",id=f["normal"])["team"] for s in t.get("supply_gaps",[])]
    if phase=="part":
        assert len(gaps)==1 and gaps[0]["missing"]==500 and gaps[0]["expected_on"] is None
    else:
        assert not gaps and not owner.request("orders",status="attention")["count"]
        task=next(t for t in users["technician"].request("production-queue",order=f["normal"]) if t["item_teeth"]=="12")
        users["technician"].request("production-start",dict(order_id=f["normal"],id=task["id"]))
        assert not owner.request("purchase-workspace")["alerts"]
        # A safety-stock alert with enough confirmed supply has no waiting order.
        m=owner.request("material",dict(name="Запас гипса",sku="PL",unit="г",minimum="4",target="5"))["id"]
        supplier=owner.request("supplier",dict(name="Поставка гипса",email="only@example.test"))["id"]
        owner.request("supplier-material",dict(supplier_id=supplier,material_id=m,supplier_sku="PL",preferred=True,unit_price="100",pack_quantity="5"))
        batch=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
        owner.request("purchase-sent",dict(id=batch))
        owner.request("purchase-arrival",dict(id=batch,revision=0,expected_on=f["day"],note="Учебная поставка"))


def run(pw,peer,folder):
    from order_menu import order_step,order_row
    from isolated_browser_client import button,check,expect,read_peer,session
    f,visit,_,errors,browser=session(pw,peer)
    def deliver(phase):
        print(json.dumps({"simulation":phase}),file=peer.stdin,flush=True)
        assert read_peer(peer)["ready"]
    def row(page):
        return order_row(page,f["normal"])
    try:
        admin=visit("administrator","orders")
        print("UI",admin.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        notice=row(admin).get_by_text("Ожидает материал · Ждём "+f["date"]+" · позже срока "+f["due"],exact=True)
        expect(notice.locator("..")).to_contain_text("Фрезеровка · 12")
        expect(notice.locator("..")).not_to_contain_text("Фрезеровка · 11")
        expect(row(admin)).not_to_contain_text("Цирконий для фрезеровки")
        order_step(admin,None,row=row(admin),missing=["Проверить материалы"])
        check(admin,admin.get_by_role("region",name="Реестр заказов"),folder,"office","supply")
        buyer=visit("purchaser","purchases")
        def queue(page):
            return page.get_by_role("region",name="Очередь на материал · Цирконий для фрезеровки")
        waiting=queue(buyer)
        expect(waiting.get_by_role("link")).to_have_count(0)
        jobs=waiting.get_by_role("listitem")
        expect(jobs).to_have_count(2)
        expect(jobs.first).to_contain_text("Срочный")
        expect(jobs.first).to_contain_text("Ожидается в срок")
        expect(jobs.last).to_contain_text("Придёт позже срока · 1 г")
        expect(waiting.locator("..")).to_contain_text("В расчёт вошли 2 г")
        check(buyer,waiting.locator(".."),folder,"purchaser","supply")
        office=visit("email","purchases")
        check(office,queue(office).locator(".."),folder,"owner-queue","supply")
        queue(office).get_by_role("link").last.click()
        expect(office.get_by_role("region",name="Резерв по заданиям")).to_contain_text("Не хватает 1 г")
        assert f["normal"] in office.url and "tab=stock" in office.url
        print("PASS buyer queue, owner link to reserve and same deadline in office, six viewports",flush=True)
        p=visit("email","orders?status=attention")
        order_step(p,"Проверить материалы",row=row(p),select=True)
        panel=p.get_by_role("region",name="Резерв по заданиям")
        expect(panel).to_be_visible()
        expect(p.get_by_role("combobox",name="Действие")).to_have_count(0)
        short=panel.get_by_role("listitem").filter(has_text="Не хватает")
        expect(short).to_have_count(1)
        expect(short).to_contain_text("12 · Фрезеровка")
        expect(short).to_contain_text("Не хватает 1 г")
        expect(short).to_contain_text("позже срока "+f["due"])
        expect(short.locator('a[href="#/purchases/'+f["po"]+'"]')).to_contain_text("1 г")
        expect(short.locator('a[href="#/stock/'+f["material"]+'"]')).to_contain_text("ZR-HT")
        check(p,panel,folder,"owner","supply")
        button(short,"Проверить замену").click()
        expect(p.get_by_role("dialog",name="План материала")).to_contain_text("12")
        p.keyboard.press("Escape")
        deliver("part")
        buyer.reload()
        expect(jobs).to_have_count(1)
        expect(jobs.first).to_contain_text("Нет даты поставки · 0,5 г")
        expect(waiting).not_to_contain_text("Срочный")
        check(buyer,waiting.locator(".."),folder,"queue-part","supply")
        p.reload()
        expect(short).to_contain_text("Не хватает 0,5 г")
        expect(short).to_contain_text("Дата поставки не подтверждена")
        expect(short.get_by_role("link",name="Проверить закупки")).to_be_visible()
        check(p,panel,folder,"part","supply")
        deliver("rest")
        buyer.reload()
        expect(buyer.get_by_role("region",name="Закупочные листы")).to_be_visible()
        expect(waiting).to_have_count(0)
        safety=buyer.get_by_role("listitem").filter(has_text="Запас гипса")
        expect(safety).to_contain_text("Материала хватит с учётом поставок")
        expect(safety).to_contain_text("Подтверждено в срок 5 г")
        expect(safety.get_by_role("region")).to_have_count(0)
        p.reload()
        expect(panel.get_by_text("Весь объём в резерве",exact=True)).to_have_count(2)
        expect(short).to_have_count(0)
        check(p,panel,folder,"ready","supply")
        admin.reload()
        team_label=re.compile("^Исполнители и этапы наряда № ")
        row(admin).get_by_role("button",name=team_label).click()
        team=admin.get_by_role("dialog",name=team_label)
        expect(team).to_contain_text("В работе · Фрезеровка · 12")
        expect(team).not_to_contain_text("Ожидает материал")
        expect(row(admin)).not_to_contain_text("Ожидает материал")
        assert not errors,errors
        print("PASS urgent order first, 0.5 g left, previous date gone, last receipt clears warning, technician started",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
