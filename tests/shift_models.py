"""Add two synthetic orientation references to the demonstration lab only."""
import hashlib
import json
import uuid
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo
from smoke import mesh_upload
from supply_roles import sign_in


def tetrahedron(offset):
    points = [(0,offset,0),(16,offset,0),(4,offset,10),(5,offset+7,3)]
    result = "solid marker\n"
    for face in [(0,1,2),(0,3,1),(1,3,2),(2,3,0)]:
        result += "facet normal 0 0 0\nouter loop\n"
        for index in face:
            result += "vertex %s %s %s\n" % points[index]
        result += "endloop\nendfacet\n"
    return (result+"endsolid marker\n").encode()


def main():
    f = json.loads(Path("server/private/journal-shift.json").read_text())
    owner = sign_in(f["email"],f["password"])
    tech = sign_in(f["technician"],f["password"])
    assert owner.session()["lab_id"]==f["lab"]
    scope = dict(clinic=f["clinic"], doctor_id=f["doctors"][1], catalog_id=f["catalog"])
    quote = owner.request("journal-quote",**scope)
    day = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date() + timedelta(days=2)
    key = str(uuid.uuid5(uuid.NAMESPACE_URL, f["lab"]+"/viewer-demo"))
    existing = owner.request("journal",filter="all",q="Ким")["rows"]
    if existing:
        assert len(existing)==1 and existing[0]["number"]==2
        order=existing[0]["id"]
    else:
        order=owner.request("journal-create",dict(scope,branch=f["branch"],version=quote["version"],kind="single",
            teeth=["21"],shade="A2",due_on=day.isoformat(),source="digital",handover_mode="self"),key=key)["id"]
    for title, height in [("QA-Lower.stl",0),("QA-Upper.stl",10)]:
        content = tetrahedron(height)
        version = mesh_upload(owner,order,title,content)
        repeated = mesh_upload(owner,order,title,content)
        assert version["id"]==repeated["id"]
        record=next(r for r in owner.request("cad-files",order=order)["files"] if r["version_id"]==version["id"])
        assert record["sha256"]==hashlib.sha256(content).hexdigest()
        if record["decision"]=="pending":
            assert version["id"] not in [r["version_id"] for r in tech.request("cad-files",order=order)["files"]]
            owner.request("cad-decision",dict(id=version["id"],decision="approved",note="Синтетическая геометрия для теста просмотра"))
    tech_files=tech.request("cad-files",order=order)
    assert tech_files["viewer"] and len(tech_files["files"])==2
    print("OK approved pair",order)


if __name__=="__main__":
    main()
