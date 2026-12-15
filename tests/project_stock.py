"""T03/T04. Only a disposable database, no clinic files or external notifications."""
from datetime import datetime
from uuid import uuid4
from zoneinfo import ZoneInfo

from journal_shift import setup
from smoke import ORIGIN
from supply_roles import sign_in


def fixture():
    assert ORIGIN == "https://dental.invalid"
    f = setup()
    users = {k: sign_in(f[k], f["password"]) for k in ("email", "administrator", "technician")}
    owner, admin, tech = users.values()
    def material(sku, name, unit):
        mid = owner.request("material", dict(name=name, sku=sku, unit=unit, minimum="0", target="0"))["id"]
        owner.request("stock-receipt", dict(material=mid, quantity="5", unit_cost="100", lot=sku, note="Приход"))
        return mid
    ceramic = material("ZR-02", "Диоксид циркония", "г")
    liquid = material("A2-15", "Краситель A2", "мл")
    code = owner.request("piecework-code", dict(code="PREP", title="Подготовка", basis="order", dispatch="scan"))["id"]
    prep = dict(name="Подготовка", minutes=5, work_code_id=code, material_id=liquid, quantity="0.1")
    milling = dict(name="Обработка", minutes=10, material_id=ceramic, quantity="0.375",
                   extra_materials=[dict(material_id=liquid, quantity="0.2")])
    owner.request("production-template", dict(id=f["catalog"], steps=[prep, milling]))
    def other(sku, name, steps):
        key = owner.request("catalog-item", dict(sku=sku, name=name, unit="шт.", price="2500"))["id"]
        owner.request("production-template", dict(id=key, steps=steps))
        return key
    alt = other("ALT", "Другая подготовка", [dict(prep, quantity="0.5"), milling])
    other("HAND", "Ручная работа", [dict(name="Обработка", minutes=10)])
    record = dict(guid=str(uuid4()), clinic=f["clinic"], source_hash="a"*64, technician_id=tech.session()["id"],
                  teeth=[dict(tooth=n,type="AnatomicCrown",shade="A2",material="Zr") for n in ("11","12","21")])
    pid = admin.request("dental-project-submit", record)["id"]
    for _ in range(2):
        assert admin.request("dental-project-submit", record, key=str(uuid4())) == dict(id=pid, duplicate=True)
    assert len([n for n in tech.request("notifications")["rows"] if n["target"]=="dental_project"]) == 1
    assert len(tech.request("dental-projects")["rows"]) == 1
    return users, dict(id=pid, record=record, ceramic=ceramic, liquid=liquid, catalog=f["catalog"], alt=alt,
                       branch=f["branch"], doctor=f["doctors"][0])


def exercise():
    users, f = fixture()
    owner, admin, tech = users.values()
    pid = f["id"]
    items = {i["id"]:i for i in tech.request("dental-projects",focus=pid)["catalog"]}
    plan = items[f["catalog"]]["stock_plan"]
    assert [(s["sku"],s["unit"],s["quantity"],bool(s["batch"])) for s in plan] == [
        ("A2-15","мл",100,True), ("ZR-02","г",375,False), ("A2-15","мл",200,False)]
    assert all(set(s)=={"sku","name","unit","batch","quantity"} for s in plan)
    assert all(not (set(i)&{"price","production_template","billing_rate","stock","reserved"}) for i in items.values())
    def balances():
        return [(m["stock"],m["reserved"]) for m in (owner.request("material",id=f[k]) for k in ("ceramic","liquid"))]
    original = [(5000,0),(5000,0)]
    assert balances()==original
    def work(key, teeth):
        return dict(catalog_id=key, teeth=teeth, production_revision=items[key]["production_revision"],stock_plan=[])
    bridge = work(f["catalog"], ["11","12"])
    single = work(f["catalog"], ["21"])
    decision = dict(id=pid, decision="approved", confirmed=True, works=[bridge,single])
    tech.request("dental-project-review",dict(decision,works=[bridge,work(f["alt"],["21"])]),expect=409)
    tech.request("dental-project-review",decision)
    assert balances()==original
    def mapping(pid):
        return admin.request("dental-projects",focus=pid)["rows"][0]["mapping"]
    assert all(w["stock_plan"]==plan and "stock_plan" not in w["item"] and "preparation" not in w["item"] for w in mapping(pid))
    print("PASS three imports, one project and notification, incompatible preparation blocked, trusted stock snapshot")
    scope = dict(clinic=f["record"]["clinic"],doctor_id=f["doctor"])
    quote = admin.request("journal-quote",**scope,catalog_id=f["catalog"])
    works = [dict(catalog_id=f["catalog"],teeth=w["teeth"],kind=w["kind"],input_kinds=["digital"],
                  version=quote["version"],material="Zr",shade="A2") for w in mapping(pid)]
    order = dict(scope,project_id=pid,branch=f["branch"],handover_mode="self",works=works,
                 due_on=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat())
    update = dict(f["record"],source_hash="b"*64,previous=pid,state="approved",confirmed=True)
    new = admin.request("dental-project-submit",update)["id"]
    admin.request("journal-create",order,expect=409)
    tech.request("dental-project-review",dict(decision,id=new))
    draft = admin.request("dental-project-open",dict(id=new,draft_revision=None))
    assert balances()==original
    assert "stock_plan" not in str(admin.request("journal-draft")["body"])
    order.update(project_id=new)
    oid = admin.request("journal-create",dict(order,draft_revision=draft["revision"]))["id"]
    admin.request("journal-create",order,expect=409)
    assert len(admin.request("journal")["rows"])==1
    assert len(owner.request("order",id=oid)["tasks"])==3
    assert balances()==[(5000,1125),(5000,700)],balances()
    later=admin.request("dental-project-submit",dict(update,source_hash="c"*64,previous=new))["id"]
    tech.request("dental-project-review",dict(decision,id=later,note="Проверена новая версия"))
    assert balances()==[(5000,1125),(5000,700)]
    print("PASS previous approval invalid, draft without reserve, bridge plus crown and one preparation, no write-off or duplicate reserve")


if __name__=="__main__":
    exercise()
