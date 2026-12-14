"""Delete and cancel via the same isolated API used by the order menus."""
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from journal_shift import setup, toggle
from smoke import Client, ORIGIN
from supply_roles import sign_in


if __name__ == "__main__":
    assert ORIGIN == "https://dental.invalid"
    f = setup()
    toggle(f["lab"], False)
    owner, admin = [sign_in(f[k], f["password"]) for k in ("email", "administrator")]
    clinic = Client()
    clinic.register("Клиника", owner.request("invite", {"id": f["clinic"]})["token"], f["password"])
    due = (datetime.now(ZoneInfo("Asia/Yekaterinburg")).date() + timedelta(days=2)).isoformat()

    def create(title):
        return admin.request("new-order", dict(title=title, clinic=f["clinic"], branch=f["branch"],
            doctor_id=f["doctors"][0], source="digital", priority="normal", due_on=due,
            items=[dict(catalog_id=f["catalog"], quantity=1, teeth="11", shade="A2")]))

    first = create("Ошибочный наряд")
    target = {"id": first["id"]}
    card = admin.request("order", **target)
    assert card["can_delete"]
    clinic.request("order-delete", target, expect=403)
    admin.request("order-cancel", dict(target, reason="Создали по ошибке"))
    canceled = admin.request("order", **target)
    assert canceled["status"] == "canceled" and canceled["can_delete"] and not canceled["can_cancel"]
    row, = admin.request("orders", status="canceled", q="Ошибочный наряд")["rows"]
    assert row["can_delete"] and not row["can_cancel"]
    admin.request("order-delete", target)
    admin.request("order", expect=404, **target)
    second = create("Наряд на отмену")
    target = {"id": second["id"]}
    assert admin.request("order", **target)["number"] > card["number"]
    material = owner.request("material",dict(name="Учебный материал",sku="DEL-QA",unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=material,quantity="2",unit_cost="100",note="Учебный приход"))
    technician = sign_in(f["technician"],f["password"]).session()["id"]
    owner.request("production-template",dict(id=f["catalog"],steps=[dict(name="Обработка",technician_id=technician,
        minutes=10,material_id=material,quantity="1")]))
    owner.request("status", dict(target, status="accepted"))
    assert owner.request("material",id=material)["reserved"]==1000
    assert not owner.request("order", **target)["can_delete"]
    owner.request("order-delete", target, expect=409)
    admin.request("order-cancel", dict(target, reason="Дубликат"), expect=403)
    owner.request("order-cancel", dict(target, reason=" "), expect=422)
    owner.request("order-cancel", dict(target, reason="Дубликат"))
    assert owner.request("material",id=material)["reserved"]==0
    order = owner.request("order", **target)
    assert order["status"] == "canceled" and order["history"][0]["cancellation_reason"] == "Дубликат"
    assert not order["can_cancel"] and not order["can_delete"]
    owner.request("order-delete", target, expect=409)
    toggle(f["lab"], True)
    assert owner.request("journal", **target)["cancellation_reason"] == "Дубликат"
    print("OK delete, preserved number, permissions, cancel with reason and journal history")
