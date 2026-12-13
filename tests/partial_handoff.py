"""One lab, two separate pickups, independent acts and one final invoice."""
import uuid
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import ORIGIN


def exercise(f):
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    now = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    today = now.isoformat()
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    policy = dict(clinic=f["clinic"], allow_partial_handoff=True)
    old = admin.request("journal-quote", **scope)
    assert not old["allow_partial_handoff"]
    admin.request("journal-policy", policy, expect=403)
    owner.request("journal-policy", policy)
    create = dict(scope, branch=f["branch"], teeth=["11", "12"], shade="A2", due_on=today,
                  kind="single", source="digital", handover_mode="self", version=old["version"])
    admin.request("journal-create", create, expect=409)
    create["version"] = admin.request("journal-quote", **scope)["version"]
    order = admin.request("journal-create", create)["id"]
    bridge = admin.request("journal-create", dict(create, kind="bridge"))["id"]
    assert len(owner.request("journal", id=bridge)["items"]) == 1
    owner.request("journal-policy", dict(policy, allow_partial_handoff=False))
    read = lambda: owner.request("journal", id=order)
    card = read()
    assert card["allow_partial_handoff"] and card["total"] == 900000
    items = [i["id"] for i in card["items"]]
    owner.request("production-source", dict(order_id=order, reference="SCAN-TEST"))
    tasks = tech.request("production-queue", order=order)
    assert len(tasks) == 2

    def finish(index):
        task = dict(order_id=order, id=tasks[index]["id"])
        tech.request("production-start", task)
        tech.request("production-finish", task)
        assert read()["command"] == "check-item"
        owner.request("production-quality", dict(order_id=order, checked=True, item_id=items[index]))

    def issue(receipt, tooth):
        params = dict(id=order, kind="act", handoff_id=receipt)
        draft = admin.request("document-preview", **params)
        assert draft["total"] == 450000 and len(draft["snapshot"]["items"]) == 1
        assert draft["snapshot"]["items"][0]["name"].endswith(tooth)
        assert draft["snapshot"]["handoff"]["id"] == receipt
        admin.request("issue", dict(params, preview_hash="f"*64), expect=409)
        doc = admin.request("issue", dict(params, preview_hash=draft["preview_hash"]))["id"]
        assert admin.request("issue", params)["id"] == doc
        with owner.http.open(ORIGIN+"/api.php?action=pdf&id="+doc, timeout=15) as result:
            assert result.read().startswith(b"%PDF")
        return doc

    def actions(user):
        return {r["id"]:r["command"] for r in user.request("journal",filter="attention")["rows"]}

    assert order not in actions(admin)
    finish(0)
    assert actions(admin)[order]=="handoff"
    assert read()["command"] == "handoff"
    hand = dict(id=order, item_ids=items[:1], recipient="Получатель А", handed_on=today)
    admin.request("journal-handoff", dict(hand, item_ids=items), expect=409)
    admin.request("journal-handoff", dict(hand, item_ids=items[:1]*2), expect=422)
    admin.request("journal-handoff", dict(hand, handed_on=(now-timedelta(days=1)).isoformat()), expect=422)
    admin.request("journal-handoff", dict(hand, item_ids=["99999999"]), expect=409)
    tech.request("journal-handoff", hand, expect=403)
    assert not read()["handoffs"]
    key = str(uuid.uuid4())
    a = admin.request("journal-handoff", hand, key=key)
    assert a["charged"] == 450000 and not a["complete"] and a == admin.request("journal-handoff", hand, key=key)
    admin.request("journal-handoff", hand, expect=409)
    admin.request("journal-handoff", dict(hand, item_ids=items[1:]), expect=409)
    part = read()
    assert part["handed_count"] == 1 and part["active"] and part["balance"] == 450000
    assert len(tech.request("production-queue", order=order)) == 1 and part["due_on"] == today
    assert "balance" not in admin.request("journal", id=order)
    owner.request("status", dict(id=order, status="canceled"), expect=409)
    owner.request("issue", dict(id=order, kind="invoice"), expect=409)
    owner.request("document-preview", id=order, kind="invoice", expect=409)
    admin.request("document-preview", id=bridge, kind="act", handoff_id=a["handoff_id"], expect=409)
    first = issue(a["handoff_id"], "11")
    pay = dict(id=order, amount="3000", reference="TEST-"+order, received_on=today)
    owner.request("journal-payment", dict(pay, amount="4600"), expect=409)
    owner.request("journal-payment", pay)
    owner.request("journal-payment", pay)
    assert read()["balance"] == 150000
    print("OK partial · one crown received, 4500 charged, 3000 paid, one open task, 1500 due")
    finish(1)
    b = admin.request("journal-handoff", dict(hand, item_ids=items[1:], recipient="Получатель Б"))
    assert b["complete"] and b["charged"] == 450000 and b["handoff_id"] != a["handoff_id"]
    assert read()["status"] == "delivered" and read()["balance"] == 600000
    second = issue(b["handoff_id"], "12")
    assert first != second
    admin.request("document-preview", id=order, kind="act", expect=409)
    owner.request("issue", dict(id=order, kind="invoice", with_act=True), expect=409)
    preview = owner.request("document-preview", id=order, kind="invoice")
    assert preview["total"] == 900000 and len(preview["snapshot"]["items"]) == 2
    inv = owner.request("issue", dict(id=order, kind="invoice", preview_hash=preview["preview_hash"]))["id"]
    doc = owner.request("document", id=inv)
    assert len(doc["payments"]) == 1 and {r["id"] for r in doc["related"]} == {first, second}
    assert read()["balance"] == 600000 and owner.request("journal", filter="debt")["count"] == 1
    settlement = owner.request("reconciliation", clinic=f["clinic"], to=today, **{"from": today})
    assert int(settlement["closing"]) == 600000 and len([r for r in settlement["rows"] if r["kind"] == "handoff"]) == 2
    assert actions(owner)[order]=="payment" and order not in actions(admin)
    limited=admin.request("document",id=inv)
    assert limited["total"]==900000 and not limited["can_view_payments"] and not limited["payments"]
    assert not set(limited).intersection({"applied_paid","refundable","order_allocations","advance_moves","payment_transfers","payment_refunds"})
    registry=admin.request("documents",kind="invoice")
    assert not registry["can_view_payments"] and len(registry["rows"])==1
    assert "paid" not in registry["rows"][0] and "payment_state" not in registry["rows"][0]
    admin.request("documents",payment="partial",expect=403)
    admin.request("documents",finance="1",expect=403)
    print("PASS reception sees the invoice, not receipts or balances. Filter and finance restricted.")
    key=str(uuid.uuid4())
    final=dict(id=inv,amount="6000",reference="TEST-FINAL-"+order)
    owner.request("payment",final,key=key)
    owner.request("payment",final,key=key)
    assert read()["balance"]==0 and order not in actions(owner)
    assert len(owner.request("document",id=inv)["payments"])==2
    print("OK two handoffs · 2 acts, 1 invoice, 2 charges, partial 3000 then 6000, scoped actions, no duplicate")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
