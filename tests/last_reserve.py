"""T06. Two assigned technicians, one remaining half gram, then a late delivery."""
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier
from uuid import uuid4

from journal_shift import setup, toggle
from smoke import Client, ORIGIN
from supply_roles import sign_in


def fixture():
    assert ORIGIN == "https://dental.invalid"
    f = setup()
    toggle(f["lab"], False)
    owner, one = (sign_in(f[k], f["password"]) for k in ("email", "technician"))
    two = Client()
    two.register("Второй техник", owner.request("invite-technician", {})["token"], f["password"])
    owner.request("production-reserve-allowance", dict(allowance=25))
    mid = owner.request("material", dict(name="Керамика", sku="C-01", unit="г", minimum="0", target="0"))["id"]
    for lot, qty in (("KA-1", "2.5"), ("KA-2", "2")):
        owner.request("stock-receipt", dict(material=mid, quantity=qty, unit_cost="100", lot=lot, note="Приход"))
    owner.request("production-template", dict(id=f["catalog"], steps=[
        dict(name="Обработка", material_id=mid, quantity="2", minutes=10, assignee="Техник")]))

    def prepare(tech, tooth):
        order = owner.request("new-order", dict(title="Коронка " + tooth, clinic=f["clinic"], branch=f["branch"],
            doctor_id=f["doctors"][0], source="digital", due_on="2032-01-20", priority="normal",
            items=[dict(catalog_id=f["catalog"], quantity=1, teeth=tooth, shade="A2")]))["id"]
        owner.request("status", dict(id=order, status="accepted"))
        owner.request("production-source", dict(order_id=order, reference="SCAN-" + tooth))
        task, = owner.request("order", id=order)["tasks"]
        cmd = dict(id=task["id"], order_id=order)
        owner.request("production-assign", dict(cmd, technician_id=tech.session()["id"]))
        tech.request("production-start", cmd)
        return cmd

    clients = [one, two]
    jobs = [prepare(one, "11"), prepare(two, "12")]
    stock = owner.request("material", id=mid)
    assert (stock["stock"], stock["reserved"]) == (4500, 4000)
    keys = [str(uuid4()), str(uuid4())]
    gate = Barrier(2, timeout=12)

    def ask(i):
        payload = dict(jobs[i], material_revision=0, material_id=mid, quantity="0.5", reason="Повторная обработка")
        gate.wait()
        return clients[i].request("production-reserve-request", payload, key=keys[i])

    with ThreadPoolExecutor(max_workers=2) as pool:
        results = list(pool.map(ask, [0, 1]))
        assert all(r["status"] == "approved" for r in results) and results[0]["id"] != results[1]["id"]
        assert results == list(pool.map(ask, [1, 0]))[::-1]
    tasks = [c.request("production-queue") for c in clients]
    assert all(len(rows) == 1 and rows[0]["id"] == jobs[i]["id"] for i, rows in enumerate(tasks))
    totals = [rows[0]["reserved_quantity"] for rows in tasks]
    assert sorted(totals) == [2000, 2500], totals
    for i, (task,) in enumerate(tasks):
        assert task["required_quantity"] == 2500 and int(task["material_revision"]) == 1
        assert task["reserve_request"]["id"] == results[i]["id"]
        assert all("unit_cost" not in lot for lot in task["available_lots"])
    stock = owner.request("material", id=mid)
    assert stock["reserved"] == stock["stock"] == sum(totals)
    assert sorted(int(m["quantity"]) for m in stock["movements"] if m["kind"] == "reserve") == [500, 2000, 2000]
    winner, waiting = totals.index(2500), totals.index(2000)
    users = dict(email=owner, winner=clients[winner], waiting=clients[waiting])
    state = dict(material=mid, winner=jobs[winner], waiting=jobs[waiting],
                 lots={r["label"]: r["id"] for r in stock["lots"]})
    clients[waiting].request("production-finish", dict(jobs[waiting], material_revision=1, minutes=10,
        quantity="2.5", lot_usage=[dict(lot_id=state["lots"]["KA-1"], quantity="2.5")]), expect=409)
    print("PASS T06 two concurrent requests and replay, 4.5 reserved of 4.5, 0.5 waiting, overuse refused", flush=True)
    return users, state


def advance(users, state, action):
    owner, mid = users["email"], state["material"]
    if action == "consume":
        finish = dict(state["winner"], material_revision=1, minutes=10, quantity="2.5",
                      lot_usage=[dict(lot_id=state["lots"]["KA-1"], quantity="2.5")])
        key = str(uuid4())
        first = users["winner"].request("production-finish", finish, key=key)
        assert users["winner"].request("production-finish", finish, key=key) == first
        task, = users["waiting"].request("production-queue")
        assert [lot["label"] for lot in task["available_lots"]] == ["KA-2"]
        assert task["reserved_quantity"] == 2000
    elif action == "deliver":
        receipt = dict(material=mid, quantity="0.5", unit_cost="100", lot="KA-3", note="Допоставка")
        key = str(uuid4())
        first = owner.request("stock-receipt", receipt, key=key)
        assert owner.request("stock-receipt", receipt, key=key) == first
        task, = users["waiting"].request("production-queue")
        assert task["reserved_quantity"] == task["required_quantity"] == 2500
        notices = users["waiting"].request("notifications")["rows"]
        assert sum(n["type"] == "task_material_reserved" and n["reference_id"] == state["waiting"]["order_id"]
                   for n in notices) == 1
    elif action == "check":
        assert not users["waiting"].request("production-queue")
    else:
        raise ValueError(action)
    stock = owner.request("material", id=mid)
    assert stock["reserved"] == stock["stock"] == {"consume": 2000, "deliver": 2500, "check": 0}[action]
    if action == "check":
        for key, expected in (("winner", {"KA-1": 2500}), ("waiting", {"KA-2": 2000, "KA-3": 500})):
            card = owner.request("order", id=state[key]["order_id"])
            task, = card["tasks"]
            assert {r["label"]: int(r["quantity"]) for r in task["used_lots"]} == expected
            assert len(card["operations"]) == 1 and int(task["actual_quantity"]) == 2500
        print("PASS T06 delivery, notification, exact lots, two operations, 5 g consumed once", flush=True)
    return {"ok": True}


if __name__ == "__main__":
    users, case = fixture()
    advance(users, case, "consume")
    advance(users, case, "deliver")
    task, = users["waiting"].request("production-queue")
    lots = {lot["label"]: lot["id"] for lot in task["available_lots"]}
    users["waiting"].request("production-finish", dict(case["waiting"], material_revision=1, minutes=10,
        quantity="2.5", lot_usage=[dict(lot_id=lots["KA-2"], quantity="2"), dict(lot_id=lots["KA-3"], quantity="0.5")]))
    advance(users, case, "check")
