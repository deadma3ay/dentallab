import json
import uuid

from smoke import Client, owner_token


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        password = json.load(file)["password"]
    owner, technician = Client(), Client()
    owner.register("QA дополнительный резерв", owner_token(), password)
    technician.register("QA техник", owner.request("invite-technician", {})["token"], password)
    tech = technician.session()["id"]
    clinic = owner.request("clinic", dict(name="QA клиника"))["id"]
    material = owner.request("material", dict(name="QA керамика", sku="QA-XL", unit="г"))["id"]
    owner.request("stock-receipt", dict(material=material, quantity="3.5", unit_cost="10", note="QA поступление"))
    catalog = owner.request("catalog-item", dict(name="QA коронка", sku="QA-CR", unit="шт.", price="500"))["id"]
    owner.request("production-template", dict(id=catalog, steps=[
        dict(name="QA обработка", assignee="QA техник", minutes=10, material_id=material, quantity="2"),
    ]))

    def create(label, priority):
        order = owner.request("new-order", dict(title=label, clinic=clinic, source="digital",
            due_on="2038-12-01", priority=priority, items=[dict(catalog_id=catalog, quantity=1)]))["id"]
        owner.request("status", dict(id=order, status="accepted"))
        owner.request("production-source", dict(order_id=order, reference="QA проверенный исходник"))
        return order, owner.request("order", id=order)["tasks"][0]["id"]

    assert owner.request("settings")["production_reserve_allowance"] == 0
    technician.request("production-reserve-allowance", dict(allowance=100), expect=403)
    owner.request("production-reserve-allowance", dict(allowance=101), expect=422)
    owner.request("production-reserve-allowance", dict(allowance=25))
    order, task = create("QA активная операция", "normal")
    owner.request("production-assign", dict(order_id=order, id=task, technician_id=tech))
    work = dict(order_id=order, id=task)
    reserve = dict(work, material_revision=0, quantity="0.3", reason="QA пробная обработка")
    technician.request("production-reserve-request", reserve, expect=409)
    technician.request("production-start", work)
    key = str(uuid.uuid4())
    first = technician.request("production-reserve-request", reserve, key=key)
    assert first["status"] == "approved"
    assert technician.request("production-reserve-request", reserve, key=key) == first
    state = owner.request("order", id=order)["tasks"][0]
    assert state["base_material_quantity"] == 2000 and state["reserved_quantity"] == state["required_quantity"] == 2300

    urgent, _ = create("QA срочный заказ", "urgent")
    assert owner.request("order", id=urgent)["tasks"][0]["reserved_quantity"] == 1200
    waiting = technician.request("production-reserve-request", dict(reserve, material_revision=1, quantity="0.2"))
    assert waiting["status"] == "approved"
    state = owner.request("order", id=order)["tasks"][0]
    assert (state["required_quantity"], state["reserved_quantity"]) == (2500, 2300)
    technician.request("production-finish", dict(work, material_revision=2, minutes=10, quantity="2.4"), expect=409)
    owner.request("stock-receipt", dict(material=material, quantity="0.9", unit_cost="10", note="QA частичный приход"))
    assert owner.request("order", id=urgent)["tasks"][0]["reserved_quantity"] == 2000
    assert owner.request("order", id=order)["tasks"][0]["reserved_quantity"] == 2400
    owner.request("stock-receipt", dict(material=material, quantity="0.1", unit_cost="10", note="QA закрытие дефицита"))
    assert owner.request("order", id=order)["tasks"][0]["reserved_quantity"] == 2500
    notices = technician.request("notifications")["rows"]
    assert any(row["type"] == "task_material_reserved" and row["reference_id"] == order for row in notices)

    rejected = technician.request("production-reserve-request", dict(reserve, material_revision=2, quantity="0.01"))
    assert rejected["status"] == "pending"
    approval = dict(work, material_revision=2, request_id=rejected["id"])
    technician.request("production-reserve-review", dict(approval, decision="approved"), expect=403)
    owner.request("production-reserve-review", dict(approval, decision="rejected", note="QA причина отклонения"))
    manual = technician.request("production-reserve-request", dict(reserve, material_revision=2, quantity="0.4",
        reason="QA дополнительный проход"))
    assert manual["status"] == "pending"
    same = dict(approval, request_id=manual["id"], decision="approved", note="QA согласовано владельцем")
    review_key = str(uuid.uuid4())
    assert owner.request("production-reserve-review", same, key=review_key)["status"] == "approved"
    assert owner.request("production-reserve-review", same, key=review_key)["id"] == manual["id"]
    owner.request("production-reserve-review", same, expect=409)
    state = owner.request("order", id=order)["tasks"][0]
    assert (state["required_quantity"], state["reserved_quantity"]) == (2900, 2500)

    pending = technician.request("production-reserve-request", dict(reserve, material_revision=3, quantity="0.1"))
    assert pending["status"] == "pending"
    end = dict(work, material_revision=3, minutes=10, quantity="2.4")
    finish_key = str(uuid.uuid4())
    assert technician.request("production-finish", end, key=finish_key) == technician.request("production-finish", end, key=finish_key)
    result = owner.request("order", id=order)
    assert len(result["operations"]) == 1
    assert result["tasks"][0]["actual_quantity"] == 2400 and result["tasks"][0]["reserved_quantity"] == 0
    history = {row["id"]: row for row in result["reserve_request_history"]}
    assert history[first["id"]]["automatic"] and history[manual["id"]]["reviewer"]
    assert history[rejected["id"]]["status"] == "rejected" and history[pending["id"]]["status"] == "canceled"
    costs = {key: int(value) for key, value in result["costs"]["categories"]["material"].items()}
    assert costs == dict(planned=2000, actual=2400), costs
    assert int(result["costs"]["material_extra_planned"]) == 900
    print("OK: extra reserve allowance, assignment scope, approval, priority, partial stock, notifications, actual, cost and replay")


if __name__ == "__main__":
    main()
