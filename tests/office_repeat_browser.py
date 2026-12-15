"""Repeat an ordinary order with a current tariff. Disposable --office-repeat only."""
import os
import re
import uuid


def fixture():
    from journal_shift import setup,toggle
    from smoke import Client,ORIGIN,owner_token
    from supply_roles import sign_in
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner,admin,tech=users.values()
    admin.request("office-repeat-preview",id=str(uuid.uuid4()),expect=403)
    toggle(f["lab"],False)
    clinic,doctor,crown=f["clinic"],f["doctors"][0],f["catalog"]
    old=owner.request("catalog-item",dict(name="Старая модель",unit="шт.",price="140",sku="MD-0",journal_kind="model"))["id"]
    bridge=owner.request("catalog-item",dict(name="Мост",unit="шт.",price="1500",sku="B-1",journal_kind="bridge",
                                           material="Керамика"))["id"]
    lines=[dict(catalog_id=crown,unit_mode="single",quantity=2,teeth="11 12",material="Диоксид циркония",shade="A2"),
           dict(name="Полировка",unit_mode="service",quantity=2,price="432.01"),
           dict(catalog_id=bridge,unit_mode="bridge",quantity=3,teeth="14 15 16",shade="A3"),
           dict(catalog_id=old,unit_mode="model",quantity=1)]
    source=owner.request("new-order",dict(clinic=clinic,doctor_id=doctor,branch=f["branch"],source="physical",
        title="Исходный заголовок",priority="urgent",due_on="2031-02-13",case_code="CLINIC-100",entry_units=True,items=lines))
    oid=source["id"]
    before=owner.request("order",id=oid)
    buyer=Client()
    buyer.register("Клиника",owner.request("invite",dict(id=clinic,clinic_doctor_id=doctor))["token"],f["password"])
    users["buyer"]=buyer
    foreign=Client()
    foreign.register("Другая лаборатория",owner_token(),f["password"])
    action="office-repeat"
    for who,status in [(tech,403),(buyer,403),(foreign,404)]:
        who.request(action+"-preview",id=oid,expect=status)
        who.request(action,dict(id=oid),expect=status)
    def preview(user=admin):
        return user.request(action+"-preview",id=oid)
    first=preview()
    a,b,c,d,e=[item["id"] for item in first["items"]]
    data=dict(id=oid,item_ids=[a],version=first["version"],parameters={a:[]},keep_doctor=True)
    owner.request("catalog-active",dict(id=old,active=False))
    admin.request(action,data,expect=409)
    second=preview()
    assert second["items"][-1]["reason"] and second["items"][3]["options"]==["shade","teeth"]
    assert not any(key in str(second) for key in ["CLINIC-100","Исходный заголовок",before["case_code"],"unit_price","price_snapshot","due_on"])
    data.update(version=second["version"])
    admin.request(action,dict(data,version=preview(owner)["version"]),expect=409)
    for ids,fields,code in [([a,a],{a:[]},422),([a],{a:["price"]},422),([a],{a:["shade","shade"]},422),
                            ([e],{e:[]},409),(["0"],{"0":[]},409),([d],{d:["material"]},422),([b],{a:[]},422)]:
        admin.request(action,dict(data,item_ids=ids,parameters=fields),expect=code)
    assert not admin.request("office-draft")["count"]
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=crown,price="4350"))
    owner.request("clinic-doctor-rate",dict(clinic=clinic,doctor_id=doctor,catalog_id=crown,price="4200",
                                           valid_from="2020-01-01",revision=0))
    key=str(uuid.uuid4())
    mixed=dict(data,item_ids=[d,c,b],parameters={d:["teeth"],c:[],b:["material"]},keep_doctor=False,
               case_code="OTHER",doctor_id=doctor,source="physical",price=1,clinic=str(uuid.uuid4()))
    record=admin.request(action,mixed,key=key)
    assert admin.request(action,mixed,key=key)==record
    owner.request("office-draft",draft=record["draft_id"],expect=404)
    result=admin.request("office-draft",draft=record["draft_id"])
    body=result["body"]
    assert set(body)=={"clinic","branch","source","priority","samples","rows"}
    assert body["clinic"]==clinic and body["branch"]==f["branch"] and body["source"]=="digital"
    assert body["priority"]=="normal" and body["samples"]=={"mode":"pending"} and result["scans"]==[]
    crown_row,manual,whole=body["rows"]
    assert crown_row["material"]=="Диоксид циркония" and "teeth" not in crown_row and "shade" not in crown_row
    assert crown_row["shown_price"]==435000 and crown_row["shown_revision"]==crown_row["catalog"]["entry_revision"]
    assert manual["name"]=="Полировка" and manual["price"]=="" and manual["basis"]=="service" and manual["count"]=="2"
    assert whole["teeth"]=="14 15 16" and whole["count"]=="3" and whole["catalog"]["material"]=="Керамика"
    together=dict(data,item_ids=[a,b],parameters={a:["teeth","shade"],b:["shade","teeth"]})
    for value,expected in [(together,1),(dict(together,parameters={a:["teeth","shade"],b:["teeth"]}),2),
                           (dict(together,parameters={a:["teeth"],b:[]}),2)]:
        draft=admin.request(action,value)
        rows=admin.request("office-draft",draft=draft["draft_id"])["body"]["rows"]
        assert len(rows)==expected
        if expected==1:
            assert rows[0]["teeth"]=="11 12" and rows[0]["count"]=="2" and rows[0]["shown_price"]==420000
        admin.request("office-draft-clear",draft)
    print("PASS identical crowns in one line only with matching selected fields and distinct explicit teeth",flush=True)
    assert admin.request("office-draft")["count"]==1 and admin.request("orders")["count"]==1
    assert owner.request("order",id=oid)["items"]==before["items"]
    print("PASS ordinary access, stale review, archive, tampering, private draft, idempotency, fresh contract, no copied price or history",flush=True)
    from journal_repeat import seed
    journal=setup()
    _,_,_,issued=seed(journal)
    users["journal_admin"]=sign_in(journal["administrator"],journal["password"])
    return users,dict(source=oid,old_code=before["case_code"],previous=record["draft_id"],journal=issued["id"])


def run(pw,peer,folder):
    from draft_tabs_browser import draft_tab
    from isolated_browser_client import button,check,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    path="orders/"+f["source"]
    p=visit("administrator",path)
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    panel=p.get_by_role("dialog",name=re.compile("Повторить состав"))
    field=lambda name:p.get_by_label(name,exact=True)
    tick=lambda name:panel.get_by_role("checkbox",name=re.compile(name))
    try:
        trigger=button(p,"Повторить состав")
        trigger.click()
        expect(button(panel,"Создать черновик · 0")).to_be_disabled()
        expect(tick("Старая модель")).to_be_disabled()
        expect(tick("Врач · Смирнова")).to_be_checked()
        button(panel,"Выбрать все").click()
        expect(button(panel,"Создать черновик · 4")).to_be_enabled()
        tick("Перенести материалы").check()
        expect(tick("Оттенок · A2").last).to_be_checked()
        expect(tick("Зубы · 12")).not_to_be_checked()
        tick("Перенести материалы").uncheck()
        expect(tick("Оттенок · A2").first).not_to_be_checked()
        button(panel,"Снять выбор").click()
        tick("Коронка.*11").check()
        tick("Оттенок · A2").check()
        tick("Зубы · 11").check()
        tick("Материал · Диоксид").check()
        p.keyboard.press("Escape")
        trigger.click()
        expect(tick("Зубы · 11")).to_be_checked()
        check(p,panel,folder,"select","repeat-office")
        p.set_viewport_size(dict(width=390,height=844))
        button(panel,"Создать черновик · 1").click()
        p.wait_for_url("**/#/orders/new?draft=*")
        assert f["previous"] not in p.url and not saved
        expect(field("Срок")).to_have_value("")
        expect(field("Название заказа")).to_have_value("")
        expect(field("Зубы FDI")).to_have_count(1)
        expect(field("Зубы FDI")).to_have_value("11")
        expect(field("Оттенок")).to_have_value("A2")
        expect(field("Материал")).to_have_value("Диоксид циркония")
        field("Материал").click(position={"x":12,"y":14})
        field("Материал").press_sequentially("диокс",delay=90)
        suggestion=p.get_by_role("option",name="Диоксид циркония",exact=True)
        expect(suggestion).to_be_in_viewport()
        suggestion.click()
        expect(field("Материал")).to_have_value("Диоксид циркония")
        print("PASS диокс in the repeated work on a phone viewport, tap field, type and pick suggestion",flush=True)
        expect(field("Цена за ед., ₽")).to_have_value("4200.00")
        expect(p.get_by_text("Тариф врача",exact=False).first).to_be_visible()
        field("Срок").fill("25032031")
        accept=button(p,"Принять наряд")
        expect(accept).to_be_enabled()
        p.reload()
        expect(field("Срок")).to_have_value("25.03.2031")
        expect(accept).to_be_enabled()
        p.set_viewport_size(dict(width=1366,height=850))
        field("Зубы FDI").evaluate("el=>el.scrollIntoView({block:'center'})")
        p.screenshot(path=folder/"Dental-repeat-office-form.png",animations="disabled")
        accept.click()
        p.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
        expect(p.locator("body")).to_contain_text(re.compile("DL-[A-F0-9]{12}"))
        tag=re.search(r"DL-[A-F0-9]{12}",p.locator("body").inner_text()).group(0)
        for value in (f["old_code"],"Исходный заголовок","CLINIC-100","Полировка","Старая модель"):
            expect(p.locator("body")).not_to_contain_text(value)
        assert len(saved)==1 and saved[0][2]["id"]!=f["source"] and saved[0][2]["total"]==420000,saved
        expect(trigger).to_be_visible()
        p.goto(p.url.split("#")[0]+"#/orders")
        draft_tab(p,1)
        print("PASS mobile selection, no duplicate, draft reloaded, doctor rate, accepted with fresh code, other draft preserved",flush=True)
        p.evaluate("()=>{window.print=()=>{window.printed=true}}")
        repeated=p.locator("tbody tr").filter(has=p.locator('[data-order-link="'+saved[0][2]["id"]+'"]'))
        expect(repeated.get_by_role("button",name=re.compile("Напечатать наряд"))).to_have_count(0)
        button(repeated,"Действия заказа № 2").click()
        p.get_by_role("menuitem",name="Напечатать наряд",exact=True).click()
        p.wait_for_function("()=>window.printed")
        p.emulate_media(media="print")
        paper=p.locator("body > .single-paper")
        expect(paper.locator("td.font-bold")).to_have_text(["11"])
        photo=paper.locator("svg").filter(has_text="Бирка "+tag).screenshot(animations="disabled")
        p.emulate_media(media="screen")
        p.evaluate("window.dispatchEvent(new Event('afterprint'))")
        tech=visit("technician","production")
        tech.set_viewport_size(dict(width=390,height=844))
        button(tech,"Сканировать").click()
        tech.get_by_label("Фото бирки").set_input_files(dict(name="order.png",mimeType="image/png",buffer=photo))
        expect(tech.get_by_label("Код бирки или номер наряда")).to_have_value(tag)
        table=tech.get_by_role("table",name="Производственные задания")
        expect(table.locator("tbody tr")).to_have_count(1)
        expect(table.locator('td[data-label="Зубы"]')).to_have_text("11")
        expect(table.locator('td[data-label="Оттенок"]')).to_have_text("A2")
        expect(table).to_contain_text(tag)
        expect(table).not_to_contain_text("₽")
        tech.screenshot(path=folder/"Dental-repeat-office-scan.png",animations="disabled",full_page=True)
        print("PASS QR read from the repeated working copy, only the assigned task, no prices",flush=True)
        buyer=visit("buyer",path)
        expect(buyer.get_by_role("table",name="Позиции заказа")).to_be_visible()
        expect(button(buyer,"Повторить состав")).to_have_count(0)
        print("PASS clinic card has no laboratory action",flush=True)
        p=visit("journal_admin","journal/"+f["journal"])
        button(p,"Повторить состав").click()
        panel=p.get_by_role("dialog",name=re.compile("Повторить состав"))
        button(panel,"Выбрать все").click()
        tick("Оттенок · A2").first.check()
        tick("Материал · Керамика").first.check()
        button(panel,"В новый наряд · 2").click()
        p.wait_for_url("**/#/journal/new?draft=*")
        expect(p.locator("body")).to_contain_text(re.compile(r"10\s*400"))
        expect(button(p,"Сохранить заявку")).to_be_disabled()
        expect(button(p,"Принять наряд")).to_have_count(0)
        expect(p.get_by_text(re.compile("Уточните у врача оттенок"))).to_be_visible()
        expect(field("Срок")).to_have_value("")
        assert len(saved)==1 and not errors,(saved,errors)
        print("PASS journal repeat retains both ordered units, latest contract, empty due date and private draft",flush=True)
    except Exception:
        p.screenshot(path=folder/"Dental-repeat-office-failure.png")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
