import json
import uuid

from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    buyer = sign_in(fixture["clinic_email"], fixture["password"])
    clinic = buyer.session()["clinic_id"]
    suffix = uuid.uuid4().hex[:8]

    def material(label, unit="г"):
        return owner.request("material", dict(name="QA " + label, sku=label + "-" + suffix, unit=unit))["id"]

    old_material = material("ORIGINAL")
    new_material = material("SUBSTITUTE")
    wrong_material = material("OTHER-UNIT", "мл")
    owner.request("stock-receipt", dict(material=old_material, quantity="3", unit_cost="10", note="QA приход"))
    owner.request("stock-receipt", dict(material=new_material, quantity="1", unit_cost="20", note="QA приход"))
    catalog = owner.request("catalog-item",
        dict(name="QA конструкция", sku="MAT-PLAN-" + suffix, unit="шт.", price="500"))["id"]
    owner.request("production-template", dict(id=catalog, steps=[
        dict(name="QA обработка", assignee="QA техник", minutes=10, material_id=old_material, quantity="3",
             billing_unit="gram", billing_included=False, billing_rate="30"),
    ]))

    def order(label, due):
        created = owner.request("new-order", dict(title="QA " + label, clinic=clinic, source="digital",
            due_on=due, priority="normal", items=[dict(catalog_id=catalog, quantity=1)]))["id"]
        owner.request("status", dict(id=created, status="accepted"))
        owner.request("production-source", dict(order_id=created, reference="QA"))
        return created

    first = order("замена материала", "2031-02-01")
    waiting = order("очередь материала", "2031-02-02")
    first_view = owner.request("order", id=first)
    task = first_view["tasks"][0]
    assert task["reserved_quantity"] == 3000
    assert owner.request("order", id=waiting)["tasks"][0]["reserved_quantity"] == 0
    change = dict(order_id=first, id=task["id"], material_id=new_material, material_revision=0,
                  quantity="3", reason="QA замена по согласованию")
    buyer.request("production-material-change", change, expect=403)
    owner.request("production-material-change", dict(change, material_id=wrong_material), expect=422)
    owner.request("production-material-change", dict(change, material_id=""), expect=422)
    key = str(uuid.uuid4())
    saved = owner.request("production-material-change", change, key=key)
    assert saved == owner.request("production-material-change", change, key=key)
    owner.request("production-material-change", change, expect=409)

    changed = owner.request("order", id=first)
    new_task = changed["tasks"][0]
    assert changed["total"] == first_view["total"]
    assert (new_task["material_id"], new_task["required_quantity"], new_task["reserved_quantity"]) == (new_material, 3000, 1000)
    assert int(changed["costs"]["categories"]["material"]["planned"]) == 6000
    assert owner.request("order", id=waiting)["tasks"][0]["reserved_quantity"] == 3000
    audit = changed["material_change_history"]
    assert len(audit) == 1 and audit[0]["reason"] == change["reason"]
    assert audit[0]["before_change"]["id"] == old_material and audit[0]["before_change"]["reserved"] == 3000
    assert audit[0]["after_change"]["id"] == new_material and audit[0]["after_change"]["reserved"] == 1000
    assert "material_change_history" not in buyer.request("order", id=first)

    owner.request("production-material-change", dict(change, material_revision=1, quantity="2", reason="QA уточнение нормы"))
    owner.request("stock-receipt", dict(material=new_material, quantity="1", unit_cost="20", note="QA пополнение"))
    start = dict(order_id=first, id=task["id"])
    owner.request("production-start", start, expect=409)
    owner.request("production-start", dict(start, material_revision=2))
    owner.request("production-material-change", dict(change, material_revision=2, quantity="1"), expect=409)
    owner.request("production-finish", dict(start, material_revision=1, minutes=9, quantity="1.5"), expect=409)
    owner.request("production-finish", dict(start, material_revision=2, minutes=9, quantity="1.5"))
    view = owner.request("order", id=first)
    assert view["status"] == "quality" and view["operations"][0]["billing_amount"] == 4500
    assert owner.request("material", id=new_material)["stock"] == 500
    original = owner.request("material", id=old_material)
    assert original["stock"] == original["reserved"] == 3000
    assert any(row["kind"] == "release" and row["order_id"] == first for row in original["movements"])
    print("OK: substitution, reserve redistribution, cost, audit, revision gate and material-based billing")


if __name__ == "__main__":
    main()
