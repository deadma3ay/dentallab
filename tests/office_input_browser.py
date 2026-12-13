"""Doctor-first search and private assignment preview in the ordinary order form."""
import re
import uuid


def fixture():
    from incoming_scans import fixture as incoming
    from journal_shift import toggle
    from smoke import ORIGIN
    assert ORIGIN=="https://dental.invalid"
    users,f=incoming()
    admin,owner,tech=[users[k] for k in ("administrator","email","technician")]
    search,preview="office-doctor-search","office-assignment"
    admin.request(search,dict(q="Ким"),expect=403)
    toggle(f["lab"],False)
    clinic=owner.request("clinic",dict(name="Апрель"))["id"]
    branch=owner.request("clinic-branch",dict(clinic=clinic,name="Основной",address="Переулок, 2"))["id"]
    doctor=owner.request("clinic-doctor",dict(clinic=clinic,name="Смирнова"))["id"]
    item=owner.request("catalog-item",dict(name="Коронка из циркония",sku="TWO",unit="шт.",price="4500",
        material="Диоксид циркония",journal_kind="single"))["id"]
    owner.request("production-template",dict(id=item,steps=[dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=item,price="4300"))
    for sku in ("V-1","V-2"):
        owner.request("catalog-item",dict(name="Винир",sku=sku,unit="шт.",price="1300",journal_kind="single"))
    assignment="Артикул: TWO\nЗубы: 11, 12\nОттенок: а2\nСрок: 05.02.2031"
    proposal=dict(clinic=clinic,assignment=assignment)
    tech.request(search,dict(q="Ким"),expect=403)
    tech.request(preview,proposal,expect=403)
    admin.request(preview,dict(proposal,clinic=str(uuid.uuid4())),expect=404)
    admin.request(preview,dict(proposal,assignment="С"*4001),expect=422)
    found=admin.request(search,dict(q="сМИр"))
    assert {d["id"] for d in found}=={doctor,f["doctors"][0]}
    assert not admin.request(search,dict(q="нет такого имени"))
    for c,price in [(clinic,430000),(f["clinic"],450000)]:
        result=admin.request(preview,dict(clinic=c,assignment=assignment+"\nЦена: 1"))
        work,=result["works"]
        assert result["due"]=="2031-02-05" and result["warnings"]
        assert work["item"]["price"]==price and work["teeth"]==["11","12"] and work["shade"]=="A2"
        assert work["item"]["template_steps"]==1 and "production_template" not in work["item"]
    double=admin.request(preview,dict(proposal,assignment="Работа: Винир\nЗубы: 11–14\nОттенок: A1\nОттенок: B2"))
    assert double["warnings"] and not double["works"][0]["item"] and not double["works"][0]["teeth"]
    assert "shade" not in double["works"][0]
    pair=admin.request(preview,dict(proposal,assignment="Артикул: V-1\nЗубы: 11\nАртикул: TWO\nЗубы: 12"))
    assert [w["item"]["sku"] for w in pair["works"]]==["V-1","TWO"]
    assert not admin.request("orders")["count"] and not admin.request("office-draft")["count"]
    print("PASS ordinary doctor search, two clinics, two tariffs, permissions, ambiguous names, FDI range, conflicting shade, multi-line preview, no writes",flush=True)
    ask,=admin.request("catalog",clinic=clinic,q="ZR-CROWN")["rows"]
    assert ask["journal_kind"]=="ask"
    line=dict(catalog_id=ask["id"],catalog_price=ask["price"],entry_revision=ask["entry_revision"],
        quantity=2,unit_mode="single",teeth="11 12",shade="A2")
    form=dict(clinic=clinic,branch=branch,doctor_id=doctor,priority="normal",source="digital",entry_units=True,accept_now=True,
        title="Проверка расчёта",due_on="2031-02-05",expected_total=900000)
    for fields in [dict(unit_mode="ask"),dict(unit_mode="service"),dict(quantity=1),dict(unit_mode="model"),dict(shade="")]:
        admin.request("new-order",dict(form,items=[dict(line,**fields)]),expect=422)
    for mode,count in [("single",2),("bridge",1)]:
        order=admin.request("new-order",dict(form,items=[dict(line,unit_mode=mode)]))
        card=owner.request("order",id=order["id"])
        assert card["total"]==900000 and len(card["items"])==count and len(card["tasks"])==count
        assert all(r["construction"]==mode for r in card["items"])
    model=dict(line,unit_mode="model",teeth="",quantity=1,shade="")
    order=admin.request("new-order",dict(form,items=[model],expected_total=450000))
    assert owner.request("order",id=order["id"])["items"][0]["construction"]=="model"
    held=admin.request("new-order",dict(form,accept_now=False,items=[dict(line,shade="")]))
    card=owner.request("order",id=held["id"])
    assert len(card["items"])==2 and all(r["construction"]=="single" for r in card["items"])
    assert len(card["inquiry"]["missing"])==2 and all(r["fields"]==["shade"] for r in card["inquiry"]["missing"])
    print("PASS undecided catalog item requires explicit construction, separate units or one bridge, one model, held order retains required shade",flush=True)
    return users,dict(assignment=assignment)


def run(pw,peer,folder):
    from isolated_browser_client import button,check,choose,expect,session
    from scan_replacement_browser import mesh
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","orders/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    def field(name):
        return p.get_by_label(name,exact=True)
    try:
        clinic=field("Клиника")
        clinic.click(position=dict(x=16,y=16))
        clinic.press_sequentially("смир",delay=75)
        expect(p.get_by_role("option")).to_have_count(2)
        p.screenshot(path=folder/"Dental-office-doctors.png",animations="disabled")
        clinic.press("Enter")
        expect(field("Врач")).to_have_count(0)
        expect(clinic).to_have_value("смир")
        p.get_by_role("option",name="Смирнова · Апрель").click()
        expect(clinic).to_have_value("Апрель")
        expect(field("Врач")).to_have_value("Смирнова")
        expect(field("Филиал")).to_have_value("Основной · Переулок, 2")
        button(p,"Вставить задание врача").click()
        note=field("Текст задания врача")
        region=p.get_by_role("region",name="Задание врача")
        apply=button(p,"Заполнить наряд")
        note.fill("Работа: Винир\nЗубы: 11, 12\nОттенок: A2")
        expect(region).to_contain_text("несколько совпадений")
        expect(apply).to_have_count(0)
        field("Уточнить работу № 1").fill("V-2")
        p.get_by_role("option",name=re.compile("V-2")).click()
        expect(apply).to_be_visible()
        note.fill(f["assignment"]+"\nМатериал: Титан")
        expect(region).to_contain_text("В задании «Титан»")
        expect(apply).to_have_count(0)
        note.fill(f["assignment"])
        expect(region).to_contain_text(re.compile(r"8\s*600,00"))
        expect(field("Срок")).to_have_value("")
        assert not saved
        check(p,region,folder,"assignment","office")
        apply.click()
        expect(apply).to_have_count(0)
        expect(field("Срок")).to_have_value("05.02.2031")
        expect(field("Оттенок")).to_have_value("A2")
        expect(field("Материал")).to_have_value("Диоксид циркония")
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(field("Количество")).to_have_value("2")
        expect(field("Цена за ед., ₽")).to_have_value("4300.00")
        p.locator("input[type=file]").set_input_files(dict(name="scan.stl",mimeType="application/octet-stream",buffer=mesh))
        expect(p.locator("body")).to_contain_text("Сканов в черновике · 1 из 1")
        accept=button(p,"Принять наряд")
        expect(accept).to_be_enabled()
        p.reload()
        expect(note).to_have_value(f["assignment"])
        expect(button(p,"Убрать scan.stl")).to_be_visible()
        expect(accept).to_be_enabled()
        expect(field("Врач")).to_have_value("Смирнова")
        clinic.fill("ким")
        expect(p.get_by_role("option",name="Ким · Белая линия")).to_be_visible()
        clinic.press("Enter")
        expect(p.get_by_role("dialog")).to_contain_text("Текст задания будет удалён")
        button(p.get_by_role("dialog"),"Отмена").click()
        expect(clinic).to_have_value("Апрель")
        expect(note).to_have_value(f["assignment"])
        accept.click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(p.get_by_role("table",name="Позиции заказа").locator("tbody tr")).to_have_count(2)
        assert len(saved)==1 and saved[0][2]["total"]==860000 and saved[0][2]["scan_count"]==1
        print("PASS choose homonym and branch, ambiguous SKU, refused material conflict, 2 crowns at 4300, reload with private assignment and scan, cancel clinic switch, single acceptance",flush=True)
        p=visit("administrator","orders/new")
        clinic=field("Клиника")
        clinic.fill("смир")
        expect(p.get_by_role("option")).to_have_count(2)
        clinic.fill("ким")
        expect(p.get_by_role("option",name="Ким · Белая линия")).to_be_visible()
        clinic.press("Enter")
        expect(field("Врач")).to_have_value("Ким")
        expect(field("Филиал")).to_have_value("")
        choose(p,"Филиал","Западный · Тестовая, 2")
        field("Срок").fill("03022031")
        button(p,"Вставить задание врача").click()
        note=field("Текст задания врача")
        note.fill(f["assignment"])
        expect(p.locator("body")).to_contain_text("Оставим выбранный вами срок")
        expect(p.locator("body")).to_contain_text(re.compile(r"9\s*000,00"))
        button(p,"Заполнить наряд").click()
        expect(field("Срок")).to_have_value("03.02.2031")
        expect(button(p,"Отложить")).to_be_enabled()
        clinic.fill("смир")
        p.get_by_role("option",name="Смирнова · Апрель").click()
        button(p,"Очистить форму").click()
        expect(field("Врач")).to_have_value("Смирнова")
        expect(field("Срок")).to_have_value("")
        expect(field("Зубы FDI")).to_have_count(0)
        expect(button(p,"Отложить")).to_be_enabled()
        p.reload()
        button(p,"Вставить задание врача").click()
        expect(field("Текст задания врача")).to_have_value("")
        assert not errors and len(saved)==1,(errors,saved)
        print("PASS Enter on unique doctor, distinct branches, preserve manually entered date, clear private assignment and items on clinic change",flush=True)
        field("Срок").fill("03022031")
        field("Текст задания врача").fill("Артикул: ZR-CROWN\nЗубы: 11, 12\nОттенок: A2")
        button(p,"Заполнить наряд").click()
        expect(button(p,"Сохранить заявку")).to_be_disabled()
        expect(button(p,"Принять наряд")).to_have_count(0)
        choose(p,"Единица расчёта","Отдельные изделия")
        expect(field("Количество")).to_have_value("2")
        expect(button(p,"Принять наряд")).to_be_enabled()
        choose(p,"Единица расчёта","Модель без зубов")
        expect(field("Количество")).to_have_value("1")
        expect(field("Зубы FDI")).to_have_count(0)
        choose(p,"Единица расчёта","Мост по звеньям")
        expect(field("Зубы FDI")).to_have_value("11 12")
        button(p,"13").click()
        expect(button(p,"Отложить")).to_be_enabled()
        p.reload()
        expect(field("Единица расчёта")).to_have_value("Мост по звеньям")
        expect(field("Звеньев в мосте")).to_have_value("3")
        expect(p.get_by_role("region",name="Приёмка наряда")).to_contain_text(re.compile(r"1 изделие на 13\s*500,00"))
        check(p,p.get_by_role("region",name="Работа 1",exact=True),folder,"bridge","office")
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        table=p.get_by_role("table",name="Позиции заказа")
        expect(table.locator("tbody tr")).to_have_count(1)
        expect(table).to_contain_text("Мост")
        assert len(saved)==2 and saved[1][2]["total"]==1350000 and not errors
        print("PASS choose shape before charge, recover teeth after switching, restored 3-link bridge, 1 item at 13500",flush=True)
    except Exception:
        p.screenshot(path=folder/"Dental-office-input-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
