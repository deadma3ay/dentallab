"""Only assigned tasks can be retrieved by the codes printed on a case, unit or package."""
from datetime import datetime
import json
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import Client, ORIGIN


def exercise(f):
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner, tech, admin = [sign_in(f[k],f["password"]) for k in ("email","technician","administrator")]
    other = Client()
    other.register("QA другой техник",owner.request("invite-technician",{})["token"],f["password"])
    scope = dict(clinic=f["clinic"], catalog_id=f["catalog"], doctor_id=f["doctors"][0])
    quote = admin.request("journal-quote",**scope)
    create = dict(scope,branch=f["branch"],version=quote["version"],kind="single",source="physical",
        handover_mode="self",teeth=["11","12"],due_on=day,shade="A2",samples=dict(mode="here",
        received_from="Регистратура",shipment_count=2,shipment_contents=["Слепок 11","Модель 12"],positions=[[0],[1]]))
    order = admin.request("journal-create",create)["id"]
    card = admin.request("journal",id=order)
    tag = card["case_code"]
    boxes = card["samples"]
    ids = [i["id"] for i in card["items"]]
    admin.request("journal-sample-review",dict(id=order,shipment_id=boxes[0]["id"],decision="approved",checked=True))
    queue = lambda code: tech.request("production-queue",tag=code)
    assert [t["item_id"] for t in queue(str(card["number"]))] == [int(i) for i in ids]
    assert [t["item_teeth"] for t in queue(tag)] == ["11","12"]
    assert not queue("https://example.test/unknown") and not queue(tag+"-I9999999999999999999")
    assert not queue("000012")
    for n in (0,1):
        for value in (tag+"-I"+ids[n], "DLP-"+boxes[n]["id"].replace("-","").upper()):
            task, = queue(value)
            assert str(task["item_id"]) == ids[n] and task["source_ready"] == (n==0)
            assert not other.request("production-queue",tag=value)
            assert not any(field in task for field in ("billing_rate","price","unit_price","labor_cost_hour"))
            if n==1:
                tech.request("production-start",dict(order_id=order,id=task["id"]),expect=409)
    issue = admin.request("document-preview",id=order,kind="work_order")
    snapshot = issue["snapshot"]
    assert snapshot["tag"] == tag and all(t["assignee"] for t in snapshot["operations"])
    assert sorted(c["tooth"] for arch in snapshot["arches"] for c in arch if c["selected"]) == [11,12]
    assert all(key not in json.dumps(snapshot) for key in ("price","billing_rate","total","amount"))
    body = dict(id=order,kind="work_order",preview_hash=issue["preview_hash"])
    paper = admin.request("issue",body)["id"]
    assert admin.request("issue",body)["id"] == paper
    assert [i["id"] for i in admin.request("journal",id=order)["items"]] == ids
    with admin.http.open(ORIGIN+"/api.php?action=pdf&id="+paper,timeout=20) as response:
        pdf = response.read()
        assert pdf.startswith(b"%PDF-")
    print("OK assigned labels · case, number, individual items, two packages, access denial, blocked task, stable technical PDF")
    return dict(order=order,tag=tag,request=boxes[0]["request_id"],units=ids,document=paper),pdf


if __name__ == "__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"], False)
