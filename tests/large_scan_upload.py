"""Use a disposable cluster and the test scanner, with production PHP limits."""
from pathlib import Path
import struct
import sys
import urllib.error
import uuid
from unittest.mock import patch

import v3_blockers
from v3_blockers import ROOT, temporary_cluster


def binary_stl(limit):
    count=(limit-84)//50
    triangle=struct.pack("<12fH",0,0,1,0,0,0,1,0,0,0,1,0,0)
    return bytes(80)+struct.pack("<I",count)+triangle*count


def verify():
    from incoming_scans import fixture
    from journal_shift import toggle
    from smoke import mesh_upload, ORIGIN
    assert ORIGIN=="https://dental.invalid"
    users, context=fixture()
    owner,admin,tech=(users[k] for k in ("email","administrator","technician"))
    order=owner.request("new-order",dict(title="Скан до 100 МБ",clinic=context["clinic"],branch=context["branch"],priority="normal",
        source="digital",due_on="2031-02-01",items=[dict(name="Коронка",teeth="21",quantity=1,price="500")]))["id"]
    blob=binary_stl(100*1024*1024)
    large=mesh_upload(admin,order,"large.stl",blob)
    small=mesh_upload(admin,order,"small.stl",binary_stl(134))
    owner_view=owner.request("cad-files",order=order)
    assert len(owner_view["files"])==2 and all(r["can_delete"] for r in owner_view["files"])
    assert max(r["bytes"] for r in owner_view["files"])==len(blob)
    payload=dict(order=order,id=large["id"],confirmed=True)
    tech.request("cad-delete",payload,expect=403)
    owner.request("cad-delete",dict(payload,confirmed=False),expect=422)
    key=str(uuid.uuid4())
    owner.request("cad-delete",payload,key=key)
    owner.request("cad-delete",payload,key=key)
    assert [r["version_id"] for r in owner.request("cad-files",order=order)["files"]]==[small["id"]]
    assert not list(Path("server/private/cad").glob("*/"+large["id"]))
    try:
        owner.http.open(ORIGIN+"/api.php?action=cad-download&id="+large["id"])
        raise AssertionError("Removed scan still downloadable")
    except urllib.error.HTTPError as error:
        assert error.code==404
    owner.request("cad-decision",dict(id=small["id"],decision="approved"))
    owner.request("cad-delete",dict(payload,id=small["id"]),expect=409)
    mesh_upload(admin,order,"oversized.stl",blob+bytes(65537),expect=413)
    toggle(context["lab"],False)
    scan_key,selection=str(uuid.uuid4()),str(uuid.uuid4())
    draft=admin.request("office-draft-save",dict(body=dict(clinic=context["clinic"],source="digital",
        priority="normal",rows=[],samples=dict(mode="pending"),scan_keys=[scan_key],selection=selection,file_count=1)))
    uploaded=mesh_upload(admin,draft["draft_id"],"draft.stl",blob,draft_upload=dict(
        clinic=context["clinic"],scan_key=scan_key,selection=selection))
    view=admin.request("office-draft",draft=draft["draft_id"])
    assert view["scans"][0]["id"]==uploaded["id"] and view["scans"][0]["size"]==len(blob)
    print("PASS 100 MiB CAD and office draft upload, oversize refused, remove pending only, idempotent and private")


if __name__=="__main__":
    with temporary_cluster(Path(sys.argv[1])):
        settings=(ROOT/"server/cad-upload.ini").read_text().splitlines()
        run=v3_blockers.run
        def run_cgi(command,*args,**kwargs):
            if command=="php-cgi8.5":
                args=(*[part for setting in settings if setting for part in ("-d",setting)],*args)
                kwargs["timeout"]=90
            return run(command,*args,**kwargs)
        with patch.object(v3_blockers,"run",run_cgi):
            verify()
