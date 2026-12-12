"""Clinic search, access boundaries, reviewed duplicates and competing writes."""
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier
import uuid

from journal_shift import setup, toggle
from smoke import Client, owner_token
from supply_roles import sign_in


def seed(f):
    owner=sign_in(f["email"],f["password"])
    profile=dict(id=f["clinic"],name="Белая линия",legal_name="ООО «Медцентр Север»",inn="7712345678",
        kpp="770101001",ogrn="1027700000001",bik="040000000",bank_account="40702000000000000001",
        email="info@example.test",phone="+7 (900) 000-01-02",address="Тестовая, 12")
    owner.request("clinic",profile)
    owner.request("clinic-branch",dict(clinic=f["clinic"],name="Южный",address="Берёзовая, 45",phone="8 (900) 111-11-11"))
    owner.request("clinic-doctor",dict(clinic=f["clinic"],name="Артём Петров"))
    return owner,profile


def exercise(f):
    owner,profile=seed(f)
    admin=sign_in(f["administrator"],f["password"])
    tech=sign_in(f["technician"],f["password"])
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    other=Client()
    other.register("Отдельная лаборатория",owner_token(),f["password"])
    lookup=lambda q="",page=1,c=owner:c.request("clinic-directory",dict(q=q,page=page))
    for member in [tech,doctor]:
        member.request("clinic-directory",dict(q="Север"),expect=403)
    assert lookup("Белая",c=other)["count"]==0
    foreign=other.request("clinic",dict(name="Белая линия",inn=profile["inn"]))["id"]
    for q in ["БЕЛАЯ","линия белая","медЦентр","ИНН 7712345678","кпп 770101001","1027700000001","040000000",
              profile["bank_account"],"INFO@EXAMPLE.TEST","8 (900) 000-01-02","Тестовая","Артем ПЕТРОВ","Смирнова","Южный",
              "березовая","79001111111"]:
        rows=lookup(q,c=admin)["rows"]
        assert len(rows)==1 and rows[0]["id"]==f["clinic"],(q,rows)
        assert not {"bank_account","lab_id","billing_mode","totals"}&rows[0].keys()
    for q in ["%","_","Ким Петров","несуществующий"]:
        assert not lookup(q)["count"],q
    assert lookup("Тестовая")["count"]==1
    assert lookup("Южный")["rows"][0]["category"]=="branch"
    assert lookup("Ким")["rows"][0]["category"]=="doctor"
    owner.request("clinic-doctor-active",dict(clinic=f["clinic"],id=f["doctors"][1],active=False))
    assert lookup("Ким")["rows"][0]["archived"]
    owner.request("clinic-directory",dict(page=0),expect=422)
    owner.request("clinic-directory",dict(q="a"*161),expect=422)
    print("Directory OK. Names, INN, KPP, OGRN, bank, email, phones, address, branch, archived doctor, literal punctuation and isolation.")
    def warning(member,payload):
        review=member.request("clinic",payload,expect=409)["clinic_matches"]
        assert review["rows"] and all(r["id"]!=foreign and "bank_account" not in r for r in review["rows"])
        return review
    for extra,why in [({"name":" ООО «БЕЛАЯ-ЛИНИЯ» "},"Название"),({"legal_name":"Медцентр север"},"Название"),
                      ({"phone":"89000000102"},"Телефон"),({"email":"INFO@example.test"},"Электронная почта"),
                      ({"ogrn":profile["ogrn"]},"ОГРН"),({"bik":profile["bik"],"bank_account":profile["bank_account"]},"Расчётный счёт")]:
        result=warning(admin,{"name":"Новая клиника",**extra})
        assert result["rows"][0]["reasons"]==[why],(result,why)
    payload=dict(name="Отдельная площадка",inn=profile["inn"])
    version=warning(admin,payload)["version"]
    checked=dict(payload,reviewed_matches=version)
    warning(owner,checked)
    warning(admin,dict(checked,name="Другая площадка"))
    owner.request("clinic",dict(id=f["clinic"],address="Тестовая, 85"))
    review=warning(admin,checked)
    assert review["version"]!=version and review["rows"][0]["reasons"]==["ИНН"]
    assert lookup()["count"]==1
    checked.update(reviewed_matches=review["version"])
    key=str(uuid.uuid4())
    inserted=admin.request("clinic",checked,key=key)
    assert inserted==admin.request("clinic",checked,key=key)
    assert lookup(profile["inn"])["count"]==2
    warning(admin,checked)
    old=admin.request("clinic-overview",clinic=f["clinic"])["party"]
    admin.request("clinic",dict(id=f["clinic"],contact="Регистратор",party_version=old["party_version"]))
    owner.request("clinic",dict(id=f["clinic"],contact="Устарело",party_version=old["party_version"]),expect=409)
    assert lookup("Регистратор")["count"]==1
    warning(owner,dict(id=inserted["id"],name="белая-линия"))
    print("Duplicates OK. Six match types, changed payload, actor and candidate rejected, explicit override, replay, stale edit.")
    start=Barrier(2)
    def create(member):
        start.wait(timeout=10)
        try:
            return member.request("clinic",dict(name="Клиника одновременно"))["id"]
        except AssertionError as error:
            assert error.args[0][:3]==("clinic",200,409) and "clinic_matches" in error.args[0][3]
            return None
    with ThreadPoolExecutor(max_workers=2) as pool:
        assert sum(bool(row) for row in pool.map(create,[owner,admin]))==1
    for n in range(22):
        owner.request("clinic",dict(name=f"Проверка реестра {n:02}",bik=profile["bik"]))
    first=lookup("проверка реестра")
    more=lookup("проверка реестра",page=99)
    assert first["count"]==22 and len(first["rows"])==20 and more["page"]==2 and len(more["rows"])==2
    assert len({r["id"] for r in first["rows"]+more["rows"]})==22
    print("Concurrency OK. One insert and one warning across two accounts. Stable 20 + 2 pagination and common BIK accepted.")


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
