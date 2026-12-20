"""Run only with the disposable --order-entry Dental API peer."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo

from analytics_browser import Fixture
from isolated_browser_client import button, expect, launch, session


def run(pw, peer, folder):
    fixture, visit, _, errors, browser = session(pw, peer)
    assert fixture["standard"]
    owner, admin, technician = [Fixture(peer, role) for role in ("email", "administrator", "technician")]
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    first, other = (owner.request("clinic", dict(name=name))["id"] for name in ("ФОТ и документы", "Отдельная клиника"))
    suffix = uuid.uuid4().hex[:8].upper()
    rate_keys = [owner.request("piecework-code", dict(code=f"{name}-{suffix}", title=name, basis="link", dispatch="assign"))["id"]
                 for name in ("CAD", "CAM")]
    tech = technician.user["id"]
    owner.request("piecework-grade", dict(technician_id=tech, grade="mid"))
    for code in rate_keys:
        owner.request("piecework-grade-rate", dict(grade="mid", work_code_id=code, valid_from=today, amount="300", revision=0))
    owner.request("piecework-rate", dict(technician_id=tech, work_code_id=rate_keys[-1], category="Mid", valid_from=today, amount="450",
                                         revision=0, allowed=True))
    item = owner.request("catalog-item", dict(name="QA Цирконий", sku=f"QA-{suffix}", unit="шт.", price="1500",
                                               journal_kind="single", material="Цирконий"))["id"]
    owner.request("production-template", dict(id=item, steps=[
        dict(name=name, minutes=10, work_code_id=code) for name,code in zip(("CAD","CAM"),rate_keys)
    ]))

    def make_order(clinic, name, teeth):
        return admin.request("new-order", dict(title=name, clinic=clinic, source="none", priority="normal", due_on="2031-02-01",
            entry_units=True, comment="Передать после контроля", items=[dict(catalog_id=item, teeth=teeth,
            shade="A2", quantity=str(len(teeth.split())), unit_mode="single")]))["id"]

    job = make_order(first, "Две работы техника", "11 21")
    second = make_order(first, "Второй наряд", "12")
    outside = make_order(other, "Чужая клиника", "13")
    doc = owner.request("document-preview", id=job, kind="work_order")
    assert doc["total"] == 0 and not any("price" in row for row in doc["snapshot"]["items"])
    assert {row["id"] for row in owner.request("document-package-orders",clinic=first,page=1)["rows"]} == {job,second}
    package = dict(mode="selection",clinic=first,period=today[:7],orders=job+","+outside)
    owner.request("period-document-preview",expect=409,**package)
    package["orders"]=job+","+second
    preview=owner.request("period-document-preview",**package)
    assert preview["total"] == 450000
    register=visit("email","orders?status=all")
    expect(button(register,"Выбрать для счёта")).to_have_count(0)
    expect(register.get_by_role("region",name="Сводка по нарядам")).to_have_count(0)
    register.set_viewport_size(dict(width=1536,height=950))
    search=register.get_by_placeholder("Номер, зуб, работа, клиника, врач или исполнитель")
    headers=register.locator("table.office-orders thead th:visible")
    expect(button(headers.last,"Столбцы")).to_have_count(0)
    gear=button(register,"Столбцы")
    expect(gear).to_be_visible()
    assert search.bounding_box()["x"] < button(register,"Фильтры").bounding_box()["x"] < gear.bounding_box()["x"]
    finances=register.get_by_role("navigation",name="Разделы")
    expect(finances.get_by_role("link",name="ФОТ техников",exact=True)).to_be_visible()
    gear.click()
    expect(register.get_by_role("dialog",name="Столбцы таблицы")).to_be_visible()
    button(register,"Готово").click()
    numbers = {row["id"]: row["number"] for row in owner.request("orders",status="all")["rows"]}

    def option(order_id):
        return register.get_by_role("checkbox", name=f"Включить в счёт наряд № {numbers[order_id]}", exact=True)

    select_page = register.get_by_role("checkbox", name="Выбрать доступные наряды на странице", exact=True)
    expect(select_page).to_be_disabled()
    url = register.url
    option(job).locator("..").click(position={"x": 3, "y": 3})
    assert register.url == url
    expect(option(job)).to_be_checked()
    expect(option(outside)).to_be_disabled()
    expect(option(outside).locator("xpath=ancestor::tr")).to_have_attribute("data-other-clinic", "")
    select_page.click()
    expect(option(second)).to_be_checked()
    select_page.click()
    expect(option(job)).not_to_be_checked()
    expect(option(outside)).to_be_enabled()
    option(job).check()
    select_page.click()
    clear_selection=button(register,"Снять выбор")
    issue_selection=button(register,"Выставить общий счёт")
    count=register.get_by_text("Выбрано нарядов · 2",exact=True)
    assert count.bounding_box()["x"]<clear_selection.bounding_box()["x"]<issue_selection.bounding_box()["x"]
    assert issue_selection.bounding_box()["x"]+issue_selection.bounding_box()["width"]<search.bounding_box()["x"]+search.bounding_box()["width"]
    issue_selection.click()
    dialog=register.get_by_role("dialog")
    expect(dialog.get_by_role("tab",name="Детализация",exact=True)).to_be_visible()
    with register.expect_response(lambda response:"action=period-document-issue" in response.url) as reply:
        button(dialog,"Выпустить комплект").click()
    assert reply.value.ok,reply.value.text()
    issued=reply.value.json()["documents"]
    assert set(issued) == {"invoice","act","detail"}
    owner.request("period-document-preview",expect=409,**package)
    assert {doc["id"] for doc in owner.request("order-documents",id=second)} == set(issued.values())
    invoice=owner.request("document", id=issued["invoice"])
    status_page=visit("email","documents")
    status_page.set_viewport_size(dict(width=1536,height=950))
    status_url=status_page.url
    invoice_no=invoice["number"]
    state=lambda name: button(status_page,f"Статус счёта № {invoice_no} · {name}")
    try:
        expect(status_page.locator("table.doc-table thead th").filter(has_text="Статус")).to_be_visible()
    except Exception:
        print("Document register",errors,status_page.locator("body").inner_text()[:750],flush=True)
        raise
    state("Не оплачен").click()
    status_page.get_by_role("menuitem",name="Частично оплачен",exact=True).click()
    payment=status_page.get_by_role("dialog")
    payment.get_by_label("Сумма оплаты, ₽").fill("1000")
    payment.get_by_label("Номер или основание").fill("QA наличные, часть")
    with status_page.expect_response(lambda response:"action=payment" in response.url) as reply:
        button(payment,"Подтвердить оплату").click()
    assert reply.value.ok,reply.value.text()
    state("Частично оплачен").click()
    status_page.get_by_role("menuitem",name="Оплачен",exact=True).click()
    expect(payment.get_by_label("Сумма оплаты, ₽")).to_have_value("3500,00")
    payment.get_by_label("Номер или основание").fill("QA наличные, остаток")
    with status_page.expect_response(lambda response:"action=payment" in response.url) as reply:
        button(payment,"Подтвердить оплату").click()
    assert reply.value.ok,reply.value.text()
    expect(state("Оплачен")).to_be_visible()
    assert status_page.url==status_url
    invoice=owner.request("document", id=issued["invoice"])
    assert int(invoice["applied_paid"]) == 450000 and all(row["office_method"]=="cash" for row in invoice["payments"])
    state("Оплачен").click()
    status_page.get_by_role("menuitem",name="Учесть возврат",exact=True).click()
    expect(payment.get_by_label("Сумма, ₽")).to_be_visible()
    button(payment,"Отмена").click()
    assert status_page.url==status_url
    status_page.context.unroute_all(behavior="wait")

    paid_edit=owner.request("document-withdrawal-preview",id=issued["act"])
    assert next(row for row in paid_edit["rows"] if row["kind"]=="invoice")["blocked"]
    owner.request("document-withdraw",dict(id=issued["act"],whole=True,reason="Тест оплаты",version=paid_edit["version"]),expect=409)
    assert len(owner.request("order-documents",id=second))==3

    separate=dict(mode="selection",clinic=other,period=today[:7],orders=outside)
    separate_preview=owner.request("period-document-preview",**separate)
    wrong=owner.request("period-document-issue",dict(separate,preview_hash=separate_preview["preview_hash"]))["documents"]
    admin.request("document-withdrawal-preview",id=wrong["act"],expect=403)
    act_page=visit("email","documents/"+wrong["act"])
    button(act_page,"Удалить документ").click()
    warning=act_page.get_by_role("dialog")
    expect(warning.get_by_text("Счёт №",exact=False)).to_be_visible()
    expect(warning.get_by_text("Детализация №",exact=False)).to_be_visible()
    button(warning,"Отмена").click()
    assert len(owner.request("order-documents",id=outside))==3
    button(act_page,"Удалить документ").click()
    warning.get_by_role("textbox",name="Причина удаления").fill("Тест ошибочного выпуска")
    with act_page.expect_response(lambda response:"action=document-withdraw" in response.url) as reply:
        button(warning,"Удалить весь комплект").click()
    assert reply.value.ok,reply.value.text()
    assert set(reply.value.json()["ids"])==set(wrong.values())
    assert owner.request("order-documents",id=outside)==[]
    for document_id in wrong.values():
        archived=owner.request("document",id=document_id)
        assert archived["withdrawn"] and archived["withdrawal"]["reason"]=="Тест ошибочного выпуска"
    active_documents=owner.request("documents",clinic=other)["rows"]
    assert not {doc["id"] for doc in active_documents}.intersection(wrong.values())
    archived_documents=owner.request("documents",clinic=other,payment="cancelled")["rows"]
    assert {doc["id"] for doc in archived_documents}==set(wrong.values())
    fresh=owner.request("period-document-preview",**separate)
    regenerated=owner.request("period-document-issue",dict(separate,preview_hash=fresh["preview_hash"]))["documents"]
    assert set(regenerated.values()).isdisjoint(wrong.values())
    withdraw=owner.request("document-withdrawal-preview",id=regenerated["act"])
    removed=owner.request("document-withdraw",dict(id=regenerated["act"],whole=False,reason="Тест одного акта",version=withdraw["version"]))
    assert removed["ids"]==[regenerated["act"]]
    assert {doc["id"] for doc in owner.request("order-documents",id=outside)}=={regenerated["invoice"],regenerated["detail"]}
    act_page.context.unroute_all(behavior="wait")

    first_act_order=make_order(other,"Отдельный акт за начало месяца","14")
    second_act_order=make_order(other,"Отдельный акт за конец месяца","15")
    acts=[]
    for order_id in (first_act_order,second_act_order):
        owner.request("status",dict(id=order_id,status="accepted"))
        acts.append(owner.request("issue",dict(id=order_id,kind="act"))["id"])
    monthly=dict(mode="selection",clinic=other,period=today[:7],orders=first_act_order+","+second_act_order)
    proof=owner.request("period-document-preview",**monthly)
    assert {act["id"] for act in proof["snapshot"]["existing_acts"]}==set(acts)
    consolidated=owner.request("period-document-issue",dict(monthly,preview_hash=proof["preview_hash"]))["documents"]
    assert set(consolidated)=={"invoice","detail"}
    assert {doc["id"] for doc in owner.request("order-documents",id=second_act_order)}=={acts[1],*consolidated.values()}

    admin.request("status",dict(id=job,status="accepted"))
    tasks=owner.request("order",id=job)["tasks"]
    assert len(tasks)==4 and all(not task["reserved_quantity"] for task in tasks)
    first_item=tasks[0]["item_id"]
    main,following=[task for task in tasks if task["item_id"]==first_item]
    main_tab=visit("email","orders/"+job)
    toolbar=main_tab.locator("[data-table-toolbar]").filter(has=main_tab.get_by_role("heading",name="Позиции",exact=True))
    gear=button(toolbar,"Столбцы")
    repeat=button(toolbar,"Повторить состав")
    expect(gear).to_be_visible()
    expect(repeat).to_be_visible()
    assert gear.bounding_box()["x"] > repeat.bounding_box()["x"]
    assert abs(gear.bounding_box()["y"]+gear.bounding_box()["height"]/2-
               repeat.bounding_box()["y"]-repeat.bounding_box()["height"]/2)<1
    expect(button(main_tab,"Столбцы")).to_have_count(1)
    main_tab.context.unroute_all(behavior="wait")
    work=visit("administrator","orders/"+job+"?tab=work")
    operation=work.locator("article").filter(has=work.get_by_role("heading",name=" · ".join((main["name"],main["item_name"],main["item_teeth"])),exact=True))
    transfer=button(operation,"Передать в работу")
    expect(transfer).to_have_attribute("data-variant","default")
    if not transfer.is_enabled():
        operation.get_by_role("combobox",name="Техник").click()
        work.get_by_role("option",name=technician.user["name"],exact=True).click()
    with work.expect_response(lambda response:"action=production-assign" in response.url) as reply:
        transfer.click()
    assert reply.value.ok, reply.value.text()
    expect(operation.get_by_text("Ожидает принятия",exact=True)).to_be_visible()
    expect(transfer).to_have_count(0)
    button(operation,"Сменить техника").click()
    expect(button(operation,"Передать другому технику")).to_be_disabled()
    button(operation,"Отмена").click()
    assigned=owner.request("order",id=job)
    queued=next(task for task in assigned["tasks"] if task["id"]==main["id"])
    assert assigned["status"]=="accepted" and queued["technician_id"]==tech and not queued["started_at"]
    admin.request("production-assign",dict(order_id=job,id=main["id"],technician_id=tech,
                  expected_assignment_revision=main["assignment_revision"]),expect=409)
    for task in tasks:
        if task["id"]!=main["id"]:
            admin.request("production-assign",dict(order_id=job,id=task["id"],technician_id=tech))
    costs=visit("email","orders/"+job+"?tab=costs")
    caption=costs.get_by_role("heading",name="Фактические расходы",exact=True)
    expenses=costs.get_by_role("table",name="Себестоимость по видам расходов")
    columns=expenses.locator("thead th").last
    expect(button(columns,"Столбцы")).to_have_count(0)
    expect(button(caption.locator(".."),"Столбцы")).to_have_attribute("data-variant","outline")
    title_box=caption.bounding_box()
    assert expenses.bounding_box()["y"]-(title_box["y"]+title_box["height"])>=10
    size_weight="el=>[parseFloat(getComputedStyle(el).fontSize),getComputedStyle(el).fontWeight]"
    assert caption.evaluate(size_weight)==[17,"700"]
    assert expenses.locator("thead th").first.evaluate(size_weight)==[13,"400"]
    assert expenses.locator("tbody tr").last.locator("td").first.evaluate(size_weight)==[14,"400"]
    costs.context.unroute_all(behavior="wait")
    work.context.unroute_all(behavior="wait")
    technician.request("production-take-work",dict(id=following["id"],order_id=job),expect=409)
    technician.request("production-complete-work",dict(id=main["id"],order_id=job),expect=409)
    production=visit("email","production")
    expect(production.get_by_role("heading",name="Наряды без плана работ")).to_have_count(0)
    table=production.get_by_role("table",name="Производственные задания")
    expect(table.get_by_text("CAD",exact=True).first).to_be_visible()
    button(production,"Загрузка техников").click()
    expect(production.get_by_role("table",name="Загрузка техников")).to_be_visible()
    button(production,"Задания").click()
    expect(table.get_by_text("CAD",exact=True).first).to_be_visible()
    production.context.unroute_all(behavior="wait")
    overview=visit("administrator","production")
    expect(overview.get_by_role("heading",name="Производство",exact=True)).to_be_visible()
    overview.context.unroute_all(behavior="wait")
    page=visit("technician","production?order="+job)
    expect(button(page,"Принять в работу").first).to_be_visible()
    assert not page.get_by_text("Запустить таймер",exact=True).count()
    for task in tasks:
        command=dict(id=task["id"],order_id=job)
        technician.request("production-take-work",command)
        active=next(job for job in technician.request("production-queue",order=job) if job["id"]==command["id"])
        assert active["elapsed_seconds"] is None and active["elapsed_minutes"] is None
        technician.request("production-complete-work",command)
        technician.request("production-complete-work",command,expect=409)
    card=owner.request("order",id=job)
    assert card["status"]=="quality" and all(task["actual_minutes"] is None for task in card["tasks"])
    credits=owner.request("piecework",day=today,basis="completed")["rows"]
    assert sorted(int(row["amount"]) for row in credits) == [30000,30000,45000,45000]
    design=str(uuid.uuid4())
    info=dict(id=job,design=design,parts=[dict(material="Цирконий",type="MergedTooth",teeth=["11"])])
    materials=visit("administrator","orders/"+job+"?tab=stock")
    materials.locator('input[type="file"]').set_input_files(dict(
        name="test.constructionInfo",mimeType="application/xml",buffer=(
            "<ConstuctionInfo><DesignGUID>"+design+"</DesignGUID><ConstructionFileList>"
            "<ConstructionFile><MaterialName>Цирконий</MaterialName><PartType>MergedTooth</PartType>"
            "<ToothNumbers><int>11</int></ToothNumbers></ConstructionFile>"
            "</ConstructionFileList></ConstuctionInfo>"
        ).encode()))
    expect(materials.get_by_role("table",name="Состав по данным exocad").get_by_text("Цирконий",exact=True)).to_be_visible()
    with materials.expect_response(lambda response:"action=order-construction-import" in response.url) as reply:
        button(materials,"Сохранить конструкцию").click()
    assert reply.value.ok,reply.value.text()
    admin.request("order-construction-import",info)
    technician.request("order-constructions",expect=403,id=job)
    construction,=admin.request("order-constructions",id=job)
    technician.request("order-construction-remove",dict(id=job,design=design,imported_at=construction["imported_at"]),expect=403)
    button(materials,"Удалить конструкцию").click()
    confirm=materials.get_by_role("dialog")
    button(confirm,"Отмена").click()
    assert len(admin.request("order-constructions",id=job))==1
    button(materials,"Удалить конструкцию").click()
    with materials.expect_response(lambda response:"action=order-construction-remove" in response.url) as reply:
        button(confirm,"Удалить конструкцию").click()
    assert reply.value.ok,reply.value.text()
    expect(materials.get_by_role("table",name="Состав по данным exocad")).to_have_count(0)
    assert admin.request("order-constructions",id=job)==[]
    admin.request("order-construction-import",info)
    admin.request("order-construction-remove",dict(id=job,design=design,imported_at=construction["imported_at"]),expect=409)
    assert len(admin.request("order-constructions",id=job))==1
    admin.request("production-quality",dict(order_id=job,checked=True))
    admin.request("status",dict(id=job,status="closed"))
    assert owner.request("order",id=job)["status"]=="closed"
    page.context.unroute_all(behavior="wait")
    materials.context.unroute_all(behavior="wait")
    documents=visit("email","documents")
    expect(documents.get_by_role("heading",name="Документы",exact=True)).to_be_visible()
    expect(documents.get_by_role("link",name="Создать документ",exact=True)).to_have_count(0)
    documents.context.unroute_all(behavior="wait")
    register.context.unroute_all(behavior="wait")
    assert not errors,errors
    browser.close()
    print("PASS package selection, paid protection, single and full withdrawal, reissue, untimed payroll and construction removal")


if __name__ == "__main__":
    launch(run)
