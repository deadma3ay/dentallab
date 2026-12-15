"""Ordinary register and journal search on synthetic orders only."""
from datetime import datetime
from zoneinfo import ZoneInfo

from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def fixture(f):
    toggle(f["lab"],False)
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
    owner=users["email"]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    def create(title,lines,doctor=0,reference=""):
        return owner.request("new-order",dict(title=title,clinic=f["clinic"],branch=f["branch"],
            doctor_id=f["doctors"][doctor],source="digital",priority="normal",due_on=day,
            case_code=reference,items=lines))["id"]
    def line(name,tooth):
        return dict(name=name,teeth=tooth,shade="B1",quantity=1,price="2100")
    one=create("Примерка", [line("Вкладка","24"),line("Винир прессованный","11"),
        dict(catalog_id=f["catalog"],teeth="21",shade="A2",quantity=1)],1,"КЛ-547")
    many=[]
    for i in range(2,25):
        many.append(create("Проверка "+str(i),[line("Коронка временная","11" if i!=11 else "31")]))
    return users,dict(one=one,many=many)


def staff_fixture(f):
    from office_attention import create
    toggle(f["lab"],False)
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner=users["email"]
    first=Client()
    first.register("Фёдоров Пётр",owner.request("invite-technician",{})["token"],f["password"])
    owner.request("production-template",dict(id=f["catalog"],steps=[
        dict(name="Моделирование",technician_id=first.session()["id"],minutes=15),
        dict(name="Полировка",technician_id=users["technician"].session()["id"],minutes=10)]))
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    def job(title):
        order=create(owner,f,title,today)
        owner.request("status",dict(id=order,status="accepted"))
        owner.request("production-source",dict(order_id=order,reference="SCAN-"+order))
        return order
    previous=job("Коронка для полировки")
    task,=first.request("production-queue",order=previous)
    cmd=dict(order_id=previous,id=task["id"])
    first.request("production-start",cmd)
    first.request("production-finish",cmd)
    current=job("Коронка для моделирования")
    void=job("Отменённая работа")
    owner.request("status",dict(id=void,status="canceled"))
    toggle(f["lab"],True)
    return users,dict(previous=previous,current=current,void=void)


def staff_search(f,clinic):
    users,rows=staff_fixture(f)
    owner,admin=users["email"],users["administrator"]
    ids={rows["previous"],rows["current"]}
    for who in (owner,admin):
        person,=[x for x in who.request("orders",worker_options=1) if x["name"]=="Фёдоров Пётр"]
        assert person["orders"]==1
        for action in ("orders","journal"):
            def found(term,**params):
                result=who.request(action,status="all",filter="all",q=term,**params)
                assert result["count"]==len(result["rows"])
                return {r["id"] for r in result["rows"]}
            assert found("ФЕДОР")==found("петр фёд")==found("ФЁДОРОВ  ПЕТР")==ids
            assert found("федор",worker=person["worker"])=={rows["current"]}
            assert not found("Федоров смены")
    assert not clinic.request("orders",q="Федор")["count"]
    clinic.request("orders",worker_options=1,expect=403)
    clinic.request("journal",q="пётр",expect=403)
    print("PASS both registers, е/ё, reverse name parts, no combined names, active versus done, canceled and clinic scope",flush=True)


def exercise():
    f=setup()
    users,rows=fixture(f)
    owner,admin=users["email"],users["administrator"]
    one,many=rows["one"],rows["many"]
    def search(term,who=owner,**opts):
        return who.request("orders",q=term,**opts)
    for status in ("all","active","attention","today"):
        for sort in ("number","due"):
            result=search("11",status=status,sort=sort)
            assert result["count"]==24 and result["rows"][0]["id"]==many[9]
            assert search("№ 11",admin,status=status,sort=sort)["count"]==1
            subset=search("зуб 11",admin,status=status,sort=sort)
            assert subset["count"]==23 and len(subset["rows"])==20
            rest=search("ЗУБ 11",admin,status=status,sort=sort,page=2)
            assert rest["count"]==23 and len(rest["rows"])==3
            ids={r["id"] for r in subset["rows"]+rest["rows"]}
            assert ids=={one,*many}-{many[9]}
            assert rest["rows"][-1]["work"]["name"]=="Винир прессованный"
    print("PASS exact order versus FDI across two pages, both sorts, active, all, attention and today",flush=True)
    for q,tooth in (("ВИНИР","11"),("прессован","11"),("zr-crown","21"),("FDI 24","24"),("зуб № 21","21")):
        result=search(q)
        assert result["count"]==1
        row,=result["rows"]
        assert row["id"]==one and row["work"]["teeth"]==tooth and row["work"]["others"]==2
        if q=="zr-crown": assert row["work"]["code"]=="ZR-CROWN"
    assert search("КЛ-547")["count"]==1 and search("зуб 12")["count"]==0
    assert search("12")["count"]==1
    assert search("зуб 11",doctor_id=f["doctors"][1])["count"]==1
    assert search("№ 9999999999999999999999")["count"]==0
    assert search("%_")["count"]==0 and search("зуб 11",page=3)["rows"]==[]
    clinic=Client()
    clinic.register("Клиника",owner.request("invite",dict(id=f["clinic"]))["token"],f["password"])
    assert "work" not in search("зуб 21",clinic)["rows"][0]
    assert search("Винир",clinic)["count"]==1
    assert search("zr-crown",clinic)["count"]==0 and search("zr-crown",admin)["count"]==1
    print("PASS clinic can search own work by name and FDI, SKU search is staff-only",flush=True)
    other=Client()
    other.register("Другая лаборатория",owner_token(),f["password"])
    for q in ("винир","№ 11","зуб 11","zr-crown"):
        assert search(q,other)["count"]==0
    print("PASS secondary work, SKU, case, clinic, doctor and other laboratory boundaries",flush=True)
    toggle(f["lab"],True)
    for q,n in (("№ 11",1),("зуб 11",23),("Зуб 31",1),("FDI 11",23),("зуб 22",0)):
        result=admin.request("journal",filter="all",q=q)
        assert result["count"]==n,(q,result["count"])
    print("PASS shared explicit number and tooth syntax in the journal",flush=True)
    staff_search(f,clinic)


if __name__=="__main__":
    exercise()
