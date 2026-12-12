"""Cancel only the outstanding units. Keep performed work, materials and payments."""
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    material = owner.request("material", dict(name="Керамика", sku="CANCEL-"+uuid.uuid4().hex[:8],
                                               unit="г", minimum="0", target="1"))["id"]
    owner.request("stock-receipt", dict(material=material, quantity="10", note="Проверка отмены"))
    step = dict(technician_id=tech.session()["id"], minutes=5, material_id=material, quantity="1")
    catalog = owner.request("catalog-item", dict(name="Керамика для отмены", sku="CANCEL-"+uuid.uuid4().hex[:8],
                                                  unit="шт.", price="4500"))["id"]
    owner.request("production-template", dict(id=catalog, steps=[dict(step, name="Моделирование"),
                                                                    dict(step, name="Финиш")]))
    scope = dict(clinic=f["clinic"], catalog_id=catalog, doctor_id=f["doctors"][0])
    if not owner.request("journal-quote", **scope)["allow_partial_handoff"]:
        owner.request("journal-policy", dict(clinic=f["clinic"], allow_partial_handoff=True))
    quote = admin.request("journal-quote", **scope)
    create = dict(scope, teeth=["11", "12"], shade="A2", due_on=day, kind="single", source="digital",
                  branch=f["branch"], handover_mode="self", version=quote["version"])
    order = admin.request("journal-create", create)["id"]
    read = lambda: owner.request("journal", id=order)
    ids = [i["id"] for i in read()["items"]]
    owner.request("production-source", dict(order_id=order, reference="SCAN-TEST"))
    tasks = tech.request("production-queue", order=order)
    assert len(tasks) == 4
    for task in tasks[:2]:
        body = dict(order_id=order, id=task["id"])
        tech.request("production-start", body)
        tech.request("production-finish", dict(body, quantity="1"))
    owner.request("production-quality", dict(order_id=order, item_id=ids[0], checked=True))
    receipt = admin.request("journal-handoff", dict(id=order, recipient="Получатель", handed_on=day, item_ids=ids[:1]))
    act = owner.request("issue", dict(id=order, kind="act", handoff_id=receipt["handoff_id"]))["id"]
    owner.request("journal-payment", dict(id=order, amount="3000", reference="TEST-"+order, received_on=day))
    name = "journal-cancel-remainder"
    cancel = dict(id=order, item_ids=ids[1:], reason="Врач отменил второе изделие")
    admin.request(name, cancel, expect=403)
    owner.request(name, dict(cancel, item_ids=ids), expect=409)
    owner.request(name, dict(cancel, reason=""), expect=422)
    body = dict(order_id=order, id=tasks[2]["id"])
    tech.request("production-start", body)
    owner.request(name, cancel, expect=409)
    tech.request("production-finish", dict(body, quantity="0.5"))
    assert owner.request("material", id=material)["reserved"] == 1000
    key = str(uuid.uuid4())
    for _ in range(2):
        assert owner.request(name, cancel, key=key)["total"] == 450000
    owner.request(name, cancel, expect=409)
    tech.request("production-start", dict(order_id=order, id=tasks[3]["id"]), expect=409)
    assert not tech.request("production-queue", order=order)
    stock = owner.request("material", id=material)
    assert stock["stock"] == 7500 and not stock["reserved"]
    assert sum(m["quantity"] for m in stock["movements"] if m["kind"] == "consume") == 2500
    order_card = owner.request("order", id=order)
    assert len(order_card["operations"]) == 3 and order_card["items"][1]["production_state"] == "canceled"
    card = read()
    assert card["canceled_count"] == 1 and card["balance"] == 150000 and card["total"] == 450000
    assert card["items"][1]["cancel_reason"] == cancel["reason"] and not card["items"][0]["canceled_at"]
    doc = owner.request("document-preview", id=order, kind="invoice")
    assert doc["total"] == 450000 and len(doc["snapshot"]["items"]) == 1 and len(doc["snapshot"]["operations"]) == 2
    issued = owner.request("issue", dict(id=order, kind="invoice", with_act=True, preview_hash=doc["preview_hash"]))
    assert issued["documents"]["act"] == act and read()["balance"] == 150000
    print("OK PR03 · 1 delivered, 1 canceled, actual 2.5 g retained, 1 g released, 3 operations, same act, 1500 due")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
