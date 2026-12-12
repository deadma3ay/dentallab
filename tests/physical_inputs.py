"""Physical and mixed journal orders on an isolated pilot. No real addresses."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner, tech, admin = [sign_in(f[k], f["password"]) for k in ("email", "technician", "administrator")]
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    if not owner.request("journal-quote", **scope)["allow_partial_handoff"]:
        owner.request("journal-policy", dict(clinic=f["clinic"], allow_partial_handoff=True))
    quote = admin.request("journal-quote", **scope)
    create = dict(scope, branch=f["branch"], teeth=["11"], shade="A2", due_on=day, kind="single",
                  source="physical", handover_mode="self", version=quote["version"])
    visit = dict(clinic=f["clinic"], branch=f["branch"], visit_date=day, contact="Стойка",
                 window_from="14:00", window_to="16:00")
    card = lambda order: admin.request("journal", id=order)
    tasks = lambda order: tech.request("production-queue", order=order)
    request = lambda rid: owner.request("logistics-item", id=rid)

    def start_visit(rid):
        owner.request("logistics-status", dict(id=rid, status="scheduled", courier="Тестовый курьер"))
        owner.request("logistics-status", dict(id=rid, status="on_way"))

    def collect(rid, *ids):
        owner.request("logistics-status", dict(id=rid, status="picked_up", shipment_ids=list(ids)))

    def accept(order, package):
        data = dict(id=order, shipment_id=package)
        key = str(uuid.uuid4())
        for _ in range(2):
            assert admin.request("journal-sample-accept", data, key=key)["shipment_id"] == package
        admin.request("journal-sample-accept", data, expect=409)

    def review(order, package, decision="approved", **extra):
        data = dict(id=order, shipment_id=package, decision=decision, checked=True, **extra)
        tech.request("journal-sample-review", data, expect=403)
        admin.request("journal-sample-review", dict(data, checked=False), expect=422)
        admin.request("journal-sample-review", data)
        admin.request("journal-sample-review", data, expect=409)

    admin.request("journal-create", create, expect=422)
    pickup = admin.request("logistics-new", dict(visit, kind="pickup", shipment_count=3))["id"]
    boxes = [s["id"] for s in request(pickup)["shipments"]]
    options = dict(clinic=f["clinic"], branch=f["branch"], pickup=pickup)
    assert [s["id"] for s in admin.request("journal-sample-options", **options)] == boxes
    branch2 = owner.request("clinic-branch", dict(clinic=f["clinic"], name="Другой "+uuid.uuid4().hex[:6], address="Тестовая, 1"))["id"]
    assert admin.request("journal-sample-options", **dict(options,branch=branch2)) == []
    plan = dict(mode="existing", shipment_ids=boxes[:2])
    admin.request("journal-create", dict(create, branch=branch2, samples=plan), expect=409)
    order = admin.request("journal-create", dict(create, samples=plan))["id"]
    admin.request("journal-create", dict(create, samples=plan), expect=409)
    other = admin.request("journal-create", dict(create, samples=dict(mode="existing", shipment_ids=boxes[2:])) )["id"]
    assert not admin.request("journal-sample-options", **options)
    assert len(request(pickup)["linked_samples"]) == 3
    assert {s["id"] for s in card(order)["samples"]} == set(boxes[:2])
    admin.request("journal-sample-accept", dict(id=other, shipment_id=boxes[0]), expect=409)
    assert not tasks(order)[0]["source_ready"]
    task = dict(order_id=order, id=tasks(order)[0]["id"])
    unrelated = owner.request("logistics-new",dict(visit,kind="pickup",order_id=order))["id"]
    start_visit(unrelated)
    collect(unrelated, request(unrelated)["shipments"][0]["id"])
    owner.request("logistics-status", dict(id=unrelated,status="completed"))
    assert not tasks(order)[0]["source_ready"]
    tech.request("production-start", task, expect=409)
    tech.request("production-finish", dict(task, minutes=5), expect=409)
    owner.request("production-quality",dict(order_id=order,item_id=card(order)["items"][0]["id"],checked=True),expect=409)
    start_visit(pickup)
    collect(pickup, boxes[0])
    admin.request("journal-sample-review",dict(id=order,shipment_id=boxes[0],decision="approved",checked=True),expect=409)
    accept(order, boxes[0])
    review(order, boxes[0])
    assert not tasks(order)[0]["source_ready"]
    collect(pickup, boxes[1], boxes[2])
    accept(other, boxes[2])
    review(other, boxes[2])
    assert tasks(other)[0]["source_ready"] and not tasks(order)[0]["source_ready"]
    accept(order, boxes[1])
    assert request(pickup)["status"] == "completed" and not tasks(order)[0]["source_ready"]
    review(order, boxes[1], "rejected", reason="Повреждение упаковки")
    assert card(order)["rejected_sample"] and not tasks(order)[0]["source_ready"]
    admin.request("journal-sample-replace",dict(id=order,shipment_id=boxes[1],
                                                samples=dict(mode="here",received_from="Курьер клиники")))
    last = next(s for s in card(order)["samples"] if s["local_intake"])
    assert last["received_at"] and not last["checked_at"] and not tasks(order)[0]["source_ready"]
    review(order, last["id"])
    assert tasks(order)[0]["source_ready"] and not card(order)["missing_sample"]
    tech.request("production-start", task)
    tech.request("production-finish", task)
    owner.request("production-quality",dict(order_id=order,checked=True))
    assert card(order)["command"] == "handoff"
    print("OK LG04 · two orders from one pickup, unrelated pickup blocked, receipt + review, rejected sample replaced")

    here = dict(mode="here",received_from="Тестовый сотрудник", shipment_count=2, positions=[[],[0],[0,1]])
    mixed = dict(create,teeth=["21","22","23"],input_kinds=["digital","physical","both"])
    admin.request("journal-create",dict(mixed,samples=dict(here,positions=[[],[],[1]])),expect=422)
    mid = admin.request("journal-create",dict(mixed,samples=here))["id"]
    places = [s["id"] for s in card(mid)["samples"]]
    flags = lambda: [t["source_ready"] for t in tasks(mid)]
    assert flags() == [False,False,False]
    review(mid, places[0])
    assert flags() == [False,True,False]
    work = dict(order_id=mid,id=tasks(mid)[1]["id"])
    tech.request("production-start",work)
    tech.request("production-finish",work)
    mixed_card = owner.request("journal", id=mid)
    assert mixed_card["command"] == "check-item" and mixed_card["awaiting_review"]
    assert [i["missing_sample"] for i in mixed_card["items"]] == [False,False,True]
    owner.request("production-quality",dict(order_id=mid,item_id=card(mid)["items"][1]["id"],checked=True))
    assert card(mid)["command"] == "handoff"
    hand = dict(id=mid,item_ids=[card(mid)["items"][1]["id"]],recipient="Представитель",handed_on=day)
    assert admin.request("journal-handoff",hand)["charged"] == 450000
    assert flags() == [False,False]
    owner.request("production-source",dict(order_id=mid,reference="Скан QA"))
    assert flags() == [True,False]
    review(mid,places[1])
    assert flags() == [True,True]
    print("OK mixed · separate inputs for scan, physical sample and both. Independent QC and handoff")
    remaining = [i["id"] for i in card(mid)["items"] if not i["handoff_id"]]
    owner.request("journal-cancel-remainder",dict(id=mid,item_ids=remaining,reason="Остаток не требуется"))
    assert card(mid)["command"] == "sample-return"
    assert owner.request("order",id=mid)["return_draft"]["sample_ids"] == [places[1]]
    out = admin.request("logistics-new",dict(visit,kind="return",order_id=mid))["id"]
    assert [s["return_sample_id"] for s in request(out)["shipments"]] == [places[1]]
    assert owner.request("journal",id=mid)["balance"] == 450000
    print("OK partial cancel · only the unshared sample goes back, handoff and debt remain")

    new = dict(visit,mode="collect",shipment_count=2)
    canceled = admin.request("journal-create",dict(create,samples=new))["id"]
    samples = card(canceled)["samples"]
    rid = samples[0]["request_id"]
    start_visit(rid)
    collect(rid, samples[0]["id"])
    owner.request("status",dict(id=canceled,status="canceled"))
    assert request(rid)["status"] == "picked_up" and len(request(rid)["shipments"]) == 1
    assert card(canceled)["samples"][1]["withdrawn_at"]
    returned = dict(visit,kind="return",order_id=canceled)
    admin.request("logistics-new",returned,expect=409)
    assert request(rid)["shipments"][0]["holder_name"] == "Тестовый курьер"
    accept(canceled,samples[0]["id"])
    assert card(canceled)["command"] == "sample-return"
    assert owner.request("order",id=canceled)["return_draft"]["sample_ids"] == [samples[0]["id"]]
    out = admin.request("logistics-new",returned)["id"]
    admin.request("logistics-new",returned,expect=409)
    box = request(out)["shipments"][0]
    assert box["return_sample_id"] == samples[0]["id"]
    owner.request("logistics-status",dict(id=out,status="scheduled",courier="Возврат"))
    owner.request("logistics-shipment-dispatch",dict(id=out,courier_id=None,courier="Возврат",shipment_ids=[box["id"]]))
    owner.request("logistics-status",dict(id=out,status="on_way"))
    owner.request("logistics-status",dict(id=out,status="completed",shipment_ids=[box["id"]]))
    assert card(canceled)["samples"][0]["return_state"] == "received"
    assert not tasks(canceled) and not owner.request("journal",id=canceled)["balance"]
    print("OK LG01 · partial collection, holder preserved, uncollected box withdrawn, exact return and no debt")


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
