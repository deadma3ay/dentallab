"""Issue just the previously omitted breakdowns on an isolated database."""
import io
import uuid
import zipfile
from finance_shift import pdf_bytes
from month_selection import fixture
from smoke import ORIGIN


def exercise():
    users,f=fixture(5)
    owner,admin,book,doctor=users.values()
    ids=f["orders"]
    scope=dict(clinic=f["clinic"],period=f["period"])
    preview="journal-month-documents"
    issue="journal-month-issue"
    archive="journal-month-zip"
    base=dict(scope,exclude=ids[3:],with_acts="0")
    first=owner.request(preview,base)
    assert first["pending_details"]==0 and first["invoices"]==1
    expected=owner.request(preview,dict(base,with_details="1"))["papers"][1:]
    group=owner.request(issue,dict(base,preview_hash=first["preview_hash"]))
    invoice=group["files"][0]["id"]
    single=owner.request("document-preview",id=ids[3],kind="invoice")
    individual=owner.request("issue",dict(id=ids[3],kind="invoice",preview_hash=single["preview_hash"]))["id"]
    regular=owner.request(preview,dict(scope,with_details="1"))
    assert regular["pending_details"]==4 and not regular["details_only"]
    assert (regular["details"],regular["acts"],regular["invoices"])==(1,5,1)
    assert regular["papers"][-1]["order_id"]==ids[-1]
    query=dict(scope,details_only="1")
    for who in (book,doctor):
        who.request(preview,**query,expect=403)
        who.request(issue,query,expect=403)
    for key in ("use_credit","with_details","with_acts","pay_due_on"):
        owner.request(preview,{**query,key:"1"},expect=422)
    before=owner.request(preview,**query)
    assert [d["snapshot"] for d in before["papers"][:3]]==[d["snapshot"] for d in expected]
    assert before["papers"][3]["source_invoice_id"]==individual
    assert before["details"]==4 and {r["id"] for r in before["rows"]}==set(ids[:4])
    assert all(not before[k] for k in ("acts","invoices","total","advance","balance","paid","has_credit"))
    admin.request(preview,dict(query,doctor=f["doctors"][0],exclude=[ids[1]]),expect=409)
    owner.request("document-revise",dict(id=invoice,revision=1,client=dict(address="Учебная, 11")))
    owner.request(issue,dict(query,preview_hash=before["preview_hash"]),expect=409)
    latest=pdf_bytes(owner,invoice)
    assert int(owner.request("clinic-advances",clinic=f["clinic"])["available"])==1100025
    print("PASS single and grouped invoices, default unchanged, stale address rejected, credit, acts and new orders excluded")
    choice=dict(query,doctor=f["doctors"][0],exclude=[ids[2]])
    draft=admin.request(preview,choice)
    assert len(draft["rows"])==2 and draft["details"]==1
    paper=draft["papers"][0]
    assert paper["order_id"]==ids[0] and paper["source_revision"]==2
    assert paper["snapshot"]["client"]["address"]=="Учебная, 11"
    assert all(k not in paper["snapshot"] for k in ("orders","paid_before_issue","advance_at_issue","source_invoice_id"))
    cmd=dict(choice,preview_hash=draft["preview_hash"])
    admin.request(issue,dict(cmd,details_only="0"),expect=409)
    admin.request(issue,dict(cmd,exclude=[]),expect=409)
    key=str(uuid.uuid4())
    out=admin.request(issue,cmd,key=key)
    assert out==admin.request(issue,cmd,key=key)
    admin.request(issue,cmd,expect=409)
    assert len(out["files"])==1 and out["files"][0]["source_invoice_id"]==invoice
    detail=out["files"][0]["id"]
    assert doctor.request("document",id=detail)["snapshot"]==paper["snapshot"]
    doctor.request("document",id=invoice,expect=404)
    assert invoice not in [r["id"] for r in doctor.request("document",id=detail)["related"]]
    doctor.request(archive,id=out["id"],expect=403)
    assert detail in [r["id"] for r in owner.request("document",id=invoice)["related"]]
    rest=owner.request(preview,**query)
    assert [p["order_id"] for p in rest["papers"]]==ids[1:4]
    assert [p["source_invoice_id"] for p in rest["papers"]]==[invoice,invoice,individual]
    assert all(p["total"]==900000 for p in rest["papers"])
    command=dict(query,preview_hash=rest["preview_hash"])
    prepared=owner.request("journal-month-prepare",dict(command,offset=0))
    assert prepared["count"]==prepared["offset"]==3
    bundle=owner.request(issue,dict(command,preparation=prepared["preparation"]))
    assert len(bundle["files"])==3
    with owner.http.open(ORIGIN+"/api.php?action="+archive+"&id="+bundle["id"],timeout=20) as res:
        with zipfile.ZipFile(io.BytesIO(res.read())) as z:
            assert len(z.namelist())==3 and not z.testzip()
            for doc in bundle["files"]:
                assert z.read(f'detail-{doc["number"]}-v1.pdf')==pdf_bytes(owner,doc["id"])
    doctor.request("document",id=bundle["files"][0]["id"],expect=404)
    assert pdf_bytes(owner,invoice)==latest
    assert int(owner.request("clinic-advances",clinic=f["clinic"])["available"])==1100025
    assert not owner.request(preview,**query)["papers"]
    regular=owner.request(preview,**scope)
    assert regular["pending_details"]==0 and regular["invoices"]==1 and regular["acts"]==5
    assert regular["papers"][0]["snapshot"]["orders"][0]["id"]==ids[-1]
    print("PASS one doctor, one held, same retry, 4 distinct details, 3 PDF ZIP, links, no duplicate invoice, untouched advance and fifth order")
    owner.request("invoice-correction",dict(id=invoice,order_id=ids[0],amount="100",direction="increase",
        reason="Дополнительная работа",correction_count=0))
    for batch in (bundle,out,group):
        owner.request(archive,id=batch["id"],expect=409)
    sets={s["id"]:s for s in owner.request(preview,**scope)["sets"]}
    assert [r["state"] for r in sets[bundle["id"]]["files"]]==["corrected","corrected","current"]
    check=owner.request("invoice-cancellation-preview",id=invoice)
    owner.request("invoice-cancel",dict(id=invoice,version=check["version"],reason="Повторная сверка"))
    owner.request(archive,id=out["id"],expect=409)
    changed=owner.request(preview,**scope)
    assert not changed["pending_details"]
    assert next(s for s in changed["sets"] if s["id"]==out["id"])["files"][0]["state"]=="cancelled"
    print("PASS correction and cancellation invalidate the supplementary ZIP and preserve the original PDFs")


if __name__=="__main__":
    exercise()
