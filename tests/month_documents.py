"""Exercise the actual HTTP handlers, financial effects and archived PDF bytes on the disposable database."""
import io
import os
import uuid
import zipfile
import json
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from finance_shift import delivered, pdf_bytes
from supply_roles import sign_in
from smoke import Client, ORIGIN, owner_token


def isolated():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")


def exercise(f):
    isolated()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    clinic=f["clinic"]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    query=dict(clinic=clinic,period=day[:7],doctor="all",use_credit="1",with_acts="1")
    preview="journal-month-documents"
    issue="journal-month-issue"
    archive="journal-month-zip"
    inspect=lambda **changes: owner.request(preview,**dict(query,**changes))
    assert inspect()["papers"]==[]
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=clinic,clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    other=Client()
    other.register("Other",owner_token(),f["password"])
    toggle(other.session()["lab_id"],True)
    other.request(preview,expect=404,**query)
    for client in (doctor,tech):
        client.request(preview,expect=403,**query)
        client.request(issue,query,expect=403)
    admin.request(preview,expect=403,**query)
    owner.request(preview,expect=403,**dict(query,doctor=f["doctors"][0]))
    owner.request(preview,expect=404,**dict(query,doctor=str(uuid.uuid4())))
    owner.request(preview,expect=422,**dict(query,period="2026-13"))
    owner.request("clinic-billing",dict(id=clinic,mode="monthly"))
    first=delivered(f,owner,tech,day)
    for client in (doctor,tech):
        client.request("order-documents",id=first,with_handoffs="1",expect=403)
    other.request("order-documents",id=first,with_handoffs="1",expect=404)
    old=inspect()
    assert old["invoices"]==old["acts"]==1 and old["total"]==900000
    act=owner.request("issue",dict(id=first,kind="act"))["id"]
    owner.request(issue,dict(query,preview_hash=old["preview_hash"]),expect=409)
    def ready(doctor_id):
        params=dict(clinic=clinic,catalog_id=f["catalog"],doctor_id=doctor_id)
        quote=owner.request("journal-quote",**params)
        order=owner.request("journal-create",dict(params,version=quote["version"],kind="single",teeth=["11","12"],
            branch=f["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital","digital"]))["id"]
        owner.request("production-source",dict(order_id=order,reference="QA-"+order))
        for task in tech.request("production-queue",order=order):
            tech.request("production-finish",dict(id=task["id"],order_id=order,minutes=1))
        owner.request("production-quality",dict(order_id=order,checked=True))
        return order
    owner.request("journal-policy",dict(clinic=clinic,allow_partial_handoff=True))
    partial=ready(f["doctors"][1])
    items=owner.request("journal",id=partial)["items"]
    give=lambda item: owner.request("journal-handoff",dict(id=partial,handed_on=day,recipient="Получатель",item_ids=[item["id"]]))
    give(items[0])
    owner.request("journal-accrual",dict(clinic=clinic,revision=0,basis="ready",confirmed=True))
    qc=ready(f["doctors"][0])
    assert "invoice_month" not in owner.request("journal",id=partial)
    assert owner.request("journal",id=qc)["invoice_month"]==day[:7]
    before=inspect()
    assert (before["invoices"],before["acts"],before["total"])==(2,1,1800000)
    rows={r["id"]:r for r in before["rows"]}
    assert rows[first]["handoffs"][0]["act_id"]==act and rows[partial]["state"]=="partial"
    assert not rows[qc]["handoffs"] and rows[qc]["basis"]=="ready"
    owner.request("advance-receive",dict(clinic=clinic,reference="QA-7102",amount="11000.25"))
    owner.request(issue,dict(query,preview_hash=before["preview_hash"]),expect=409)
    assert not inspect()["sets"]
    only=inspect(doctor=f["doctors"][1],use_credit="0")
    assert len(only["rows"])==1 and only["acts"]==1 and not only["invoices"] and not only["has_credit"]
    assert admin.request(preview,**dict(query,use_credit="0"))["advance"]==0
    separated=owner.request(preview,dict(query,with_details="1",exclude=[partial]))
    assert (separated["invoices"],separated["details"],separated["acts"])==(2,2,0)
    assert [s["order_id"] for s in separated["papers"][2:]]==[first,qc]
    assert [s["snapshot"]["advance_at_issue"] for s in separated["papers"][:2]]==[900000,200025]
    held=owner.request(preview,dict(query,with_details="1",exclude=[first]))
    assert (held["total"],held["advance"],held["balance"])==(900000,900000,0)
    assert [s["kind"] for s in held["papers"]]==["invoice","act","detail"]
    assert held["papers"][1]["order_id"]==partial and held["papers"][2]["order_id"]==qc
    assert held["rows"][0]["invoice_id"] is None
    print("PASS exclusion before credit allocation, partial handoff keeps only the missing act, separate QC and delivery details.")
    data=inspect()
    assert data["advance"]==1100025 and data["balance"]==699975 and data["paid"]==0
    assert [r["snapshot"]["advance_at_issue"] for r in data["papers"][:2]]==[900000,200025]
    print("Two bases, a prior act, partial handoff, QC before delivery, doctor scope, stale payment and 11000.25 split.")
    command=dict(query,preview_hash=data["preview_hash"])
    key=str(uuid.uuid4())
    def send(_):
        return owner.request(issue,command,key=key)
    with ThreadPoolExecutor(max_workers=2) as pool:
        a,b=pool.map(send,range(2))
    assert a==b and len(a["files"])==3
    owner.request(issue,command,expect=409)
    assert inspect()["papers"]==[] and len(inspect()["sets"])==1
    assert int(owner.request("clinic-advances",clinic=clinic)["available"])==0
    with owner.http.open(ORIGIN+"/api.php?action="+archive+"&id="+a["id"],timeout=30) as res:
        with zipfile.ZipFile(io.BytesIO(res.read())) as z:
            assert len(z.namelist())==3
            for doc in a["files"]:
                filename=doc["kind"]+"-"+str(doc["number"])+"-v1.pdf"
                assert z.read(filename)==pdf_bytes(owner,doc["id"])
    other.request(archive,id=a["id"],expect=404)
    doctor.request(archive,id=a["id"],expect=403)
    give(items[1])
    more=inspect()
    assert (more["acts"],more["invoices"],more["balance"])==(1,1,900000)
    assert sum(r["state"]=="issued" for r in more["rows"])==2
    assert inspect(with_acts="0")["acts"]==0
    owner.request(issue,dict(query,preview_hash=more["preview_hash"],with_acts="0"),expect=409)
    second=owner.request(issue,dict(query,preview_hash=more["preview_hash"]))
    assert len(second["files"])==2
    delivered_docs=admin.request("order-documents",id=partial,with_handoffs="1")
    assert delivered_docs["covered"] and not delivered_docs["can_bill"]
    assert len({h["act_id"] for h in delivered_docs["handoffs"]})==2
    assert not any(r["id"]==partial for r in admin.request("document-orders",with_handoffs="1"))
    inv=second["files"][0]["id"]
    assert owner.request("journal",id=partial)["invoice_id"]==inv
    old_pdf=pdf_bytes(owner,inv)
    edit=dict(id=inv,revision=1,client=dict(address="Адрес для сверки"))
    owner.request("document-revise",edit)
    assert pdf_bytes(owner,inv+"&version=1")==old_pdf!=pdf_bytes(owner,inv)
    owner.request(archive,id=second["id"],expect=409)
    updated=next(item for item in inspect()["sets"] if item["id"]==second["id"])
    other.request(archive,id=second["id"],edition=updated["updated_zip"],expect=404)
    owner.request(archive,id=a["id"],edition=updated["updated_zip"],expect=409)
    assert owner.request("journal",id=partial)["invoice_id"]==inv
    cancellation=owner.request("invoice-cancellation-preview",id=inv)
    owner.request("invoice-cancel",dict(id=inv,version=cancellation["version"],reason="Повторная сверка"))
    assert not owner.request("document",id=inv)["editable"]
    owner.request("document-revise",dict(edit,revision=2),expect=409)
    owner.request(archive,id=second["id"],expect=409)
    reopened=inspect()
    restored=owner.request("journal",id=partial)
    assert restored["invoice_month"]==day[:7] and "invoice_id" not in restored
    assert restored["act_count"]==restored["handoff_count"]==2
    assert reopened["invoices"]==1 and reopened["acts"]==0 and reopened["balance"]==900000
    assert any(not item["current"] for batch in reopened["sets"] for item in batch["files"])
    with owner.http.open(ORIGIN+"/api.php?action=lab-export",timeout=30) as res:
        with zipfile.ZipFile(io.BytesIO(res.read())) as z:
            rows=lambda name: list(map(json.loads,z.read("data/"+name+".jsonl").splitlines()))
            assert len(rows("monthly_document_sets"))==2 and len(rows("monthly_document_files"))==5
            assert len(rows("order_charges"))==6
    print("PASS monthly set: one concurrent issue, exact PDF bytes, closed ZIP after cancellation, no duplicate acts or debt.")
    # A ready-basis invoice can precede physical handoff. Its act remains selectable after billing.
    qc_items=owner.request("journal",id=qc)["items"]
    owner.request("journal-handoff",dict(id=qc,handed_on=day,recipient="Получатель ОТК",item_ids=[i["id"] for i in qc_items]))
    after=admin.request("order-documents",id=qc,with_handoffs="1")
    assert after["covered"] and not after["can_bill"] and not after["handoffs"][0]["act_id"]
    assert any(r["id"]==qc and r["by_handoff"] for r in admin.request("document-orders",with_handoffs="1"))
    assert not any(r["id"]==qc for r in admin.request("document-orders"))
    args=dict(id=qc,kind="act",handoff_id=after["handoffs"][0]["id"])
    act=admin.request("document-preview",**args)
    assert act["total"]==900000
    admin.request("issue",dict(args,preview_hash=act["preview_hash"]))
    assert not any(r["id"]==qc for r in admin.request("document-orders",with_handoffs="1"))
    print("PASS issue a missing act after the QC invoice without offering a second invoice")


def five_orders(f):
    isolated()
    owner,tech=[sign_in(f[k],f["password"]) for k in ("email","technician")]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    clinic=owner.request("clinic",dict(name="Сдача за месяц"))["id"]
    branch=owner.request("clinic-branch",dict(clinic=clinic,name="Первый",address="Тестовая, 7"))["id"]
    doctor=owner.request("clinic-doctor",dict(clinic=clinic,name="Тестовый врач"))["id"]
    source=dict(f,clinic=clinic,branch=branch,doctors=[doctor])
    ids=[delivered(source,owner,tech,day) for _ in range(5)]
    advance=owner.request("advance-receive",dict(clinic=clinic,reference="QA-7103",amount="11000.25"))["id"]
    request=dict(clinic=clinic,period=day[:7],use_credit="1",with_acts="1")
    plan=owner.request("journal-month-documents",**request)
    assert plan["invoices"]==1 and plan["acts"]==5 and len(plan["papers"])==6 and not plan["sets"]
    bill=plan["papers"][0]
    assert [r["id"] for r in bill["snapshot"]["orders"]]==ids
    assert len(bill["apply"])==1 and bill["apply"][0]["id"]==advance
    assert (plan["total"],plan["advance"],plan["balance"])==(4500000,1100025,3399975)
    cmd=dict(request,preview_hash=plan["preview_hash"])
    owner.request("journal-month-issue",dict(cmd,preparation="stale"),expect=409)
    prepare="journal-month-prepare"
    owner.request(prepare,dict(cmd,offset=1),expect=422)
    step=owner.request(prepare,dict(cmd,offset=0,pay_due_on=day))
    assert step["count"]==step["offset"]==6
    owner.request("journal-month-issue",dict(cmd,preparation=step["preparation"]),expect=409)
    assert not owner.request("journal-month-documents",**request)["sets"]
    result=owner.request("journal-month-issue",dict(cmd,preparation=step["preparation"],pay_due_on=day))
    assert len(result["files"])==6
    inv=owner.request("document",id=result["files"][0]["id"])
    assert int(inv["applied_paid"])==1100025 and int(inv["total"])==4500000
    assert int(owner.request("clinic-advances",clinic=clinic)["available"])==0
    after=owner.request("journal-month-documents",**request)
    assert len(after["sets"])==1 and not after["papers"] and all(r["state"]=="issued" for r in after["rows"])
    assert after["pending_details"]==5
    print("PASS U06: five delivered orders, one invoice, five acts, one set. 45000 - 11000.25 = 33999.75.")
    owner.request("document-revise",dict(id=inv["id"],revision=1,conditions="Вторая редакция"))
    edition=owner.request("journal-month-documents",**request)["sets"][0]["updated_zip"]
    details=dict(clinic=clinic,period=day[:7],details_only="1")
    pending=owner.request("journal-month-documents",**details)
    assert len(pending["papers"])==5 and sum(r["total"] for r in pending["papers"])==4500000
    owner.request("invoice-correction",dict(id=inv["id"],order_id=ids[0],amount="100",direction="increase",
        reason="Дополнительная работа",correction_count=0))
    changed=owner.request("journal-month-documents",**request)["sets"][0]
    owner.request("journal-month-issue",dict(details,preview_hash=pending["preview_hash"]),expect=409)
    assert not owner.request("journal-month-documents",**details)["papers"]
    blocked=owner.request("journal-month-documents",**request)
    assert not blocked["pending_details"] and all(row["detail_blocked"] for row in blocked["rows"])
    assert not changed.get("updated_zip") and changed["files"][0]["state"]=="corrected"
    owner.request("journal-month-zip",id=result["id"],edition=edition,expect=409)
    print("PASS an additional financial correction invalidates a reviewed ZIP even if PDF revisions are unchanged")


if __name__=="__main__":
    isolated()
    data=setup()
    try:
        exercise(data)
        five_orders(data)
    finally:
        toggle(data["lab"],False)
