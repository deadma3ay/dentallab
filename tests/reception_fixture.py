"""Disposable lab for the UX 3.2 reception walkthrough."""
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup
from supply_roles import sign_in


def fixture():
    f=setup()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner=users["email"]
    admin=users["administrator"]
    item=f["catalog"]
    admin.request("dashboard",expect=403)
    admin.request("journal",filter="debt",expect=403)
    admin.request("catalog",id=item,expect=403)
    admin.request("catalog-active",dict(id=item,active=False),expect=403)
    users["technician"].request("catalog",work=item,expect=403)
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    for title,rate in [("Апрель",4500),("Дентал Парк",4300)]:
        clinic=owner.request("clinic",dict(name=title))["id"]
        branch=owner.request("clinic-branch",dict(clinic=clinic,name="Основной",address="Тестовая, 7"))["id"]
        doctor=owner.request("clinic-doctor",dict(clinic=clinic,name="Иванова"))["id"]
        if rate!=4500:
            current=owner.request("catalog",id=item,clinic=clinic)
            owner.request("clinic-catalog-price",dict(clinic=clinic,item=item,price=str(rate),
                tariff_revision=current["tariff_revision"],contract_revision=current["contract_revision"]))
        price,=admin.request("catalog",work=item,clinic=clinic,portal="1")["rows"]
        assert price["price"]==rate*100 and "production_template" not in price and "clinic_price" not in price
        base=dict(clinic=clinic,catalog_id=item,doctor_id=doctor)
        quote=admin.request("journal-quote",**base)
        assert price["price"]==quote["price"]
        for _ in range(8):
            created=admin.request("journal-create",dict(base,branch=branch,teeth=["11","12"],shade="A2",due_on=day,
                kind="single",source="digital",handover_mode="self",version=quote["version"]))
    # Digital sources still need the owner's review, not a reception action.
    assert admin.request("journal",filter="attention")["count"]==0
    assert owner.request("journal",filter="attention")["count"]==16
    rows=admin.request("journal")["rows"]
    assert len(rows)==16 and all("balance" not in r and "charged" not in r for r in rows)
    return users,dict(last=created["id"])
