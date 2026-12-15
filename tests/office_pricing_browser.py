"""Verify ordinary entry without enabling the journal. Disposable PostgreSQL only."""
import json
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
    line=entry("RX-V")
    v,=admin.request("catalog",clinic=clinic,doctor_id=first,reprice=veneer)["rows"]
    scope=[v["decision_version"]+":single:1:"+t+":"+str(i+1) for i,t in enumerate(["11","12"])]
    note_private="Для учебной смены"
    discount=dict(direction="discount",percent="12,5",reason=note_private,revision=1,scope=scope)
    request=form([line],adjustment=discount,expected_total=17509,expected_changes=[-1251,-1250])
    admin.request("new-order",request,expect=403)
    doctor.request("new-order",request,expect=403)
    grant=dict(id=admin.session()["id"],limit="15",revision=0)
    admin.request("staff-discount-access",grant,expect=403)
    owner.request("staff-discount-access",grant)
    owner.request("staff-receipt-access",dict(id=grant["id"],revision=0,enabled=True),expect=409)
    for fields,code in [(dict(percent="15.01"),403),(dict(percent="9"),403),(dict(direction="markup"),403),
                        (dict(reason="123"),422),(dict(revision=0),409),(dict(scope=scope[::-1]),409)]:
        admin.request("new-order",dict(request,adjustment=dict(discount,**fields)),expect=code)
    for change in [dict(doctor_id=second),dict(expected_total=18009),dict(expected_changes=None),
                   dict(expected_changes=[-1250,-1251]),dict(items=[dict(line,teeth="21 22")])]:
        admin.request("new-order",dict(request,**change),expect=409)
    owner.request("new-order",dict(request,adjustment=dict(discount,percent="100")),expect=422)
    row=dict(key=str(uuid.uuid4()),catalog_id=veneer,teeth="11 12",shown_price=v["price"],shown_revision=v["entry_revision"])
    body=dict(clinic=clinic,doctor_id=first,source="digital",priority="normal",rows=[row],adjustment=discount,samples=dict(mode="pending"))
    saved=admin.request("office-draft-save",dict(body=body))
    admin.request("office-draft-save",dict(draft_id=saved["draft_id"],revision=saved["revision"],
        body={k:v for k,v in body.items() if k!="adjustment"}),expect=409)
    locked=dict(request,draft_id=saved["draft_id"],draft_revision=saved["revision"],accept_now=True)
    admin.request("new-order",dict(locked,adjustment=dict(discount,reason="Подмена")),expect=409)
    admin.request("new-order",{k:v for k,v in locked.items() if k!="adjustment"},expect=409)
    owner.request("office-draft",draft=locked["draft_id"],expect=404)
    key=str(uuid.uuid4())
    pair=admin.request("new-order",locked,key=key)
    assert admin.request("new-order",locked,key=key)==pair
    oid=pair["id"]
    card=owner.request("order",id=oid)
    assert card["total"]==17509 and [i["price_adjustment"] for i in card["items"]]==[-1251,-1250]
    audit,=card["office_adjustments"]
    assert (audit["bp"],audit["clinic_bp"],audit["reason"])==(-1250,-1000,note_private)
    for who in [doctor,admin]:
        assert note_private not in json.dumps(who.request("order",id=oid),ensure_ascii=False)
    owner.request("production-source",dict(order_id=oid,reference="QA-ORDINARY-RULE"))
    for task in card["tasks"]:
        tech.request("production-finish",dict(id=task["id"],order_id=oid,minutes=9))
    owner.request("production-quality",dict(order_id=oid,checked=True))
    preview=owner.request("document-preview",id=oid,kind="invoice")
    bill=owner.request("issue",dict(id=oid,kind="invoice",preview_hash=preview["preview_hash"]))["id"]
    doc=owner.request("document",id=bill)
    assert int(doc["total"])==17509 and note_private not in json.dumps(doc,ensure_ascii=False)
    assert [int(r["price_adjustment"]) for r in doc["snapshot"]["items"]]==[-1251,-1250]
    owner.request("staff-discount-access",dict(grant,revision=1,limit=0))
    admin.request("new-order",request,expect=403)
    owner.request("staff-discount-access",dict(grant,revision=2))
    admin.request("new-order",request,expect=409)
    print("PASS grant, revoked and stale limits, separate payment right, clinic blocked, draft proof, doctor, tooth, split, replay, invoice 175.09 and private reason",flush=True)
    plus=dict(discount,direction="markup",percent="5",revision=None)
    mixed=[line,dict(entry("RX-C"),teeth="13 14"),manual]
    markup=owner.request("new-order",form(mixed,adjustment=plus,expected_total=21011+860000+1200,
        expected_changes=[501,500,0,0,0]))
    mid=markup["id"]
    pending=owner.request("order",id=mid)
    assert pending["total"]==882211
    owner.request("order-price-override",dict(id=mid,prices=["100.05","100.05","4300","4300","13"],
        price_version=pending["price_version"],reason="Замена услуги"))
    revised=owner.request("order",id=mid)
    assert revised["total"]==882311 and [v["price_adjustment"] for v in revised["items"]]==[501,500,0,0,0]
    full=owner.request("new-order",dict(request,adjustment=dict(plus,direction="none"),expected_total=20010,expected_changes=[0,0]))
    assert owner.request("order",id=full["id"])["total"]==20010
    one_time=[dict(target="single:12",version=v["decision_version"],price="72.50",reason="Свой тариф")]
    custom=owner.request("new-order",form([dict(line,one_time=one_time)],adjustment=dict(plus,scope=scope[:1]),
        expected_total=17755,expected_changes=[500,0]))
    assert owner.request("order",id=custom["id"])["total"]==17755 and owner.request("order",id=oid)["total"]==17509
    owner.request("clinic-doctor-rate",dict(rate,revision=3))
    own=owner.request("new-order",form([line,dict(entry("RX-C"),teeth="13 14")],adjustment=plus,
        expected_total=861011,expected_changes=[501,500,0,0]))
    assert owner.request("order",id=own["id"])["total"]==861011
    owner.request("clinic-doctor-rate",dict(rate,revision=4,valid_to="2021-01-01"))
    bridge=owner.request("catalog-item",dict(name="Мост тест",sku="RX-B",price="100.05",unit="зв.",
        journal_kind="bridge",material="Керамика"))["id"]
    b,=owner.request("catalog",clinic=clinic,doctor_id=first,reprice=bridge)["rows"]
    work=dict(catalog_id=b["id"],entry_revision=b["entry_revision"],catalog_price=b["price"],
        unit_mode="bridge",quantity=3,teeth="14 15 16",shade="A2")
    # 5% of 500.25 = 25.0125. The single extra kopeck goes to the bridge.
    multi=dict(plus,scope=scope+[b["decision_version"]+":bridge:3:14,15,16:3"])
    result=owner.request("new-order",form([line,work],adjustment=multi,
        expected_total=52526,expected_changes=[500,500,1501]))
    card=owner.request("order",id=result["id"])
    assert [i["price_adjustment"] for i in card["items"]]==[500,500,1501]
    assert [i["applied_bp"] for i in card["items"]]==[500]*3
    print("PASS two catalogue rows, two units and a 3-link bridge, 525.26, largest fractional share, one rule",flush=True)
    print("PASS 5% rounds once, preserved on repricing another item, doctor, manual, one-time excluded, full list price option",flush=True)
    return users,dict(clinic=clinic,note=note)


def run(pw,peer,folder):
    from isolated_browser_client import button,check,choose,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","clinics/"+f["clinic"]+"?mode=pricing")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    try:
        choose(p,"Цены для","Ким")
        row=p.get_by_role("row").filter(has_text="RX-C")
        button(row,"Действия RX-C").click()
        p.get_by_role("menuitem",name="Цена врача",exact=True).click()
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
        expect(button(p,"Изменить скидку")).to_have_count(0)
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
        def standard(role):
            page=visit(role,"orders/new")
            choose(page,"Клиника","Белая линия")
            choose(page,"Филиал","Центральный · Тестовая, 1")
            choose(page,"Врач","Ким")
            button(page,"Вставить задание врача").click()
            page.get_by_label("Текст задания врача",exact=True).fill(f["note"].replace("RX-C","RX-V"))
            button(page,"Заполнить наряд").click()
            expect(page.get_by_role("region",name="Приёмка наряда")).to_contain_text("180,09")
            return page
        p=standard("administrator")
        total=p.get_by_role("region",name="Приёмка наряда")
        button(p,"Изменить скидку").click()
        dialog=p.get_by_role("dialog",name="Цена только для этого наряда")
        expect(dialog).to_contain_text("Ваш лимит 15%")
        expect(dialog.get_by_role("combobox")).to_have_count(0)
        confirm=button(dialog,"Применить к наряду")
        discount=dialog.get_by_label("Скидка, %",exact=True)
        discount.fill("16")
        dialog.get_by_label("Причина изменения").fill("Согласие руководителя")
        expect(confirm).to_be_disabled()
        discount.fill("12,5")
        expect(dialog).to_contain_text("175,09")
        expect(dialog).to_contain_text("25,01")
        check(p,dialog,folder,"discount","rule")
        confirm.click()
        expect(total).to_contain_text("175,09")
        expect(button(p,"Отложить")).to_be_enabled()
        p.reload()
        expect(total).to_contain_text("175,09")
        choose(p,"Врач","Смирнова")
        expect(total).to_contain_text("Проверьте сумму")
        expect(button(p,"Сохранить заявку")).to_be_disabled()
        button(p,"Проверить и изменить").click()
        expect(dialog.get_by_label("Причина изменения")).to_have_value("Согласие руководителя")
        confirm.click()
        expect(total).to_contain_text("175,09")
        expect(button(p,"Принять наряд")).to_be_enabled()
        check(p,total,folder,"total","rule")
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        assert saved[-1][2]["total"]==17509
        owner=visit("email","orders/"+saved[-1][2]["id"])
        owner.get_by_role("tab",name="История").click()
        audit=owner.get_by_role("region",name="Условия при оформлении")
        expect(audit).to_contain_text("Скидка 10% → Скидка 12,5%")
        expect(audit).to_contain_text("Согласие руководителя")
        check(owner,audit,folder,"history","rule")
        print("PASS administrator range, draft, same-price doctor recheck, 175.09 accepted, reason on owner history only",flush=True)
        p=standard("email")
        total=p.get_by_role("region",name="Приёмка наряда")
        button(p,"Скидка или надбавка").click()
        dialog=p.get_by_role("dialog",name="Цена только для этого наряда")
        choose(p,"Изменение цены","Надбавка")
        dialog.get_by_label("Надбавка, %").fill("5")
        confirm=button(dialog,"Применить к наряду")
        expect(confirm).to_be_disabled()
        dialog.get_by_label("Причина изменения").fill("Срочный наряд")
        check(p,dialog,folder,"markup","rule")
        confirm.click()
        expect(total).to_contain_text("210,11")
        button(p,"Вернуть по прайсу").click()
        expect(total).to_contain_text("180,09")
        button(p,"Скидка или надбавка").click()
        choose(p,"Изменение цены","Без корректировки")
        dialog.get_by_label("Причина изменения").fill("Обычная стоимость")
        confirm.click()
        expect(total).to_contain_text("200,10")
        button(p,"Сохранить заявку").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        assert len(saved)==4 and not errors,(saved,errors)
        expect(p.get_by_text("200,10 ₽",exact=True).first).to_be_visible()
        print("PASS owner markup 210.11, revert to clinic 180.09, waive discount 200.10, 6 viewport sizes",flush=True)
    except Exception:
        print("page errors",errors,flush=True)
        p.screenshot(path=folder/"Dental-price-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
