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
    from finance_shift import pdf_bytes
    before={i:pdf_bytes(owner,i) for i in (first,second,inv)}
    original=admin.request("document",id=first)
    edit=dict(id=first,revision=1,client=dict(address="Учебный переулок, 11"))
    key=str(uuid.uuid4())
    assert admin.request("document-revise",edit,key=key)==admin.request("document-revise",edit,key=key)
    admin.request("document-revise",edit,expect=409)
    revised=admin.request("document",id=first)
    old=admin.request("document",id=first,version=1)
    assert revised["revision"]==2 and revised["number"]==original["number"] and revised["total"]==450000
    assert old["archived"] and not old["editable"] and old["snapshot"]==original["snapshot"]
    assert revised["snapshot"]==dict(old["snapshot"],client=dict(old["snapshot"]["client"],**edit["client"]))
    assert admin.request("document-revise",dict(edit,revision=2))["revision"]==2
    assert pdf_bytes(owner,first+"&version=1")==before[first]!=pdf_bytes(owner,first)
    assert pdf_bytes(owner,second)==before[second] and pdf_bytes(owner,inv)==before[inv]
    assert owner.request("document",id=second)["snapshot"]["handoff"]["id"]==b["handoff_id"]
    assert doc["editable"] and registry["rows"][0]["editable"] and doc["snapshot"]["paid_before_issue"]==300000
    change=dict(id=inv,revision=1,seller=dict(bank_name="Учебный банк 2"))
    tech.request("document-revise",change,expect=403)
    admin.request("document-revise",change,expect=403)
    for field in ("items","discount","delivery","total","issued_on","pay_due_on","handoff_id","paid_before_issue"):
        owner.request("document-revise",{**change,field:None},expect=409)
    owner.request("document-revise",dict(change,seller=dict(bik="")),expect=409)
    owner.request("document-revise",change)
    updated=owner.request("document",id=inv)
    assert updated["snapshot"]==dict(doc["snapshot"],seller=dict(doc["snapshot"]["seller"],**change["seller"]))
    assert updated["revision"]==2 and updated["payments"]==doc["payments"] and updated["total"]==900000
    assert pdf_bytes(owner,inv+"&version=1")==before[inv]!=pdf_bytes(owner,inv)
    assert read()["balance"]==600000 and owner.request("settings")["bank_name"]!=change["seller"]["bank_name"]
    now_report=owner.request("reconciliation",clinic=f["clinic"],to=today,**{"from":today})
    assert now_report["rows"]==settlement["rows"] and int(now_report["closing"])==600000
    print("PASS isolated revisions: independent acts, preserved PDFs, locked financial data, 3000 paid, 6000 outstanding, unchanged reconciliation")
    key=str(uuid.uuid4())
    final=dict(id=inv,amount="6000",reference="TEST-FINAL-"+order)
    owner.request("payment",final,key=key)
    owner.request("payment",final,key=key)
    assert read()["balance"]==0 and order not in actions(owner)
    assert len(owner.request("document",id=inv)["payments"])==2
    print("OK two handoffs · 2 acts, 1 invoice, 2 charges, partial 3000 then 6000, scoped actions, no duplicate")


def stock_wait_fixture(f):
    """Only one of two teeth has a reserve. Neither desk user owns the stock wait."""
    from production_lots import receive
    from supply_roles import invite
    assert ORIGIN=="https://dental.invalid"
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner,admin,tech=users.values()
    _,store=invite(owner,"storekeeper",f["password"],uuid.uuid4().hex[:8])
    owner.request("order-wait-rule",dict(kind="stock",lead_id=store["id"],backup_id=owner.session()["id"],
        enabled=True,minutes=60,revision=0))
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    def create(mode,partial):
        sku="ZR-"+uuid.uuid4().hex[:6]
        mat=owner.request("material",dict(name="Цирконий "+sku,sku=sku,unit="г"))["id"]
        receive(owner,mat,"Смена","1","120")
        catalog=owner.request("catalog-item",dict(name="Коронка",sku="C-"+sku,unit="шт.",price="4500"))["id"]
        owner.request("production-template",dict(id=catalog,steps=[dict(name="Обработка",technician_id=tech.session()["id"],
            minutes=8,material_id=mat,quantity="1")]))
        scope=dict(clinic=f["clinic"],catalog_id=catalog,doctor_id=f["doctors"][0])
        quote=admin.request("journal-quote",**scope)
        if quote["allow_partial_handoff"]!=partial:
            owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=partial))
            quote=admin.request("journal-quote",**scope)
        order=admin.request("journal-create",dict(scope,version=quote["version"],kind="single",branch=f["branch"],
            teeth=["11","12"],shade="A2",due_on=today,handover_mode=mode,input_kinds=["digital","digital"]))["id"]
        owner.request("production-source",dict(order_id=order,reference="SCAN-"+sku))
        def attention(who,**params):
            page=who.request("journal",filter="attention",**params)
            return {r["id"]:r["command"] for r in page["rows"]}.get(order)
        row=owner.request("journal",id=order)
        assert row["wait"]["kind"]=="stock" and not row["wait"]["mine"]
        assert not attention(admin) and not attention(owner)
        first,second=tech.request("production-queue",order=order)
        assert first["reserved_quantity"]==1000 and not second["reserved_quantity"]
        tech.request("production-start",dict(order_id=order,id=second["id"]),expect=409)
        task=dict(order_id=order,id=first["id"])
        tech.request("production-start",task)
        tech.request("production-finish",dict(task,quantity="1",lot_usage=[dict(lot_id=first["available_lots"][0]["id"],quantity="1")]))
        assert not attention(admin)
        if not partial:
            assert not attention(owner)
            return order
        assert attention(owner)=="check-item", ("QA hidden by stock wait",owner.request("journal",id=order)["command"])
        assert owner.request("journal",id=order)["check_teeth"]=="11"
        item=row["items"][0]["id"]
        owner.request("production-quality",dict(order_id=order,item_id=item,checked=True))
        expected="handoff" if mode=="self" else "delivery"
        assert attention(admin)==attention(owner)==expected, ("Handoff hidden",mode)
        ready=admin.request("journal",id=order)
        assert ready["available_teeth"]=="11" and ready["available_total"]==450000 and ready["total"]==900000
        for who in (owner,admin):
            ordinary={r["id"]:r for r in who.request("orders",status="attention")["rows"]}
            assert order in ordinary and ordinary[order]["office_action"]==expected, ("Ordinary handoff missing",mode)
            assert ordinary[order]["office_ready"]==dict(teeth="11",amount=450000,count=1,partial=True)
        assert attention(admin,wait="stock")==expected and not attention(admin,wait="mine")
        assert not attention(owner,wait="mine")
        assert not owner.request("journal",id=order)["balance"]
        return order
    return users,create


def independent_steps(f):
    users,create=stock_wait_fixture(f)
    owner,admin=users["email"],users["administrator"]
    order=create("self",True)
    owner.request("production-pause",dict(id=order,reason="Проверка комплекта"))
    assert not admin.request("journal",filter="attention",wait="stock")["count"]
    assert order not in [r["id"] for r in admin.request("orders",status="attention")["rows"]]
    owner.request("production-resume",dict(id=order))
    card=admin.request("journal",id=order)
    assert card["command"]=="handoff" and card["available_count"]==1 and "balance" not in card
    hand=dict(id=order,recipient="Получатель",handed_on=card["today"])
    first,second=[i["id"] for i in card["items"]]
    admin.request("journal-handoff",dict(hand,item_ids=[second]),expect=409)
    result=admin.request("journal-handoff",dict(hand,item_ids=[first]))
    assert result["charged"]==450000 and not result["complete"]
    assert admin.request("journal",filter="attention",wait="stock")["rows"][0]["next_action"]=="Оформить акт"
    params=dict(id=order,kind="act",handoff_id=result["handoff_id"])
    preview=admin.request("document-preview",**params)
    admin.request("issue",dict(params,preview_hash=preview["preview_hash"]))
    assert not admin.request("journal",filter="attention",wait="stock")["count"]
    assert owner.request("journal",id=order)["balance"]==450000
    delivery=create("delivery",True)
    whole=create("self",False)
    assert whole not in [r["id"] for r in admin.request("orders",status="attention")["rows"]]
    page=admin.request("journal",filter="attention",wait="stock")
    assert [r["id"] for r in page["rows"]]==[delivery] and page["count"]==1
    assert len(admin.request("order",id=delivery)["delivery_positions"])==1
    assert admin.request("journal",id=whole)["available_count"]==0
    print("PASS independent QC, pickup and delivery while stock waits for another tooth, pause, whole-set rule and one act")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
        independent_steps(f)
    finally:
        toggle(f["lab"], False)
