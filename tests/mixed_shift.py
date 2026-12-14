"""Scenario B on two journal items. Synthetic mesh and manual supplier events only."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import mesh_upload
from pilot_cad_production import TRIANGLE


def exercise(f):
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    lab, tech, admin = [sign_in(f[k], f["password"]) for k in ("email","technician","administrator")]
    suffix = uuid.uuid4().hex[:8]
    sku = "CER-" + suffix
    supplier = lab.request("supplier", dict(name="QA поставщик " + suffix, email=suffix+"@example.test"))["id"]
    material = lab.request("material", dict(name="QA керамика "+suffix, sku=sku, unit="г", minimum="0", target="1"))["id"]
    lab.request("supplier-material", dict(supplier_id=supplier, material_id=material,
        supplier_sku=sku, preferred=True, unit_price="10"))
    lab.request("stock-receipt", dict(material=material, quantity="2", unit_cost="10", note="QA остаток"))
    catalog = lab.request("catalog-item", dict(name="QA коронка "+suffix, sku="C-"+suffix, unit="шт.", price="4500"))["id"]
    lab.request("production-template", dict(id=catalog, steps=[dict(name="QA производство", minutes=30,
        technician_id=tech.session()["id"], material_id=material, quantity="2")]))
    scope = dict(clinic=f["clinic"], catalog_id=catalog, doctor_id=f["doctors"][0])
    if not lab.request("journal-quote", **scope)["allow_partial_handoff"]:
        lab.request("journal-policy", dict(clinic=f["clinic"], allow_partial_handoff=True))
    quote = admin.request("journal-quote", **scope)
    order = admin.request("journal-create", dict(scope, version=quote["version"], kind="single", teeth=["11","12"],
        branch=f["branch"], shade="A2", due_on=day, handover_mode="self", input_kinds=["digital","both"],
        samples=dict(mode="here", received_from="Представитель", shipment_contents=["Модель 12"])))["id"]
    card = lambda: lab.request("journal", id=order)
    tasks = lambda: tech.request("production-queue", order=order)
    first, second = [dict(order_id=order,id=t["id"]) for t in tasks()]
    a,b = [i["id"] for i in card()["items"]]
    original = mesh_upload(admin, order, "case.stl", TRIANGLE)
    lab.request("cad-decision",dict(id=original["id"],decision="approved"))
    assert [t["scan_ready"] for t in tasks()] == [True,True]
    assert [t["samples_ready"] for t in tasks()] == [True,False]
    assert [t["reserved_quantity"] for t in tasks()] == [2000,0]
    for who in (admin,lab):
        steps={t["item_teeth"]:t for t in who.request("journal",id=order)["team"]}
        assert "supply_gaps" not in steps["11"]
        gap,=steps["12"]["supply_gaps"]
        if who is lab:
            assert gap["missing"]==2000 and gap["material_id"]==material
        else:
            assert set(gap)=={"need_by","expected_on"} and not gap["expected_on"]
    tech.request("production-start",first)
    tech.request("production-finish",dict(first,quantity="2"))
    lab.request("production-quality",dict(order_id=order,item_id=a,checked=True))
    admin.request("journal-handoff",dict(id=order,item_ids=[a],recipient="Представитель клиники",handed_on=day))
    original_card = card()
    assert original_card["balance"] == 450000
    admin.request("journal-sample-review",dict(id=order,shipment_id=original_card["samples"][0]["id"],
        decision="approved",checked=True))
    assert tasks()[0]["source_ready"]
    tech.request("production-start",second,expect=409)
    print("OK B1 · two digital inputs, sample only for B, A handed over, B short by 2 g")

    po = lab.request("purchase-prepare", dict(supplier_id=supplier))["id"]
    batch = lambda: lab.request("purchase-batch", id=po)
    assert batch()["waiting_orders"][0]["id"] == order
    line, = batch()["items"]
    assert int(line["quantity"]) == 3000
    lab.request("purchase-sent",dict(id=po))
    lab.request("supplier-invoice",dict(id=po,invoice_number=sku,invoice_date=day,invoice_amount="30"))
    lab.request("purchase-paid",dict(id=po,paid_on=day,payment_reference=sku))
    receipt = dict(id=po,checked=True,quantities={line["id"]:"2.5"},waybill_number=sku,waybill_date=day)
    key = str(uuid.uuid4())
    for _ in range(2):
        lab.request("purchase-check",receipt,key=key)
    assert batch()["status"] == "partial" and not batch()["waiting_orders"] and len(batch()["receipts"]) == 1
    assert tasks()[0]["reserved_quantity"] == 2000
    assert not any(t.get("supply_gaps") for t in card()["team"])
    tech.request("production-start",second)
    pause = tech.request("production-task-pause", dict(second,reason="Ожидание согласования"))
    extra = tech.request("production-reserve-request",dict(second,material_revision=0,quantity="0.4",reason="Уточнение формы"))
    assert extra["status"] == "pending"
    decision = dict(second, material_revision=0, request_id=extra["id"], decision="approved", note="Согласовано")
    key = str(uuid.uuid4())
    for _ in range(2):
        lab.request("production-reserve-review",decision,key=key)
    assert tasks()[0]["reserved_quantity"] == 2400
    tech.request("production-task-resume",dict(second,last_pause_id=pause["pause_id"]))
    key = str(uuid.uuid4())
    for _ in range(2):
        tech.request("production-finish",dict(second,quantity="2.4",material_revision=1),key=key)
    qc = dict(order_id=order,item_id=b,checked=True)
    lab.request("production-quality",qc)
    assert card()["status"] == "ready" and lab.request("material",id=material)["stock"] == 100
    print("OK B2 · received 2.5/3 g once, automatic reserve, task pause, approved 0.4 g once, 0.1 g on hand")

    update = mesh_upload(admin, order, "case.stl", TRIANGLE.replace(b"vertex 1",b"vertex 2"))
    decision = dict(id=update["id"],decision="approved",existing_work_confirmed=True,note="Проверить повторно")
    lab.request("cad-decision",dict(decision,item_ids=[a]),expect=409)
    lab.request("cad-decision",dict(decision,item_ids=[b]))
    reopened = card()
    assert reopened["status"] == "quality" and not reopened["items"][1]["quality_checked_at"]
    assert reopened["items"][0]["quality_checked_at"] == original_card["items"][0]["quality_checked_at"]
    assert reopened["handoffs"] == original_card["handoffs"] and reopened["balance"] == 450000
    hand = dict(id=order,item_ids=[b],recipient="Представитель клиники",handed_on=day)
    admin.request("journal-handoff",hand,expect=409)
    lab.request("production-quality",qc)
    admin.request("journal-handoff",hand)
    final = card()
    assert final["status"] == "delivered" and final["balance"] == 900000 and len(final["handoffs"]) == 2
    assert lab.request("material",id=material)["stock"] == 100
    print("OK B3 · CAD update scoped to B, A unchanged, two receipts, 9000 total, no extra material use")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
