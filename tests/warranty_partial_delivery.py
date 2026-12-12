import base64
import json
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo

from smoke import Client, sample_photo
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    outsider = sign_in(fixture["clinic_email"], fixture["password"])
    suffix = uuid.uuid4().hex[:8]
    clinic = owner.request("clinic", dict(name="QA рекламация " + suffix))["id"]
    buyer = Client()
    buyer.register("QA клиника", owner.request("invite", dict(id=clinic))["token"], fixture["password"])
    exercise(owner, buyer, outsider, clinic, suffix)


def exercise(owner, buyer, outsider, clinic, suffix):
    branch = owner.request("clinic-branch", dict(clinic=clinic, name="QA филиал",
        address="Проверочная улица, 73", contact="QA контакт"))["id"]
    material = owner.request("material", dict(name="QA материал", sku="WARR-" + suffix, unit="г"))["id"]
    owner.request("stock-receipt", dict(material=material, quantity="4", unit_cost="10", note="QA приход"))
    catalog = owner.request("catalog-item", dict(name="QA Коронка", sku="WARR-P-" + suffix, unit="шт.", price="120"))["id"]
    owner.request("production-template", dict(id=catalog, steps=[dict(name="QA Фрезеровка", assignee="QA техник",
        minutes=10, material_id=material, quantity="1", labor_cost_hour="120", equipment_cost_hour="60")]))
    day = "2038-10-24"
    visit = dict(branch=branch, visit_date=day, window_from="10:00", window_to="12:00")
    order = owner.request("new-order", dict(clinic=clinic, branch=branch, title="QA две позиции " + suffix,
        due_on=day, source="physical", priority="normal", items=[dict(catalog_id=catalog, quantity=1, teeth=teeth)
            for teeth in ("11", "21")]))["id"]
    owner.request("status", dict(id=order, status="accepted"))

    def pickup(order_id):
        id_ = buyer.request("logistics-new", dict(visit, order_id=order_id, kind="pickup"))["id"]
        for status in ("scheduled", "on_way", "picked_up"):
            owner.request("logistics-status", dict(id=id_, status=status, courier="QA курьер"))
        shipment = owner.request("logistics-item", id=id_)["shipments"][0]["id"]
        return id_, shipment

    def delivery(order_id, item, complete=True):
        id_ = owner.request("logistics-new", dict(visit, order_id=order_id, kind="delivery", item_ids=[str(item)]))["id"]
        owner.request("logistics-status", dict(id=id_, status="scheduled", courier="QA курьер"))
        dispatch = owner.request("logistics-item", id=id_)
        if dispatch.get("strict_handoff"):
            owner.request("logistics-status", dict(id=id_, status="on_way"), expect=409)
            owner.request("logistics-shipment-dispatch", dict(id=id_, courier=dispatch["courier"],
                shipment_ids=[s["id"] for s in dispatch["shipments"]]))
        owner.request("logistics-status", dict(id=id_, status="on_way"))
        if complete:
            owner.request("logistics-status", dict(id=id_, status="completed"))
        return id_

    def finish(order_id, task, minutes=10, quantity="1", key=None):
        owner.request("production-finish", dict(order_id=order_id, id=task["id"], minutes=minutes, quantity=quantity), key=key)
        owner.request("production-quality", dict(order_id=order_id, item_id=task["item_id"], checked=True))

    first, second = sorted(owner.request("order", id=order)["tasks"], key=lambda task: int(task["item_id"]))
    data = dict(order=order, reason="Переделка первой доставленной коронки",
                items=[dict(item_id=first["item_id"], quantity=1)])
    buyer.request("warranty-report", data, expect=409)
    initial_pickup, sample = pickup(order)
    owner.request("logistics-shipment-accept", dict(id=initial_pickup, shipment_ids=[sample]))
    finish(order, first)
    visit_id = delivery(order, first["item_id"], complete=False)
    assert buyer.request("order", id=order)["warranty_item_ids"] == []
    buyer.request("warranty-report", data, expect=409)
    owner.request("logistics-status", dict(id=visit_id, status="completed"))
    partial = buyer.request("order", id=order)
    assert partial["status"] == "production" and partial["warranty_item_ids"] == [str(first["item_id"])]
    buyer.request("warranty-report", dict(data, items=[dict(item_id=second["item_id"], quantity=1)]), expect=422)
    claim = buyer.request("warranty-report", data)["id"]
    buyer.request("warranty-report", data, expect=409)
    outsider.request("warranty-claims", order=order, expect=404)
    photo = buyer.request("warranty-photo-add", dict(id=claim, image=base64.b64encode(sample_photo()).decode()))["id"]
    history = buyer.request("warranty-claims", order=order)[0]
    assert history["items"][0]["delivery_request_id"] == visit_id
    assert history["items"][0]["teeth"] == "11" and history["photos"] == [photo]
    remake = owner.request("warranty-decision", dict(id=claim, decision="approved", responsibility="lab",
        due_on=day, source="physical", note="QA гарантия"))["order_id"]
    owner.request("status", dict(id=remake, status="accepted"))
    child = owner.request("order", id=remake)
    assert child["original_order"]["id"] == order and len(child["items"]) == 1
    assert child["items"][0]["teeth"] == "11" and int(child["total"]) == 0
    task, = child["tasks"]
    task_action = dict(order_id=remake, id=task["id"], minutes=9, quantity="0.5")
    owner.request("production-finish", task_action, expect=409)

    finish(order, second)
    delivery(order, second["item_id"])
    original = buyer.request("order", id=order)
    assert original["status"] == "delivered" and len(original["warranty_item_ids"]) == 2
    preview = owner.request("document-preview", id=order)
    issued = owner.request("issue", dict(id=order, kind="invoice", preview_hash=preview["preview_hash"]))
    invoice = issued["id"]
    owner.request("payment", dict(id=invoice, amount="100", reference="QA-WARR-" + suffix))
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    scope = dict(clinic=clinic, **{"from": today, "to": today})
    before_cost = owner.request("profitability", **scope)["totals"]
    before_money = owner.request("reconciliation", **scope)
    before_totals = owner.request("documents", finance="1", clinic=clinic)["totals"]
    assert [int(before_totals[k]) for k in ("total", "applied", "due")] == [24000, 10000, 14000]
    assert int(before_money["closing"]) == 14000

    warranty_pickup, returned_sample = pickup(remake)
    owner.request("production-finish", task_action, expect=409)
    owner.request("logistics-shipment-accept", dict(id=warranty_pickup, shipment_ids=[returned_sample]))
    key = str(uuid.uuid4())
    owner.request("production-finish", task_action, key=key)
    owner.request("production-finish", task_action, key=key)
    owner.request("production-quality", dict(order_id=remake, item_id=task["item_id"], checked=True))
    assert int(owner.request("material", id=material)["stock"]) == 1500
    delivery(remake, task["item_id"])
    owner.request("status", dict(id=remake, status="closed"))
    assert buyer.request("warranty-claims", order=order)[0]["child_status"] == "closed"
    owner.request("document-preview", id=remake, expect=409)
    owner.request("issue", dict(id=remake, kind="invoice"), expect=409)
    work = owner.request("document-preview", id=remake, kind="work_order")
    instruction = owner.request("issue", dict(id=remake, kind="work_order", preview_hash=work["preview_hash"]))["id"]
    work_doc = buyer.request("document", id=instruction)
    assert work_doc["kind"] == "work_order" and int(work_doc["total"]) == 0
    assert owner.request("documents", finance="1", clinic=clinic)["totals"] == before_totals
    assert owner.request("reconciliation", **scope) == before_money
    after_cost = owner.request("profitability", **scope)["totals"]
    assert after_cost["warranties"] == 1 and after_cost["incomplete"] == 0
    assert int(after_cost["actual"]) - int(before_cost["actual"]) == 3200
    assert after_cost["revenue"] == before_cost["revenue"]
    print("OK warranty after partial delivery, physical return, stock/cost, work order, and unchanged clinic debt")


if __name__ == "__main__":
    main()
