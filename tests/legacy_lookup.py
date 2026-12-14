"""Two transferred orders with identical old numbers, only in a disposable cluster."""
import base64
from journal_shift import setup
from resume_order import prepare, sample, load_batch
from smoke import Client, owner_token
from supply_roles import sign_in


def fixture():
    f = setup()
    owner = prepare(f)
    admin = sign_in(f["administrator"], f["password"])
    tech = sign_in(f["technician"], f["password"])
    step = dict(key="T-04", technician_id=tech.session()["id"], due_on=f["step"])
    work = dict(key="I-02", catalog_id=f["bridge"], kind="bridge", teeth=["14","15","16"],
                shade="A2", source="digital", steps=[dict(key="T-05"),step])
    visit = dict(key="F-02", operation="T-04", visit_date=f["fitting"], window_from="10:00",
                 window_to="11:00", mode="digital", contact="Тестовый врач")

    def transfer(batch, clinic, branch, doctor):
        cmd = dict(batch=batch, key="O-02", clinic=clinic, branch=branch, doctor_id=doctor,
                   handover_mode="self", due_on=f["due"], works=[work], visits=[visit],
                   reason="Проверена история наряда")
        version = owner.request("trial-resume-preview", cmd)["version"]
        row = owner.request("trial-resume-confirm", dict(cmd, version=version, verified=True))
        owner.request("trial-rollback", dict(number=batch))
        return row["id"]

    first = transfer(f["batch"], f["clinic"], f["branch"], f["doctors"][0])
    clinic = owner.request("clinic", dict(name="Клиника «Север»"))["id"]
    branch = owner.request("clinic-branch", dict(clinic=clinic, name="Северный", address="Тестовая, 2"))["id"]
    doctor = owner.request("clinic-doctor", dict(clinic=clinic, name="Миронов"))["id"]
    data = sample(owner, clinic)
    raw = base64.b64decode(data["file"]).replace(b"2025-", b"2024-").replace(b"DL-018", b"DL-042")
    data.update(organization="LAB-02",as_of="2024-04-30",file=base64.b64encode(raw).decode())
    second = transfer(load_batch(owner, data), clinic, branch, doctor)
    buyer = Client()
    buyer.register("Клиника", owner.request("invite", dict(id=f["clinic"], clinic_doctor_id="clinic"))["token"], f["password"])
    other = Client()
    other.register("Отдельная лаборатория", owner_token(), f["password"])
    for who in (owner, admin):
        for endpoint, opts in (("journal",dict(filter="all")), ("orders",dict(status="all"))):
            for term in ("0018","старый № 0018","Прежний № 0018","o-02"):
                result = who.request(endpoint,q=term,**opts)
                assert result["count"] == 2, (endpoint, term, result["count"])
                assert {(r["id"],r["legacy_number"],r["prior_case"],r["legacy_year"]) for r in result["rows"]} == {
                    (first,"0018","DL-018","2025"),(second,"0018","DL-042","2024")}
            for term, expected in (("DL-042",second), ("dl-018",first), ("№ 1",first)):
                row, = who.request(endpoint,q=term,**opts)["rows"]
                assert row["id"] == expected
            assert not who.request(endpoint,q="прежний № 18",**opts)["count"]
        row, = who.request("orders",q="0018",clinic=clinic)["rows"]
        assert row["id"] == second
    own, = buyer.request("orders",q="0018")["rows"]
    assert own["id"] == first and not {"prior_case","legacy_year","legacy_number"} & own.keys()
    for term in ("старый № 0018","DL-018","DL-042","O-02"):
        assert not buyer.request("orders",q=term)["count"]
        assert not other.request("orders",q=term)["count"]
    print("PASS old 0018 in two clinics and years, case codes, exact number, rollback, clinic and lab isolation", flush=True)
    return {"email":owner,"administrator":admin},dict(first=first,second=second)


if __name__=="__main__":
    fixture()
