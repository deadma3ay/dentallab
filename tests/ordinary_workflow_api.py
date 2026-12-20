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
    button(register,"Выбрать для счёта").click()
    numbers = {row["id"]: row["number"] for row in owner.request("orders",status="all")["rows"]}

    def option(order_id):
        return register.get_by_role("checkbox", name=f"Включить в счёт наряд № {numbers[order_id]}", exact=True)

    option(job).check()
    expect(option(outside)).to_be_disabled()
    option(second).check()
    button(register,"Выставить общий счёт").click()
    dialog=register.get_by_role("dialog")
    expect(dialog.get_by_role("tab",name="Детализация",exact=True)).to_be_visible()
    with register.expect_response(lambda response:"action=period-document-issue" in response.url) as reply:
        button(dialog,"Выпустить комплект").click()
    assert reply.value.ok,reply.value.text()
    issued=reply.value.json()["documents"]
    assert set(issued) == {"invoice","act","detail"}
    owner.request("period-document-preview",expect=409,**package)
    assert {doc["id"] for doc in owner.request("order-documents",id=second)} == set(issued.values())
    owner.request("payment", dict(id=issued["invoice"],amount="4500",received_on=today,method="cash",reference="QA наличные",expected_balance=450000,invoice_revision=1,confirmed_excess=0))
    invoice=owner.request("document", id=issued["invoice"])
    assert int(invoice["applied_paid"]) == 450000 and invoice["payments"][0]["office_method"] == "cash"

    admin.request("status",dict(id=job,status="accepted"))
    tasks=owner.request("order",id=job)["tasks"]
    assert len(tasks)==4 and all(not task["reserved_quantity"] for task in tasks)
    first_item=tasks[0]["item_id"]
    for task in tasks:
        admin.request("production-assign",dict(order_id=job,id=task["id"],technician_id=tech))
    main,following=[task for task in tasks if task["item_id"]==first_item]
    technician.request("production-take-work",dict(id=following["id"],order_id=job),expect=409)
    technician.request("production-complete-work",dict(id=main["id"],order_id=job),expect=409)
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
    assert len(admin.request("order-constructions",id=job)) == 1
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
    print("PASS assignment without time, grade and override, construction import, package and cash payment")


if __name__ == "__main__":
    launch(run)
