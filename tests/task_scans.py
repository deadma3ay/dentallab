"""Two crowns with different versions of the same original, in one technician's queue."""
from datetime import date
from pathlib import Path
from uuid import uuid4
from incoming_scans import fixture as scanned_lab
from scan_replacement_browser import mesh
from smoke import mesh_upload, ORIGIN


def version(users,order,n,teeth):
    owner=users["email"]
    source=mesh.replace(b"vertex 1",b"vertex "+str(n).encode())
    uploaded=mesh_upload(users["administrator"],order,"upper.stl",source)
    review=dict(id=uploaded["id"],decision="approved")
    if teeth:
        card=owner.request("journal",id=order)
        items=[i["id"] for i in card["items"] if i["teeth"]==teeth]
        assert len(items)==1
        owner.request("cad-scope",dict(id=uploaded["id"],confirmed=True,item_ids=items,note="Только выбранная коронка"))
        row=owner.request("cad-files",order=order)["files"][0]
        assert row["version_id"]==uploaded["id"]
        review.update(scoped_at=row["scoped_at"],existing_work_confirmed=True,item_ids=items,note="Повторно проверено")
    owner.request("cad-decision",review)
    return uploaded["id"]


def fixture():
    users,f=scanned_lab()
    owner=users["email"]
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    quote=owner.request("journal-quote",**scope)
    result=owner.request("journal-create",dict(scope,version=quote["version"],kind="single",branch=f["branch"],
        shade="A2",teeth=["11","12"],due_on=date.today().isoformat(),source="digital",handover_mode="self"))
    order=result["id"]
    first=version(users,order,1,None)
    old=users["technician"].request("production-queue",order=order)
    second=version(users,order,2,"12")
    return users,dict(order=order,first=first,second=second,previous=next(t["start_version"] for t in old if t["item_teeth"]=="12"))


def verify(users,f):
    tech=users["technician"]
    order=f["order"]
    tasks={t["item_teeth"]:t for t in tech.request("production-queue",order=order)}
    assert set(tasks)=={"11","12"} and all(t["uses_scan"] for t in tasks.values())
    all_files=tech.request("cad-files",order=order)["files"]
    assert {v["version"]:v["assignments"][0]["teeth"] for v in all_files}=={1:"11",2:"12"}
    for tooth,current,other in (("11",f["first"],f["second"]),("12",f["second"],f["first"])):
        task=tasks[tooth]["id"]
        view=tech.request("cad-files",order=order,task=task)
        assert not view["task_source"]["pinned"]
        file,=view["files"]
        assert file["version_id"]==current and file["assignments"][0]["task_id"]==task
        tech.request("cad-download",id=other,task=task,expect=404)
        with tech.http.open(ORIGIN+"/api.php?action=cad-download&id="+current+"&task="+task,timeout=10) as stream:
            assert stream.read()==mesh.replace(b"vertex 1",b"vertex "+str(file["version"]).encode())
    tech.request("cad-files",order=order,task=str(uuid4()),expect=404)
    users["administrator"].request("cad-files",order=order,task=tasks["11"]["id"],expect=404)
    tech.request("production-start",dict(order_id=order,id=tasks["12"]["id"],start_version=f["previous"]),expect=409)
    print("PASS assigned 11 v1 and 12 v2, exact bytes and labels, mismatched downloads denied, stale start rejected",flush=True)
    job=dict(order_id=order,id=tasks["11"]["id"])
    tech.request("production-start",dict(job,start_version=tasks["11"]["start_version"]))
    third=version(users,order,3,"11")
    pinned=tech.request("cad-files",order=order,task=job["id"])
    assert pinned["task_source"]["pinned"] and [v["version_id"] for v in pinned["files"]]==[f["first"]]
    tech.request("cad-download",id=third,task=job["id"],expect=404)
    step=next(t for t in tech.request("production-queue",order=order) if t["id"]==job["id"])
    tech.request("production-task-resume",dict(job,last_pause_id=step["pauses"][0]["id"]))
    tech.request("production-finish",job)
    tech.request("cad-files",order=order,task=job["id"],expect=404)
    tech.request("cad-download",id=f["first"],task=job["id"],expect=404)
    assert [v["version_id"] for v in tech.request("cad-files",order=order)["files"]]==[f["second"]]
    print("PASS start pins v1 despite v3 approval, finishing revokes access, adjacent item unchanged",flush=True)


if __name__=="__main__":
    users,f=fixture()
    try:
        verify(users,f)
    finally:
        Path("server/private/cad-scanner.ini").unlink()
