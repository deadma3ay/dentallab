"""External identifiers do not replace lab codes. Duplicate confirmation is bound to the current cases."""
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    admin,owner,tech=[sign_in(f[k],f["password"]) for k in ("administrator","email","technician")]
    clinic=f["clinic"]
    tag=uuid.uuid4().hex[:6]
    reference="ЛБ-007 "+tag
    variant=" № лб-007  "+tag.upper()+" "
    lookup=dict(clinic=clinic,reference=variant)
    tech.request("journal-reference",expect=403,**lookup)
    admin.request("journal-reference",clinic=str(uuid.uuid4()),reference=reference,expect=404)
    for bad in ("A"*81,"№ ","A\nB"):
        admin.request("journal-reference",clinic=clinic,reference=bad,expect=422)
    assert not admin.request("journal-reference",**lookup)["matches"]
    scope=dict(clinic=clinic,catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    quote=admin.request("journal-quote",**scope)
    submit=dict(scope,branch=f["branch"],version=quote["version"],kind="single",handover_mode="self",
                teeth=["11"],due_on=day,shade="A2",input_kinds=["digital"],reference=reference)
    first=owner.request("journal-create",submit)
    check=admin.request("journal-reference",**lookup)
    assert [row["id"] for row in check["matches"]]==[first["id"]]
    other=owner.request("clinic",dict(name="QA "+tag))["id"]
    assert not admin.request("journal-reference",clinic=other,reference=reference)["matches"]
    assert not admin.request("journal-reference",clinic=clinic,reference=reference.replace("007","7"))["matches"]
    draft=admin.request("journal-draft-save",dict(body=dict(clinic=clinic,reference=reference,reference_confirmation="do not persist")))
    body=admin.request("journal-draft")["body"]
    assert body["reference"]==reference and "reference_confirmation" not in body
    confirm=dict(submit,reference=variant,draft_revision=draft["revision"])
    admin.request("journal-create",confirm,expect=409)
    admin.request("journal-create",dict(confirm,reference_confirmation="wrong"),expect=409)
    second=owner.request("journal-create",dict(submit,reference=variant,reference_confirmation=check["confirmation"]))
    admin.request("journal-create",dict(confirm,reference_confirmation=check["confirmation"]),expect=409)
    assert admin.request("journal-draft")["revision"]==draft["revision"]
    check=admin.request("journal-reference",**lookup)
    assert [row["id"] for row in check["matches"]]==[second["id"],first["id"]]
    key=str(uuid.uuid4())
    confirm.update(reference_confirmation=check["confirmation"])
    third=admin.request("journal-create",confirm,key=key)
    assert third==admin.request("journal-create",confirm,key=key)
    assert len({x["case_code"] for x in (first,second,third)})==3
    assert admin.request("journal",filter="all",q=variant)["count"]==3
    assert admin.request("journal",filter="all",q=first["case_code"])["count"]==1
    row=admin.request("journal",id=third["id"])
    assert row["reference_duplicate_of"]==second["id"] and row["clinic_reference"]==variant.strip().lstrip("№ ").replace("  "," ")
    repeated=admin.request("journal-repeat",dict(id=third["id"],item_ids=[row["items"][0]["id"]]))
    assert "reference" not in admin.request("journal-draft")["body"]
    admin.request("journal-draft-clear",dict(revision=repeated["revision"]))
    print("OK clinic number, leading zeros, Cyrillic, isolation, racing insert, stale confirmation, draft rollback, distinct codes and repeat")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
