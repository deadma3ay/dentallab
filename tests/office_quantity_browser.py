"""UX-03. Only for the disposable --office-quantity peer."""
import re
import uuid


def fixture():
    from incoming_scans import fixture as incoming
    from journal_shift import toggle
    from smoke import ORIGIN
    assert ORIGIN=="https://dental.invalid"
    users,f=incoming()
    toggle(f["lab"],False)
    owner,admin,tech=[users[k] for k in ("email","administrator","technician")]
    for kind,name,sku in [("single","Коронка","CNT1"),("bridge","Мост","CNT2")]:
        item=owner.request("catalog-item",dict(name=name,sku=sku,price="4500",unit="шт.",journal_kind=kind))["id"]
        owner.request("production-template",dict(id=item,steps=[dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
        product,=admin.request("catalog",clinic=f["clinic"],active="1",q=sku)["rows"]
        line=dict(catalog_id=item,entry_revision=product["entry_revision"],catalog_price=product["price"],
            unit_mode=kind,quantity=3,teeth="11",shade="A2",partial_teeth=True)
        data=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],branch=f["branch"],priority="normal",source="digital",
            entry_units=True,title=name,due_on="2031-02-05",items=[line])
        admin.request("new-order",dict(data,accept_now=True,expected_total=1350000),expect=422)
        admin.request("new-order",dict(data,items=[dict(line,partial_teeth=False)]),expect=422)
        admin.request("new-order",dict(data,items=[dict(line,teeth="11 12 13 14")]),expect=422)
        key=str(uuid.uuid4())
        created=admin.request("new-order",data,key=key)
        assert created==admin.request("new-order",data,key=key)
        oid=created["id"]
        card=admin.request("order",id=oid)
        assert card["status"]=="new" and not card["planned_production"] and card["total"]==1350000
        assert [i["teeth"] for i in card["items"]]==(["11","",""] if kind=="single" else ["11"])
        inquiry=card["inquiry"]
        assert "accepted" not in card["next"]
        admin.request("status",dict(id=oid,status="accepted",inquiry_version=inquiry["version"]),expect=409)
        teeth=["12","13"] if kind=="single" else ["11 12 13"]
        assert len(teeth)==len(inquiry["missing"])
        values=[dict(item_id=row["item_id"],teeth=value) for row,value in zip(inquiry["missing"],teeth)]
        record=dict(id=oid,intake_version=inquiry["version"],answers=values,confirmed=True,source="Телефон")
        if kind=="bridge":
            assert inquiry["missing"][0]["known_teeth"]=="11"
            admin.request("order-clarification-record",dict(record,answers=[dict(values[0],teeth="11 12")]),expect=422)
        admin.request("order-clarification-record",record)
        updated=admin.request("order",id=oid)
        assert not updated["inquiry"]["missing"] and updated["total"]==1350000
        admin.request("status",dict(id=oid,status="accepted",inquiry_version=updated["inquiry"]["version"]))
        assert len(tech.request("production-queue",order=oid))==(3 if kind=="single" else 1)
    print("PASS UX-03 API incomplete requests, replay, clarification, blocked early acceptance, 3 crowns vs 1 bridge",flush=True)
    return users,{}


def run(pw,peer,folder):
    from isolated_browser_client import button,check,choose,expect,session
    _,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("administrator","orders/new")
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Смирнова")
        p.get_by_label("Срок",exact=True).fill("03022031")
        p.get_by_label("Работа из прайса",exact=True).fill("CNT1")
        p.get_by_role("option",name=re.compile("CNT1")).click()
        region=p.get_by_role("region",name="Приёмка наряда")
        row=p.get_by_role("region",name="Работа 1")
        count=row.get_by_label("Количество",exact=True)
        field=row.get_by_label("Зубы FDI",exact=True)
        choose(p,"Оттенок","A2")
        button(row,"11").click()
        button(row,"12").click()
        expect(count).to_have_value("2")
        expect(region).to_contain_text(re.compile(r"9\s*000,00"))
        field.fill("")
        count.fill("3")
        button(row,"11").click()
        expect(region).to_contain_text(re.compile(r"13\s*500,00"))
        expect(row).to_contain_text("Указан 1 зуб из 3")
        expect(button(region,"Принять наряд")).to_have_count(0)
        expect(button(region,"Сохранить заявку")).to_be_enabled()
        check(p,row,folder,"manual-count","office")
        p.reload()
        expect(count).to_have_value("3")
        expect(row).to_contain_text("Указан 1 зуб из 3")
        button(row,"Указать ещё 2").click()
        expect(field).to_be_focused()
        field.fill("11 12 13")
        expect(button(region,"Принять наряд")).to_be_enabled()
        expect(region).to_contain_text(re.compile(r"13\s*500,00"))
        count.fill("1")
        expect(button(region,"Сохранить заявку")).to_be_disabled()
        expect(button(region,"Отложить")).to_be_enabled()
        p.reload()
        expect(count).to_have_value("1")
        expect(button(region,"Сохранить заявку")).to_be_disabled()
        button(row,"Изменить количество на 3").click()
        field.fill("11")
        expect(count).to_have_value("1")
        count.fill("3")
        with p.expect_response(lambda r:"?action=order&" in r.url) as received:
            button(region,"Сохранить заявку").click()
        expect(p.locator(".page-heading")).to_contain_text("Новый")
        expect(button(p,"Принять наряд")).to_have_count(0)
        card=received.value.json()
        assert not errors and len(saved)==1 and saved[0][2]["id"]==card["id"] and card["total"]==1350000,(errors,saved)
        print("PASS UX-03 administrator, automatic count, manual 3, 1-to-3 mismatch, draft reload, 13500 request",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
