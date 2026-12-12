import uuid

from smoke import Client, has_notification, mesh_upload, owner_token


TRIANGLE = (b"solid qa\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\n"
            b"vertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid qa\n")


def main():
    suffix = uuid.uuid4().hex[:8]
    password = uuid.uuid4().hex
    lab, clinic_user, tech = Client(), Client(), Client()
    lab.register("QA цифровой пилот " + suffix, owner_token(), password)
    clinic = lab.request("clinic", dict(name="QA клиника"))["id"]
    clinic_user.register("QA клиника", lab.request("invite", dict(id=clinic))["token"], password)
    tech.register("QA техник", lab.request("invite-technician", {})["token"], password)
    lab.request("production-reserve-allowance", dict(allowance=25))
    supplier = lab.request("supplier", dict(name="QA поставщик", email="supplier@example.test"))["id"]
    material = lab.request("material", dict(name="QA керамика", sku="QA-CER", unit="г",
                                            minimum="0", target="1"))["id"]
    lab.request("supplier-material", dict(supplier_id=supplier, material_id=material,
                                          supplier_sku="QA-CER", preferred=True, unit_price="10"))
    lines = []
    for index, name in enumerate(("QA моделирование", "QA керамика"), start=1):
        catalog = lab.request("catalog-item", dict(name=name, sku=f"QA-{index}", unit="шт.", price="120"))["id"]
        operation = dict(name=name, assignee="QA техник", minutes=10)
        if index == 2:
            operation.update(material_id=material, quantity="2")
        lab.request("production-template", dict(id=catalog, steps=[operation]))
        price = lab.request("catalog", id=catalog, clinic=clinic)["price"]
        lines.append(dict(catalog_id=catalog, catalog_price=price, quantity=1))
    day = "2038-12-01"
    order = clinic_user.request("new-order", dict(title="QA CAD и частичная поставка", source="digital",
                                                  due_on=day, priority="urgent", items=lines))["id"]
    print("Synthetic order", order, flush=True)
    lab.request("status", dict(id=order, status="accepted"))

    def snapshot():
        return lab.request("order", id=order)

    planned = snapshot()
    first_item, second_item = planned["items"]
    first, second = planned["tasks"]
    first_work, second_work = [dict(order_id=order, id=task["id"]) for task in (first, second)]
    first_quality, second_quality = [dict(order_id=order, item_id=item["id"], checked=True)
                                    for item in (first_item, second_item)]
    for work in (first_work, second_work):
        lab.request("production-assign", dict(work, technician_id=tech.session()["id"]))
    tech.request("production-start", first_work, expect=409)
    original = mesh_upload(clinic_user, order, "qa.stl", TRIANGLE)
    lab.request("cad-decision", dict(id=original["id"], decision="approved"))
    tech.request("production-start", first_work)
    tech.request("production-finish", dict(first_work, minutes=10))
    lab.request("production-quality", first_quality)

    def delivery_payload(item):
        return dict(order_id=order, kind="delivery", item_ids=[item["id"]], visit_date=day,
                    window_from="10:00", window_to="11:00", address="Проверочная улица, 73",
                    contact="QA получатель")

    def deliver(item):
        visit = lab.request("logistics-new", delivery_payload(item))["id"]
        for state in ("scheduled", "on_way", "completed"):
            lab.request("logistics-status", dict(id=visit, status=state, courier="QA курьер"))
        return visit

    first_delivery = deliver(first_item)
    assert [row["production_state"] for row in snapshot()["items"]] == ["delivered", "blocked"]
    tech.request("production-start", second_work, expect=409)
    purchase_id = lab.request("purchase-prepare", dict(supplier_id=supplier))["id"]
    purchase = lab.request("purchase-batch", id=purchase_id)
    waiting, = purchase["waiting_orders"]
    assert waiting["id"] == order and int(waiting["missing"]) == 2000
    line, = purchase["items"]
    assert int(line["quantity"]) == 3000
    lab.request("purchase-sent", dict(id=purchase_id))
    lab.request("supplier-invoice", dict(id=purchase_id, invoice_number="QA-" + suffix,
                                        invoice_date="2026-12-01", invoice_amount="30"))
    lab.request("purchase-paid", dict(id=purchase_id, paid_on="2026-12-02", payment_reference="QA-" + suffix))
    lab.request("purchase-check", dict(id=purchase_id, checked=True, quantities={line["id"]: "2.5"}))
    partial = lab.request("purchase-batch", id=purchase_id)
    assert partial["status"] == "partial" and partial["waiting_orders"] == []
    allocations = partial["receipts"][0]["lines"][0]["allocations"]
    assert len(allocations) == 1 and allocations[0]["id"] == order and allocations[0]["quantity"] == 2000
    assert has_notification(tech, "task_material_reserved", order)
    tech.request("production-start", second_work)
    extra = tech.request("production-reserve-request", dict(second_work, material_revision=0, quantity="0.4",
                                                             reason="QA пробная обработка"))
    assert extra["status"] == "approved"
    finish = dict(second_work, material_revision=1, minutes=11, quantity="2.4")
    key = str(uuid.uuid4())
    recorded = tech.request("production-finish", finish, key=key)
    assert tech.request("production-finish", finish, key=key) == recorded
    lab.request("production-quality", second_quality)
    ready = snapshot()
    assert ready["status"] == "ready" and all(row["quality_checked_at"] for row in ready["items"])

    version_two = mesh_upload(clinic_user, order, "qa.stl", TRIANGLE.replace(b"vertex 1", b"vertex 2"))
    assert version_two["version"] == 2
    lab.request("logistics-new", delivery_payload(second_item), expect=409)
    lab.request("document-preview", id=order, expect=409)
    lab.request("cad-decision", dict(id=version_two["id"], decision="rejected", note="QA отклонённая версия"))
    retained = snapshot()
    assert retained["status"] == "ready" and retained["items"][1]["quality_checked_at"] == ready["items"][1]["quality_checked_at"]
    lab.request("document-preview", id=order)
    version_three = mesh_upload(clinic_user, order, "qa.stl", TRIANGLE.replace(b"vertex 1", b"vertex 3"))
    assert version_three["version"] == 3
    decision = dict(id=version_three["id"], decision="approved", existing_work_confirmed=True,
                    note="QA проверка второй конструкции")
    lab.request("cad-decision", dict(decision, item_ids=[first_item["id"]]), expect=409)
    lab.request("cad-decision", dict(decision, item_ids=[second_item["id"]]))
    reopened = snapshot()
    assert reopened["status"] == "quality" and not reopened["delivery_draft"]
    assert reopened["items"][0]["quality_checked_at"] == ready["items"][0]["quality_checked_at"]
    assert reopened["items"][1]["quality_checked_at"] is None
    assert lab.request("logistics-item", id=first_delivery)["status"] == "completed"
    lab.request("logistics-new", delivery_payload(second_item), expect=409)
    lab.request("document-preview", id=order, expect=409)
    assert len(reopened["operations"]) == 2 and int(lab.request("material", id=material)["stock"]) == 100

    lab.request("production-quality", second_quality)
    deliver(second_item)
    assert snapshot()["status"] == "delivered"
    assert clinic_user.request("cad-files", order=order)["can_upload"] is False
    preview = lab.request("document-preview", id=order)
    payload = dict(id=order, kind="invoice", with_act=True, with_detail=True, preview_hash=preview["preview_hash"])
    invoice = lab.request("issue", payload)
    assert lab.request("issue", payload) == invoice
    assert set(invoice["documents"]) == {"invoice", "act", "detail"}
    assert int(lab.request("document", id=invoice["id"])["total"]) == 24000
    print("OK: partial delivery, purchase allocation, reserve overrun, CAD rejection and recheck, no duplicate stock or charges")


if __name__ == "__main__":
    main()
