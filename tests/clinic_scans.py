"""Disposable CGI only. The scanner executable is stubbed by incoming_scans."""
from pathlib import Path
import subprocess
import uuid
from incoming_scans import fixture as isolated_scanner
from journal_shift import toggle
from portal_pricing import configure
from supply_roles import sign_in
from smoke import mesh_upload, ORIGIN
from scan_replacement_browser import mesh


def fixture():
    users,f=isolated_scanner()
    configure(f)
    for role in ("doctor","shared"):
        users[role]=sign_in(f[role],f["password"])
    return users,f


def verify(users,f):
    owner,doctor,shared=(users[k] for k in ("email","doctor","shared"))
    clinic=f["clinic"]
    admin=users["administrator"]
    uid=lambda:str(uuid.uuid4())
    prep="clinic-scan-prepare"
    clear="clinic-scan-clear"
    keys=[uid(),uid()]
    data=dict(clinic=clinic,branch=f["branch"],scan_keys=keys)
    owner.request(prep,data,expect=403)
    doctor.request(prep,dict(data,doctor_id=f["doctors"][0]),expect=403)
    doctor.request(prep,dict(data,clinic=uid()),expect=403)
    doctor.request(prep,dict(data,scan_keys=[keys[0]]*2),expect=422)
    doctor.request(prep,dict(data,scan_keys=[]),expect=422)
    token=uid()
    batch=doctor.request(prep,data,key=token)
    assert doctor.request(prep,data,key=token)==batch
    upload=lambda actor,i,blob=mesh,expect=200:mesh_upload(actor,batch["draft_id"],("upper.stl","lower.stl")[i],
        blob,expect=expect,clinic_upload=dict(revision=batch["revision"],scan_key=keys[i]))
    upload(shared,0,expect=404)
    upload(owner,0,expect=403)
    upload(doctor,0,b"not a mesh",422)
    upper=upload(doctor,0)
    assert upload(doctor,0)==dict(upper,duplicate=True)
    lower_mesh=mesh.replace(b"vertex 1",b"vertex 3")
    upload(doctor,0,lower_mesh,409)
    shared.request(clear,batch)
    owner.request("journal-accrual",dict(clinic=clinic,revision=0,basis="handoff",confirmed=True))
    partial=owner.request("clinic-directory",dict(q="",page=1))["rows"][0]["allow_partial_handoff"]
    owner.request("journal-auto-intake",dict(clinic=clinic,mode="delivery",confirmed=True,revision=0,accrual=1,partial=partial))
    order=dict(title="Две коронки",priority="normal",source="digital",branch=f["branch"],due_on=f["due"],
        items=[dict(catalog_id=f["P-ZR"],quantity=2,teeth="11 12",shade="A2")],
        basket_version=doctor.request("catalog",basket=f["P-ZR"]+":2")["version"],
        clinic_scans=dict(batch,ids=[upper["id"]]))
    doctor.request("new-order",order,expect=409)
    assert owner.request("journal",filter="all")["count"]==0
    lower=upload(doctor,1,lower_mesh)
    ids=[upper["id"],lower["id"]]
    doctor.request("new-order",dict(order,clinic_scans=dict(batch,ids=ids[::-1])),expect=409)
    order["clinic_scans"]["ids"]=ids
    shared.request("new-order",order,expect=404)
    doctor.request("new-order",dict(order,source="physical"),expect=409)
    doctor.request("new-order",dict(order,branch=f["second_branch"]["id"]),expect=409)
    doctor.request("new-order",dict(order,due_on="bad"),expect=422)
    assert owner.request("journal",filter="all")["count"]==0
    key=uid()
    result=doctor.request("new-order",order,key=key)
    assert result["scan_count"]==2 and doctor.request("new-order",order,key=key)==result
    doctor.request("new-order",order,expect=404)
    upload(doctor,0,expect=404)
    oid=result["id"]
    view=owner.request("order",id=oid)
    assert view["status"]=="accepted" and view["total"]==840000
    assert len(view["tasks"])==2 and not any(t["source_ready"] for t in view["tasks"])
    technician=users["technician"]
    tasks=technician.request("production-queue",order=oid)
    assert len(tasks)==2
    work=dict(order_id=oid,id=tasks[0]["id"])
    technician.request("production-start",work,expect=409)
    assert not technician.request("cad-files",order=oid)["files"]
    files=admin.request("cad-files",order=oid)["files"]
    assert len(files)==2
    for file in files:
        assert file["decision"]=="pending"
        with doctor.http.open(ORIGIN+"/api.php?action=cad-download&id="+file["version_id"],timeout=15) as result:
            assert result.read()==(mesh if file["title"]=="upper" else lower_mesh)
    command="cad-approve-set"
    latest=lambda:owner.request("cad-files",order=oid)
    review=latest()
    def notifications(actor):
        return [r["type"] for r in actor.request("notifications")["rows"]
                if r["reference_id"]==oid and r["type"].startswith("cad_")]
    assert notifications(owner)==["cad_set_uploaded"]
    payload=dict(order=oid,review_set=review["review_set"],confirmed=True)
    assert all("set_author" not in file for file in review["files"])
    for role in (admin,doctor,shared):
        assert "review_set" not in role.request("cad-files",order=oid)
        role.request(command,payload,expect=403)
    owner.request(command,dict(payload,confirmed=False),expect=422)
    owner.request(command,dict(payload,review_set="stale"),expect=409)
    assert all(file["decision"]=="pending" for file in latest()["files"])
    assert not any(t["source_ready"] for t in owner.request("order",id=oid)["tasks"])
    approval=uid()
    saved=owner.request(command,payload,key=approval)
    assert saved["approved"]==[file["version_id"] for file in files]
    assert owner.request(command,payload,key=approval)==saved
    owner.request(command,payload,expect=409)
    agreed=latest()
    assert "review_set" not in agreed
    assert all(file["decision"]=="approved" and file["decided_by"] and len(file["affected_names"])==2 for file in agreed["files"])
    assert all(t["source_ready"] for t in owner.request("order",id=oid)["tasks"])
    assert owner.request("order",id=oid)["total"]==840000
    assert notifications(doctor)==["cad_set_approved"]
    assert sorted(notifications(admin))==["cad_set_approved","cad_set_uploaded"]
    assert [r["version_id"] for r in technician.request("cad-files",order=oid)["files"]]==saved["approved"]
    notices=[r for r in technician.request("notifications")["rows"] if r["type"]=="scan_verified" and r["reference_id"]==oid]
    assert len(notices)==1
    technician.request("production-start",work)
    technician.request("production-finish",work)
    print("PASS assigned technician blocked before review, one notice, exact approved versions, start and finish",flush=True)
    print("PASS one notice for the whole upload and one for the decision, no extra on retry",flush=True)
    print("PASS one approval, owner only, exact set, dated decisions per file, replay and two ready sources",flush=True)
    print("PASS private uploads, exact set, retry, price, auto intake, pending review and original bytes",flush=True)
    toggle(f["lab"],False)
    batch=shared.request(prep,dict(data,doctor="Врач",scan_keys=keys[:1]))
    upper=upload(shared,0)
    manual=dict(title="Коррекция",branch=f["branch"],doctor="Врач",due_on=f["due"],source="digital",priority="normal",
        items=[dict(name="Коррекция",quantity=1,teeth="11")],clinic_scans=dict(batch,ids=[upper["id"]]))
    shared.request("new-order",dict(manual,doctor="Другой"),expect=409)
    result=shared.request("new-order",manual)
    assert result["scan_count"]==1 and owner.request("order",id=result["id"])["status"]=="new"
    oid=result["id"]
    assert notifications(owner)==["cad_uploaded"]
    assert "review_set" not in latest()
    mesh_upload(shared,oid,"lower.stl",lower_mesh)
    ordinary=latest()
    stale=dict(payload,order=oid,review_set=ordinary["review_set"])
    mesh_upload(shared,oid,"bite.stl",mesh.replace(b"vertex 1",b"vertex 4"))
    owner.request(command,stale,expect=409)
    three=latest()
    assert len(three["files"])==3 and all(file["decision"]=="pending" for file in three["files"])
    owner.request("cad-decision",dict(id=three["files"][0]["version_id"],decision="approved"))
    owner.request(command,dict(stale,review_set=three["review_set"]),expect=409)
    assert "review_set" not in latest()
    assert [file["decision"] for file in latest()["files"]]==["approved","pending","pending"]
    print("PASS a new file and a separate review invalidate the set without changing remaining decisions",flush=True)
    batch=shared.request(prep,data)
    upload(shared,0)
    shared.request(clear,batch)
    upload(shared,0,expect=404)
    print("PASS shared clinic, ordinary order, manual doctor binding and discarded upload",flush=True)
    batch=shared.request(prep,data)
    upload(shared,0)
    assert ORIGIN=="https://dental.invalid" and Path.cwd().name.startswith("dental-check-")
    def sql(statement):
        command='require "server/core.php"; echo query(db(),$argv[1],[$argv[2]])->fetchColumn();'
        return subprocess.check_output(["php8.5","-r",command,statement,batch["draft_id"]],text=True)
    assert sql("UPDATE office_drafts SET updated_at=now()-interval '25 hours' WHERE draft_id=? RETURNING 1")=="1"
    upload(shared,1,expect=404)
    shared.request(prep,data)
    assert sql("SELECT count(*) FROM office_draft_scans WHERE draft_id=?")=="0"
    print("PASS expired batch rejected and private payload removed on next upload preparation",flush=True)


if __name__=="__main__":
    users,f=fixture()
    try:
        verify(users,f)
    finally:
        Path("server/private/cad-scanner.ini").unlink()
