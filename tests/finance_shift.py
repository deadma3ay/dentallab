"""FN01–FN02 HTTP checks. Only run with a fresh synthetic journal_shift lab."""
from concurrent.futures import ThreadPoolExecutor
import csv
import hashlib
import io
import json
import zipfile
from datetime import datetime
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in, invite, grant_finance
from smoke import ORIGIN


def pdf_bytes(client,doc):
    with client.http.open(ORIGIN+"/api.php?action=pdf&id="+doc,timeout=20) as res:
        body=res.read()
        assert body.startswith(b"%PDF-")
        return body


def verify_original(owner,doc,expected):
    assert pdf_bytes(owner,doc)==expected
    with owner.http.open(ORIGIN+"/api.php?action=lab-export",timeout=30) as res:
        with zipfile.ZipFile(io.BytesIO(res.read())) as archive:
            files=map(json.loads,archive.read("data/document_pdf_files.jsonl").splitlines())
            entry=next(r for r in files if r["document_id"]==doc and r["revision"]==1)
            assert archive.read(entry["export_path"])==expected
            assert entry["sha256"]==hashlib.sha256(expected).hexdigest()


def delivered(f,owner,tech,day):
    q=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**q)
    key=uuid.uuid4().hex[:8]
    order=owner.request("journal-create",dict(q,version=quote["version"],kind="single",teeth=["11","12"],
        branch=f["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital","digital"],
        clinic_reference="Тест-"+key))["id"]
    owner.request("production-source",dict(order_id=order,reference="QA-"+key))
    for task in tech.request("production-queue",order=order):
        work=dict(order_id=order,id=task["id"])
        tech.request("production-start",work)
        tech.request("production-finish",work)
    owner.request("production-quality",dict(order_id=order,checked=True))
    card=owner.request("journal",id=order)
    owner.request("journal-handoff",dict(id=order,item_ids=[i["id"] for i in card["items"]],
        handed_on=day,recipient="Тестовый получатель"))
    return order


def exercise(f):
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner,tech,admin=[sign_in(f[k],f["password"]) for k in ("email","technician","administrator")]
    assert owner.session()["lab_id"]==f["lab"] and owner.request("journal",filter="all")["count"]==0
    book,_=invite(owner,"accountant",f["password"],uuid.uuid4().hex[:8])
    orders=[delivered(f,owner,tech,day) for _ in range(3)]
    q=dict(clinic=f["clinic"])
    cash=dict(q,received_on=day,method="bank",reference="Оплата 102",note="Два наряда",amount="11000.25",auto=True)
    admin.request("receipt-plan",cash,expect=403)
    tech.request("receipt-targets",**q,expect=403)
    assert book.request("receipt-targets",**q)["count"]==6
    restricted=book.request("receipt-plan",dict(cash,order=orders[2]))
    assert restricted["free"]==200025 and {r["order_id"] for r in restricted["rows"]}=={orders[2]}
    draft=lambda order: owner.request("document-preview",id=order,kind="invoice")
    old=draft(orders[0])
    preview=book.request("receipt-plan",cash)
    assert [row["amount"] for row in preview["rows"]]==[450000,450000,200025]
    command=dict(cash,version=preview["version"])
    with ThreadPoolExecutor(max_workers=2) as pool:
        a,b=list(pool.map(lambda client: client.request("receipt-confirm",command),[book,owner]))
    assert a==b
    owner.request("issue",dict(id=orders[0],kind="invoice",preview_hash=old["preview_hash"]),expect=409)
    def issue(order):
        d=draft(order)
        return owner.request("issue",dict(id=order,kind="invoice",preview_hash=d["preview_hash"]))["id"]
    docs=[issue(o) for o in orders[:2]]
    original=pdf_bytes(book,docs[0])
    def invoice(n):
        return book.request("document",id=docs[n])
    assert [invoice(i)["applied_paid"] for i in range(2)]==[900000,200025]
    assert [owner.request("journal",id=o)["balance"] for o in orders]==[0,699975,900000]
    assert [i["outstanding"] for i in owner.request("journal",id=orders[1])["items"]]==[249975,450000]
    assert all("outstanding" not in i for i in admin.request("journal",id=orders[1])["items"])
    report=lambda: book.request("reconciliation",**q,**{"from":day,"to":day})
    assert int(report()["paid"])==1100025 and int(report()["closing"])==1599975
    book.request("payment",dict(id=docs[1],reference=cash["reference"],amount="1"),expect=409)
    moves=book.request("advance-moves",**q,id=a["id"])
    undo=dict(q,advance=a["id"],allocation=next(m["id"] for m in moves if m["invoice_id"]==docs[1]),reason="QA")
    book.request("allocation-reverse",undo,expect=403)
    grant=grant_finance(owner,book,"reversal")
    book.request("allocation-reverse",dict(undo,finance_version=grant))
    owner.request("allocation-reverse",undo)
    assert int(invoice(1)["applied_paid"])==0 and invoice(1)["snapshot"]["paid_before_issue"]==200025
    assert owner.request("journal",id=orders[1])["balance"]==900000
    assert int(report()["closing"])==1599975
    book.request("payment",dict(id=docs[0],amount="1000",reference="QA 202",overpayment_confirmed=True,expected_balance=0,invoice_revision=1,confirmed_excess=100000))
    transfer=book.request("payment-transfer",dict(id=docs[0],target_id=docs[1],reason="QA",amount="500"))
    reverse=dict(id=docs[0],transfer=transfer["id"],reason="QA")
    grant_finance(owner,book)
    book.request("payment-transfer-reverse",dict(reverse,finance_version=grant),expect=403)
    owner.request("payment-transfer-reverse",reverse)
    assert [invoice(i)["applied_paid"] for i in range(2)]==[1000000,0]
    assert int(report()["closing"])==1499975
    verify_original(owner,docs[0],original)
    with book.http.open(ORIGIN+"/api.php?action=reconciliation-pdf&clinic="+q["clinic"]+"&from="+day+"&to="+day,timeout=20) as res:
        assert res.read().startswith(b"%PDF-")
    with book.http.open(ORIGIN+"/api.php?action=reconciliation-csv&clinic="+q["clinic"]+"&from="+day+"&to="+day,timeout=20) as res:
        rows=list(csv.reader(io.StringIO(res.read().decode("utf-8-sig")),delimiter=";"))
        assert len(rows)==int(report()["count"])+3 and rows[-1][-1]=="14999,75"
    print("FN01–02 HTTP OK. Concurrent receipt, access, journal, stale invoice, snapshot, transfer, reconciliation PDF + CSV.")
    return dict(orders=orders,documents=docs)


if __name__=="__main__":
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
