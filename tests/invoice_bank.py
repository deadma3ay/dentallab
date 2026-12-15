"""T22. Bank setup, repeat, issue and role checks in an isolated lab only."""
from datetime import datetime
import os
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup
from supply_roles import sign_in, invite
from finance_shift import delivered, pdf_bytes
from smoke import Client, ORIGIN, owner_token


def fixture():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup(invoice_bank=False)
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner.request("settings",dict(bank_name="Учебный банк",inn="0000000000",phone="100",bank_details="Тест"))
    order=delivered(f,owner,tech,day)
    return dict(email=owner,administrator=admin,technician=tech),dict(
        order=order,clinic=f["clinic"],day=day,period=day[:7])


def exercise():
    users,f=fixture()
    owner,admin,tech=users.values()
    order=f["order"]
    book,_=invite(owner,"accountant",uuid.uuid4().hex,uuid.uuid4().hex[:8])
    preview=lambda client=owner:client.request("document-preview",id=order,kind="invoice")
    invoice=dict(id=order,kind="invoice")
    settings=owner.request("settings")
    first=preview()
    assert first["bank_check"]["version"]==settings["bank_version"]
    assert first["bank_check"]["missing"]==["БИК","Расчётный счёт","Корреспондентский счёт"]
    assert preview(admin)["bank_check"]["version"] is None
    bank=dict(bank_name="Учебный банк",bik="000000001",bank_account="0"*19+"1",correspondent_account="0"*19+"2",
        bank_version=settings["bank_version"])
    for actor in (book,admin,tech):
        actor.request("settings-bank",bank,expect=403)
    book.request("issue",dict(invoice,preview_hash=first["preview_hash"]),expect=403)
    other=Client()
    other.register("Отдельная лаборатория",owner_token(),uuid.uuid4().hex)
    other.request("settings-bank",bank,expect=409)
    assert not other.request("settings")["bank_name"]
    owner.request("settings-bank",dict(bank,bik="123"),expect=422)
    owner.request("settings-bank",dict(bank,bank_account=""),expect=409)
    for client in (owner,admin):
        client.request("issue",dict(invoice,preview_hash=first["preview_hash"],with_act=True,with_detail=True,seller=bank),expect=409)
    assert not owner.request("journal",id=order)["documents"]
    month=dict(clinic=f["clinic"],period=f["period"],doctor="all",with_acts="1",use_credit="0")
    bundle=owner.request("journal-month-documents",**month)
    assert bundle["bank_check"]==first["bank_check"] and bundle["invoices"]==bundle["acts"]==1
    command=dict(month,preview_hash=bundle["preview_hash"])
    owner.request("journal-month-prepare",dict(command,offset=0),expect=409)
    owner.request("journal-month-issue",command,expect=409)
    group=dict(mode="handoff",period=f["period"],orders=order,clinic=f["clinic"],use_credit="0")
    draft=owner.request("period-document-preview",**group)
    assert draft["bank_check"]==first["bank_check"]
    owner.request("period-document-issue",dict(group,preview_hash=draft["preview_hash"]),expect=409)
    assert bundle==owner.request("journal-month-documents",**month)
    files={}
    for kind in ("detail","act","work_order"):
        doc=owner.request("document-preview",id=order,kind=kind)
        assert "bank_check" not in doc
        identifier=owner.request("issue",dict(id=order,kind=kind,preview_hash=doc["preview_hash"]))["id"]
        files[identifier]=pdf_bytes(owner,identifier)
    prior=preview()
    assert prior["bank_check"]==first["bank_check"]
    key=str(uuid.uuid4())
    saved=owner.request("settings-bank",dict(bank,name="Чужое имя",phone="200",inn="1111111111"),key=key)
    assert saved==owner.request("settings-bank",dict(bank,name="Чужое имя",phone="200",inn="1111111111"),key=key)
    owner.request("settings-bank",dict(bank,bank_name="Старое значение"),expect=409)
    owner.request("settings",dict(bank_version=bank["bank_version"],phone="300"),expect=409)
    fresh=owner.request("settings")
    for field in ("phone","name","inn","bank_details"):
        assert fresh[field]==settings[field]
    for field in ("bank_name","bik","bank_account","correspondent_account"):
        assert fresh[field]==bank[field]
    updated=preview()
    assert updated["snapshot"]["seller"]["bik"]==bank["bik"] and "bank_check" not in updated
    owner.request("issue",dict(invoice,preview_hash=prior["preview_hash"]),expect=409)
    owner.request("issue",invoice,expect=409)
    owner.request("period-document-issue",dict(group,preview_hash=draft["preview_hash"]),expect=409)
    issued=admin.request("issue",dict(invoice,preview_hash=updated["preview_hash"]))
    doc=owner.request("document",id=issued["id"])
    assert int(doc["number"])==1 and doc["snapshot"]["seller"]==updated["snapshot"]["seller"]
    files[doc["id"]]=pdf_bytes(book,doc["id"])
    owner.request("settings",dict(bank_account="",bank_name="Второй банк"))
    assert preview()==updated and owner.request("issue",invoice)["id"]==doc["id"]
    for identifier,content in files.items():
        assert pdf_bytes(owner,identifier)==content
    assert owner.request("journal",id=order)["balance"]==900000
    edit=dict(id=doc["id"],revision=1,client=dict(address="Контрольный адрес"))
    other.request("document-revise",edit,expect=404)
    book.request("document-revise",edit,expect=403)
    detail=next(i for i in files if owner.request("document",id=i)["kind"]=="detail")
    admin.request("document-revise",dict(edit,id=detail))
    assert owner.request("document",id=detail)["snapshot"]["client"]["address"]=="Контрольный адрес"
    assert pdf_bytes(owner,detail+"&version=1")==files[detail] and pdf_bytes(owner,detail)!=files[detail]
    assert pdf_bytes(owner,doc["id"])==files[doc["id"]]
    print("PASS T22. Missing bank blocks invoice, group and month before issue. Unrelated papers allowed. Stale and cross-lab rejected, one invoice #1, four PDFs unchanged.")


if __name__=="__main__":
    exercise()
