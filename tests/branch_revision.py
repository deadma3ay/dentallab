"""CR04. Two employees edit the same branch from distinct sessions."""
import uuid
from concurrent.futures import ThreadPoolExecutor

from journal_shift import setup, toggle
from supply_roles import sign_in


def exercise(f):
    owner,admin,tech = [sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    clinic = f["clinic"]
    name = "QA версий " + uuid.uuid4().hex[:6]
    data = dict(clinic=clinic,name=name,address="Синтетическая, 1",contact="Регистратура",
                latitude="56.84",longitude="60.63")
    branch = owner.request("clinic-branch",data)
    def read(who):
        rows = who.request("clinic-branches",clinic=clinic,all="1")
        return next(r for r in rows if r["id"]==branch["id"])
    initial = read(admin)
    assert initial["revision"]==branch["revision"]==1
    tech.request("clinic-branch",dict(data,**branch),expect=403)
    owner.request("clinic-branch",dict(data,id=branch["id"]),expect=409)
    changed = dict(data,**branch,contact="Стойка 1")
    key = str(uuid.uuid4())
    current = owner.request("clinic-branch",changed,key=key)
    assert current["revision"]==2 and owner.request("clinic-branch",changed,key=key)==current
    admin.request("clinic-branch",dict(data,**branch,contact="Стойка 2"),expect=409)
    admin.request("clinic-branch-active",dict(**branch,clinic=clinic,active=False),expect=409)
    assert read(admin)["contact"]=="Стойка 1" and read(admin)["active"]
    revised = admin.request("clinic-branch",dict(data,**current,contact="Стойка 2",address="Синтетическая, 2"))
    assert revised["revision"]==3 and read(owner)["latitude"] is None
    archived = owner.request("clinic-branch-active",dict(**revised,clinic=clinic,active=False))
    admin.request("clinic-branch",dict(data,**revised),expect=409)
    restored = admin.request("clinic-branch-active",dict(**archived,clinic=clinic,active=True))
    assert restored["revision"]==5
    def save(who,label):
        try:
            return who.request("clinic-branch",dict(data,**restored,contact=label))["revision"],label
        except AssertionError as error:
            assert error.args[0][:3]==("clinic-branch",200,409),error
            return 409,label
    with ThreadPoolExecutor(max_workers=2) as pool:
        a,b = [pool.submit(save,who,label) for who,label in ((owner,"Один"),(admin,"Два"))]
        results = dict([a.result(),b.result()])
    assert set(results)=={6,409}
    final = read(admin)
    assert final["revision"]==6 and final["contact"]==results[6]
    print("OK CR04 · concurrent writes, archive, missing and stale revision, replay, technician denied, coordinates invalidated")


if __name__=="__main__":
    f = setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
