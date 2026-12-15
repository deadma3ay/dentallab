"""Monthly exceptions, per-order details, linked PDFs and permissions. Isolated PG only."""
from datetime import datetime
import io
import uuid
import zipfile
from zoneinfo import ZoneInfo
from finance_shift import delivered, pdf_bytes
from journal_shift import setup
from month_documents import isolated
from smoke import Client, ORIGIN
from supply_roles import sign_in, invite, grant_finance


def fixture(count):
    isolated()
    f=setup()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    ids=[delivered(dict(f,doctors=[f["doctors"][i%2]]),owner,tech,day) for i in range(count)]
    owner.request("clinic-billing",dict(id=f["clinic"],mode="monthly"))
    owner.request("advance-receive",dict(clinic=f["clinic"],reference="Аванс 77",amount="11000.25"))
    book,_=invite(owner,"accountant",uuid.uuid4().hex,uuid.uuid4().hex[:8])
    grant_finance(owner,book,"issue")
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    return dict(email=owner,administrator=admin,accountant=book,doctor=doctor),dict(
        clinic=f["clinic"],period=day[:7],day=day,orders=ids,doctors=f["doctors"])


def exercise():
    users,f=fixture(6)
    owner,admin,book,doctor=users.values()
    ids=f["orders"]
    kept=ids[:-1]
    ctx=dict(clinic=f["clinic"],period=f["period"])
    request=dict(ctx,with_details="1",with_acts="1",exclude=ids[-1:],use_credit="1")
    preview="journal-month-documents"
    issue="journal-month-issue"
    prepare="journal-month-prepare"
    for client in (doctor,book):
        client.request(preview,**ctx,expect=403)
        for action in (preview,issue,prepare):
            client.request(action,dict(request,use_credit="0"),expect=403)
    # The accountant's separate grant permits a combined invoice without the journal.
    group=book.request("period-document-preview",**ctx,mode="handoff",orders=",".join(ids[:2]))
    assert group["total"]==1800000 and all("doctor" not in o for o in group["snapshot"]["orders"])
    admin.request(preview,request,expect=403)
    no_credit=admin.request(preview,dict(request,use_credit="0"))
    assert no_credit["advance"]==0 and no_credit["details"]==5
    owner.request(preview,dict(request,exclude=[ids[0],ids[0]]),expect=422)
    owner.request(preview,dict(request,exclude=[str(uuid.uuid4())]),expect=409)
    owner.request(preview,dict(request,doctor=f["doctors"][0],use_credit="0"),expect=409)
    empty=owner.request(preview,dict(request,exclude=ids))
    assert not empty["papers"] and not empty["advance"] and not empty["total"]
    owner.request(issue,dict(request,exclude=ids,preview_hash=empty["preview_hash"]),expect=409)
    plan=owner.request(preview,request)
    assert (plan["total"],plan["advance"],plan["balance"])==(4500000,1100025,3399975)
    assert (plan["invoices"],plan["acts"],plan["details"])==(1,5,5)
    assert [row["id"] for row in plan["rows"] if row["excluded"]]==ids[-1:]
    assert [row["id"] for row in plan["papers"][0]["snapshot"]["orders"]]==kept
    assert {p["order_id"] for p in plan["papers"][1:6]}==set(kept)
    data=plan["papers"][6:]
    assert [p["order_id"] for p in data]==kept
    for p in data:
        s=p["snapshot"]
        assert p["kind"]=="detail" and p["total"]==900000
        assert len(s["items"])==len(s["operations"])==2 and all(r["included"] for r in s["operations"])
        assert all(r["minutes"]>0 for r in s["operations"])
        assert not {"orders","paid_before_issue","advance_at_issue"}.intersection(s)
        assert not any({"author_id","assignee","labor_cost_hour","equipment_cost_hour","piecework","material_cost"}.intersection(r)
                       for r in s["operations"]+s["items"])
    cmd=dict(request,preview_hash=plan["preview_hash"],pay_due_on=f["day"])
    owner.request(issue,dict(cmd,exclude=ids[:1]),expect=409)
    owner.request(issue,dict(cmd,with_details="0"),expect=409)
    owner.request(issue,cmd,expect=409)
    first=owner.request(prepare,dict(cmd,offset=0))
    assert first["offset"]==10 and first["count"]==11
    cmd.update(preparation=first["preparation"])
    owner.request(issue,cmd,expect=409)
    assert not owner.request(preview,request)["sets"]
    assert int(owner.request("clinic-advances",clinic=f["clinic"])["available"])==1100025
    last=owner.request(prepare,dict(cmd,offset=10))
    assert last["offset"]==11 and last["preparation"]==cmd["preparation"]
    owner.request(issue,dict(cmd,preparation="stale"),expect=409)
    key=str(uuid.uuid4())
    result=owner.request(issue,cmd,key=key)
    assert result==owner.request(issue,cmd,key=key)
    owner.request(issue,cmd,expect=409)
    files=result["files"]
    assert len(files)==11 and all(item["current"] for item in files)
    invoice=files[0]["id"]
    register={r["id"]:r for r in owner.request("journal",filter="all")["rows"]}
    assert set(register)==set(ids)
    for oid in kept:
        assert register[oid]["invoice_id"]==invoice and "invoice_month" not in register[oid]
        assert register[oid]["act_count"]==register[oid]["handoff_count"]==1
    held=register[ids[-1]]
    assert held["invoice_month"]==f["period"] and held["act_count"]==0 and "invoice_id" not in held
    due=admin.request("journal",filter="attention")["rows"]
    assert [r["id"] for r in due]==ids[-1:] and due[0]["next_action"]=="Оформить акт"
    assert not set(due[0]).intersection({"balance","charged","invoice_month","billing_mode","last_charged_on"})
    print("PASS five linked rows and one deferred order, no new monthly invoice for covered rows, administrator sees only pending act")
    details=files[6:]
    assert [p["number"] for p in details]==list(range(1,6))
    with owner.http.open(ORIGIN+"/api.php?action=journal-month-zip&id="+result["id"],timeout=20) as res:
        with zipfile.ZipFile(io.BytesIO(res.read())) as archive:
            assert len(archive.namelist())==11
            for doc in files:
                assert archive.read(doc["kind"]+"-"+str(doc["number"])+"-v1.pdf")==pdf_bytes(owner,doc["id"])
    related=owner.request("document",id=invoice)["related"]
    assert {p["id"] for p in related if p["kind"]=="detail"}=={p["id"] for p in details}
    for expected,record in zip(data,details):
        doc=owner.request("document",id=record["id"])
        assert doc["snapshot"]==expected["snapshot"] and doc["total"]==expected["total"]
        assert invoice in [link["id"] for link in doc["related"]]
    print("PASS 6 orders, 1 held, 45000 - 11000.25 = 33999.75, 1 invoice + 5 acts + 5 details, 11 identical archived PDFs.")
    doctor.request("document",id=invoice,expect=404)
    doctor.request("document",id=details[1]["id"],expect=404)
    doctor.request("pdf",id=details[1]["id"],expect=404)
    book.request("document",id=details[0]["id"],expect=404)
    own=doctor.request("document",id=details[0]["id"])
    assert invoice not in [link["id"] for link in own["related"]]
    assert pdf_bytes(doctor,details[0]["id"])==pdf_bytes(owner,details[0]["id"])
    mine=doctor.request("documents",kind="detail")["rows"]
    assert {p["id"] for p in mine}=={p["id"] for p in details[::2]}
    assert not any(p["invoice_number"] for p in mine)
    print("PASS doctor sees personal details only, including the anchor. Accountant limited to invoices. Stale selection and changed preparation rejected.")
    assert not owner.request("journal",id=ids[-1])["documents"]
    left=owner.request(preview,dict(request,exclude=[]))
    assert (left["total"],left["balance"],len(left["papers"]))==(900000,900000,3)
    assert [o["id"] for o in left["papers"][0]["snapshot"]["orders"]]==ids[-1:]
    # A corrected address must not require another issue, or change which
    # orders were selected. The old URL must never serve newer PDFs.
    archive="journal-month-zip"
    batch=result["id"]
    def history():
        fresh=owner.request(preview,dict(request,exclude=[]))
        assert len(fresh["sets"])==1 and fresh["sets"][0]["id"]==batch
        assert fresh["preview_hash"]==left["preview_hash"]
        return fresh["sets"][0]
    original=history()
    assert not original.get("updated_zip")
    owner.request("document-revise",dict(id=invoice,revision=1,client=dict(address="Тестовая, 12")))
    owner.request(archive,id=batch,expect=409)
    first_key=history()["updated_zip"]
    assert len(first_key)==64
    for who in (book,doctor):
        who.request(archive,id=batch,edition=first_key,expect=403)
    admin.request("document-revise",dict(id=files[1]["id"],revision=1,client=dict(address="Тестовая, 13")))
    admin.request("document-revise",dict(id=details[-1]["id"],revision=1,client=dict(address="Тестовая, 14")))
    fresh=history()
    assert fresh["updated_zip"]!=first_key
    assert [row["revision"] for row in fresh["files"]]==[1]*11
    assert [row["latest_revision"] for row in fresh["files"]]==[2,2]+[1]*8+[2]
    for invalid in ("",first_key,"0"*64):
        owner.request(archive,id=batch,edition=invalid,expect=409)
    for who in (owner,admin):
        with who.http.open(ORIGIN+"/api.php?action="+archive+"&id="+batch+"&edition="+fresh["updated_zip"],timeout=20) as res:
            with zipfile.ZipFile(io.BytesIO(res.read())) as z:
                assert len(z.namelist())==11
                for pos,row in enumerate(fresh["files"]):
                    name=f'{row["kind"]}-{row["number"]}-v{row["latest_revision"]}.pdf'
                    assert z.namelist()[pos]==name
                    assert z.read(name)==pdf_bytes(owner,row["id"])
                    if not row["current"]:
                        assert z.read(name)!=pdf_bytes(owner,row["id"]+"&version=1")
    assert history()==fresh
    assert owner.request("document",id=invoice)["applied_paid"]==1100025
    assert not owner.request("journal",id=ids[-1])["documents"]
    print("PASS reviewed ZIP: 3 revised and 8 original PDFs in order, repeated by owner and administrator, exact bytes, no new billing or deferred order")
    cancellation=owner.request("invoice-cancellation-preview",id=invoice)
    owner.request("invoice-cancel",dict(id=invoice,version=cancellation["version"],reason="Повторная сверка"))
    again=owner.request(preview,request)
    assert not again["sets"][0].get("updated_zip") and again["sets"][0]["files"][0]["state"]=="cancelled"
    owner.request(archive,id=batch,edition=fresh["updated_zip"],expect=409)
    assert (again["invoices"],again["details"],again["acts"],again["balance"])==(1,0,0,3399975)
    assert {r["detail_id"] for r in again["rows"] if not r["excluded"]}=={p["id"] for p in details}
    owner.request("journal-month-zip",id=result["id"],expect=409)
    print("PASS excluded order remains eligible, cancellation keeps acts, details and payments, old ZIP blocked.")


if __name__=="__main__":
    exercise()
