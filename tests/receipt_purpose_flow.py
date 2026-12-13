"""Bank purpose through the real request handlers on the disposable PostgreSQL fixture only."""
import io
import json
import os
import uuid
import zipfile
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from finance_shift import delivered, pdf_bytes
from supply_roles import sign_in, invite
from smoke import Client, owner_token, ORIGIN


def exercise(f):
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    owner,tech,admin=[sign_in(f[k],f["password"]) for k in ("email","technician","administrator")]
    other=Client()
    other.register("Other lab",owner_token(),f["password"])
    book,_=invite(owner,"accountant",f["password"],uuid.uuid4().hex[:8])
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    first,second,third=[delivered(f,owner,tech,day) for _ in range(3)]
    preview=owner.request("document-preview",id=third,kind="invoice")
    invoice=owner.request("issue",dict(id=third,kind="invoice",preview_hash=preview["preview_hash"]))["id"]
    number=book.request("document",id=invoice)["number"]
    original=pdf_bytes(book,invoice)
    card=lambda order: owner.request("journal",id=order)
    purpose=f"Оплата по счёту № {number}, наряд № {card(second)['number']}"
    q=dict(clinic=f["clinic"])
    cmd=dict(q,received_on=day,method="bank",reference="ПП-581",amount="11000.25",purpose=purpose)
    for client in (tech,admin):
        client.request("receipt-plan",cmd,expect=403)
    other.request("receipt-plan",cmd,expect=404)
    plan=book.request("receipt-plan",cmd)
    assert plan["purpose"]["count"]==2 and [r["order_id"] for r in plan["rows"]]==[third,third,second]
    assert [r["amount"] for r in plan["rows"]]==[450000,450000,200025]
    assert not owner.request("clinic-advances",**q)["rows"]
    post=dict(cmd,version=plan["version"])
    book.request("receipt-confirm",dict(post,purpose="Счёт № "+str(number)),expect=409)
    with ThreadPoolExecutor(max_workers=2) as pool:
        a,b=list(pool.map(lambda c:c.request("receipt-confirm",post),[book,owner]))
    assert a==b
    assert [card(o)["balance"] for o in (first,second,third)]==[900000,699975,0]
    assert book.request("document",id=invoice)["applied_paid"]==900000
    assert pdf_bytes(book,invoice)==original
    history,=book.request("clinic-advances",**q)["rows"]
    assert history["payment_purpose"]==plan["purpose"]
    assert int(history["available"])==0
    assert len(book.request("advance-moves",**q,id=a["id"]))==3
    assert int(book.request("reconciliation",**q,**{"from":day,"to":day})["paid"])==1100025
    with owner.http.open(ORIGIN+"/api.php?action=lab-export",timeout=30) as res:
        with zipfile.ZipFile(io.BytesIO(res.read())) as archive:
            saved,=map(json.loads,archive.read("data/clinic_advances.jsonl").splitlines())
            details=saved["payment_purpose"]
            assert (json.loads(details) if isinstance(details,str) else details)==plan["purpose"]
    print("PASS purpose API, concurrent owner and accountant, one posting, 11000.25, three allocations, exact scope, frozen PDF, history and export")


if __name__=="__main__":
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
