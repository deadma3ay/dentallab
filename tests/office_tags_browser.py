"""Use the actual QR on a printed label. Only disposable local records."""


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
    sku=owner.request("catalog-item",dict(name="Коронка",sku="CAST-LABEL",unit="шт.",price="4500",
        journal_kind="single",material="Керамика"))["id"]
    owner.request("production-template",dict(id=sku,steps=[
        dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
    work,=admin.request("catalog",clinic=clinic,active="1",q="CAST-LABEL")["rows"]
    form=dict(clinic=clinic,branch=branch,doctor_id=f["doctors"][0],title=work["name"],
        entry_units=True,source="physical",priority="normal",due_on="2031-02-01",accept_now=True,
        expected_total=900000,items=[dict(catalog_id=sku,quantity=2,unit_mode="single",teeth="11 12",
            shade="A2",entry_revision=work["entry_revision"],catalog_price=work["price"])])
    here=dict(mode="here",received_from="Регистратура",positions=[[0],[1]],shipment_count=2,
              shipment_contents=["Пометка о первом","Пометка о втором"])
    order=admin.request("new-order",dict(form,office_samples=here))["id"]
    rows=admin.request("order",id=order)["office_samples"]["samples"]
    assert len(rows)==2
    admin.request("order-sample-review",dict(id=order,shipment_id=rows[0]["id"],decision="approved",checked=True))
    card=admin.request("order",id=order)
    assert card["label_code"]==card["case_code"]
    tags=[i["item_tag"] for i in card["items"]]
    places=["DLP-"+r["id"].replace("-","").upper() for r in rows]
    doctor=Client()
    doctor.register("Смирнова",owner.request("invite",dict(id=clinic,clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    external=doctor.request("order",id=order)
    assert "label_code" not in external and all("item_tag" not in i for i in external["items"])
    for pos in range(2):
        assert [r["id"] for r in admin.request("orders",q=places[pos])["rows"]]==[order]
        assert not doctor.request("orders",q=places[pos])["rows"]
        task,=tech.request("production-queue",tag=places[pos])
        assert task["item_tag"]==tags[pos] and task["source_ready"]==(pos==0)
    return users,dict(order=order,number=card["number"],code=card["label_code"],tags=tags,places=places,visit=rows[0]["request_id"])


def run(pw,peer,folder):
    from isolated_browser_client import button,check_dialog_actions,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("administrator","orders/"+f["order"])
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        p.set_viewport_size(dict(width=390,height=700))
        button(p,"Бирки").click()
        dialog=p.get_by_role("dialog",name="Печать бирок")
        boxes=dialog.get_by_role("checkbox")
        expect(boxes).to_have_count(5)
        for width in (1366,390):
            p.set_viewport_size(dict(width=width,height=700))
            dialog.screenshot(path=folder/f"Dental-tags-{width}.png",animations="disabled")
            expect(button(dialog,"Печать · 5")).to_be_in_viewport(ratio=.99)
            check_dialog_actions(dialog)
        print("PASS left aligned label actions at 1366 and 390",flush=True)
        expect(dialog).not_to_contain_text("Пометка")
        expect(dialog).not_to_contain_text("₽")
        expect(button(dialog,"Печать · 5")).to_be_in_viewport(ratio=.95)
        assert dialog.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
        button(dialog,"Снять все отметки").click()
        expect(button(dialog,"Печать · 0")).to_be_disabled()
        choice=dialog.get_by_role("checkbox",name="Коронка · 11 · A2")
        choice.click()
        expect(choice).to_be_checked()
        p.screenshot(path=folder/"Dental-office-tags.png",animations="disabled")
        code=f["tags"][0]
        p.evaluate("window.print=()=>window.printed=true")
        button(dialog,"Печать · 1").click()
        assert p.evaluate("window.printed")
        p.emulate_media(media="print")
        printed=p.locator("body > .tag-page .tag-sheet")
        expect(printed).to_have_count(1)
        expect(printed).to_be_visible()
        expect(printed).to_contain_text(code)
        photo=printed.locator("svg").screenshot(animations="disabled")
        printed.screenshot(path=folder/"Dental-office-item.png",animations="disabled")
        p.emulate_media(media="screen")
        button(dialog,"Закрыть").click()
        button(p,"Бирки").click()
        expect(button(dialog,"Печать · 5")).to_be_enabled()
        for value in [f["code"],*f["tags"],*f["places"]]:
            expect(dialog.get_by_text(value,exact=True)).to_have_count(1)
        p.context.close()
        print("PASS 2 crowns, 2 separate boxes, whole order, single selected QR in print, same codes on reprint",flush=True)
        p=visit("administrator","orders")
        p.set_viewport_size(dict(width=390,height=810))
        button(p,"Найти наряд по бирке").click()
        button(p,"Ввести номер вручную").click()
        search=p.get_by_label("Поиск заказов",exact=True)
        expect(search).to_be_focused()
        button(p,"Найти наряд по бирке").click()
        p.get_by_label("Фото бирки").set_input_files(dict(name="printed.png",mimeType="image/png",buffer=photo))
        expect(search).to_have_value(code)
        row=p.locator('[data-order-link="'+f["order"]+'"]')
        expect(row.first).to_be_visible()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        p.context.close()
        print("PASS administrator search by printed item tag and manual fallback",flush=True)
        p=visit("email","logistics/"+f["visit"])
        button(p,"Бирки").click()
        expect(p.get_by_role("dialog").get_by_text(f["places"][0],exact=True)).to_be_visible()
        p.context.close()
        p=visit("technician","production")
        p.set_viewport_size(dict(width=390,height=800))
        writes=[]
        p.on("request",lambda req:writes.append(req.post_data_json) if "action=production-" in req.url and req.method=="POST" else None)
        field=p.get_by_label("Код бирки или номер наряда",exact=True)
        table=p.get_by_role("table",name="Производственные задания")
        rows=table.locator("tbody tr")
        expect(rows).to_have_count(2)
        field.fill(f["places"][1])
        expect(rows).to_have_count(1)
        expect(table).to_contain_text(f["tags"][1])
        expect(button(table,"Взять")).to_have_count(0)
        button(p,"Сканировать").click()
        p.get_by_label("Фото бирки").set_input_files(dict(name="printed.png",mimeType="image/png",buffer=photo))
        expect(field).to_have_value(code)
        expect(rows).to_have_count(1)
        expect(table).to_contain_text(code)
        expect(table).not_to_contain_text(f["tags"][1])
        expect(table).not_to_contain_text("₽")
        expect(button(table,"Взять")).to_be_visible()
        expect(table.get_by_label("Факт, мин.")).to_have_count(0)
        assert not writes
        p.screenshot(path=folder/"Dental-office-tag-scan.png",animations="disabled",full_page=True)
        button(table,"Взять").click()
        expect(button(table,"Готово")).to_be_visible()
        assert len(writes)==1 and writes[0]["tag"]==code and writes[0]["start_version"]
        p.reload()
        expect(button(table,"Готово")).to_be_visible()
        field.fill(f["places"][0])
        field.press("Enter")
        expect(rows).to_have_count(1)
        expect(table).to_contain_text(code)
        expect(table).to_contain_text("Время по таймеру")
        button(table,"Готово").click()
        expect(table).to_have_count(0)
        expect(p.get_by_text("Для вас нет открытых заданий по этой бирке или номеру")).to_be_visible()
        assert len(writes)==2 and "minutes" not in writes[-1]
        field.fill(str(f["number"]))
        field.press("Enter")
        expect(rows).to_have_count(1)
        expect(table).to_contain_text(f["tags"][1])
        expect(button(table,"Взять")).to_have_count(0)
        assert not saved and not errors,(saved,errors)
        print("PASS printed QR opens only tooth 11, Take and Done with real timer, 12 waits for sample review",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
