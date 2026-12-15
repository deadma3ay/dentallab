"""Separate invoice, correction, return and reversal grants. Isolated PostgreSQL only."""
from datetime import datetime
import os
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup
from supply_roles import sign_in,invite,grant_finance
from finance_shift import delivered,pdf_bytes
from smoke import Client,ORIGIN,owner_token


def fixture():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    book,_=invite(owner,"accountant",uuid.uuid4().hex,uuid.uuid4().hex[:8])
    orders=[delivered(f,owner,tech,day) for _ in range(3)]
    return dict(email=owner,administrator=admin,accountant=book),dict(
        orders=orders,clinic=f["clinic"],day=day,period=day[:7])


def exercise():
    users,f=fixture()
    owner,admin,book=users.values()
    member=book.session()["id"]
    single,b,c=f["orders"]
    clinic=f["clinic"]
    job=dict(id=single,kind="invoice")
    group=dict(mode="handoff",period=f["period"],orders=b+","+c,clinic=clinic,use_credit="0")
    staff=lambda:next(r for r in owner.request("staff")["accounts"] if r["id"]==member)
    first=staff()
    assert not any(first[k] for k in ("issue","correction","refund","reversal"))
    config=dict(id=member,finance_version=first["finance_version"],issue=True,correction=False,refund=False,reversal=False)
    other=Client()
    other.register("Отдельная лаборатория",owner_token(),uuid.uuid4().hex)
    other.request("staff-finance-access",config,expect=409)
    for client in (admin,book):
        client.request("staff-finance-access",config,expect=403)
    book.request("document-orders",expect=403)
    book.request("document-preview",**job,expect=403)
    book.request("period-document-preview",**group,expect=403)
    book.request("billing-preparations",mode="handoff",expect=403)
    for action in ("issue","period-document-issue","advance-release","receipt-void","allocation-reverse",
                   "payment-transfer-reverse","advance-refund","payment-refund","invoice-correction"):
        book.request(action,{},expect=403)
    key=str(uuid.uuid4())
    grant=owner.request("staff-finance-access",config,key=key)
    assert owner.request("staff-finance-access",config,key=key)==grant
    owner.request("staff-finance-access",dict(config,refund=True),expect=409)
    v=staff()["finance_version"]
    assert v!=config["finance_version"]
    for action in ("journal","order","settings","staff","journal-month-documents"):
        book.request(action,id=single,expect=403)
    book.request("billing-preparations",mode="monthly",expect=403)
    book.request("period-document-preview",**dict(group,mode="monthly"),expect=403)
    book.request("document-preview",id=single,kind="work_order",expect=403)
    book.request("document-preview",id=single,kind="invoice",with_act="1",expect=403)
    book.request("document-orders",kind="work_order",expect=403)
    book.request("document-preview",id=str(uuid.uuid4()),kind="invoice",expect=404)
    for page in [book.request("billing-preparations",mode="handoff",page=1),book.request("document-orders",page=1)]:
        assert len(page["rows"])==3 and not page["doctors"]
        assert not any(r.get(k) for r in page["rows"] for k in ("doctor","doctor_id","case_code","title","clinic_reference"))
    draft=book.request("document-preview",**job)
    assert "doctor" not in draft["snapshot"] and draft["finance_version"]==v
    issue=dict(job,preview_hash=draft["preview_hash"],finance_version=v)
    for extra in [dict(with_act=True),dict(with_detail=True),dict(kind="act"),dict(kind="work_order")]:
        book.request("issue",dict(issue,**extra),expect=403)
    grant_finance(owner,book)
    book.request("issue",issue,expect=403)
    new=grant_finance(owner,book,"issue")
    book.request("issue",issue,expect=409)
    assert not owner.request("journal",id=single)["documents"]
    issue.update(finance_version=new)
    rid=str(uuid.uuid4())
    doc=book.request("issue",issue,key=rid)["id"]
    assert book.request("issue",issue,key=rid)["id"]==doc
    assert book.request("document",id=doc)["number"]==1
    draft=book.request("period-document-preview",**group)
    assert draft["total"]==1800000 and all("doctor" not in r for r in draft["snapshot"]["orders"])
    post=dict(group,preview_hash=draft["preview_hash"],finance_version=new)
    book.request("period-document-issue",dict(post,mode="monthly"),expect=403)
    result=book.request("period-document-issue",post)
    assert list(result["documents"])==["invoice"]
    combined=result["id"]
    original=pdf_bytes(book,combined)
    assert book.request("document",id=combined)["number"]==2
    correction=dict(id=combined,order_id=b,amount="100",direction="decrease",reason="Уточнение",correction_count=0)
    book.request("invoice-correction",dict(correction,finance_version=new),expect=403)
    v=grant_finance(owner,book,"correction")
    book.request("issue",issue,key=rid,expect=403)
    correction.update(finance_version=v)
    key=str(uuid.uuid4())
    applied=book.request("invoice-correction",correction,key=key)
    assert book.request("invoice-correction",correction,key=key)==applied
    book.request("invoice-correction",correction,expect=409)
    assert book.request("document",id=combined)["effective_total"]==1790000 and pdf_bytes(book,combined)==original
    book.request("payment",dict(id=doc,amount="10000",reference="Платёж 1",overpayment_confirmed=True,expected_balance=900000,invoice_revision=1,confirmed_excess=100000))
    transfer=book.request("payment-transfer",dict(id=doc,target_id=combined,reason="Перенос",amount="500"))
    reverse=dict(id=doc,transfer=transfer["id"],reason="Повтор")
    refund=dict(id=doc,amount="50",reference="Возврат 1",reason="Переплата")
    book.request("payment-refund",dict(refund,finance_version=v),expect=403)
    v=grant_finance(owner,book,"refund")
    book.request("payment-refund",dict(refund,finance_version=v))
    book.request("payment-transfer-reverse",dict(reverse,finance_version=v),expect=403)
    v=grant_finance(owner,book,"reversal")
    book.request("payment-refund",dict(refund,finance_version=v),expect=403)
    book.request("payment-transfer-reverse",dict(reverse,finance_version=v))
    assert book.request("document",id=doc)["applied_paid"]==995000
    payment=book.request("advance-receive",dict(clinic=clinic,amount="125",reference="Платёж 2"))
    book.request("receipt-void",dict(clinic=clinic,advance=payment["id"],reason="Ошибка",finance_version=v))
    advances=book.request("clinic-advances",clinic=clinic)
    assert int(advances["available"])==0 and advances["rows"][0]["voided_at"],advances
    owner.request("staff-access",dict(id=member,enabled=False))
    owner.request("staff-access",dict(id=member,enabled=True))
    renewed=staff()
    assert not renewed["reversal"] and renewed["finance_version"]!=v
    owner.request("staff-finance-access",dict(config,finance_version=v),expect=409)
    root=admin.session()["id"]
    linked=owner.request("staff-role-add",dict(id=root,role="accountant"))["id"]
    admin.request("workspace-select",dict(id=linked))
    linked_version=grant_finance(owner,admin,"refund")
    assert admin.request("document",id=doc)["finance_access"]["refund"]
    admin.request("workspace-select",dict(id=root))
    admin.session()
    admin.request("payment-refund",dict(refund,finance_version=linked_version),expect=403)
    for state in [False,True]:
        owner.request("staff-access",dict(id=root,enabled=state))
    pair=next(r for r in owner.request("staff")["accounts"] if r["id"]==linked)
    assert not pair["refund"] and pair["finance_version"]!=linked_version
    print("PASS linked role. Administrator and accountant stay separate. Suspending login revokes additional rights.")
    print("PASS grants. Stale and replay denied, 3 orders, two invoices, 17900 corrected, PDF unchanged, 9950 net, reversal, no restore on reactivation.")


if __name__=="__main__":
    exercise()
