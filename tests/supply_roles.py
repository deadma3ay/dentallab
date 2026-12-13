import base64
import json
import urllib.parse
import uuid

from smoke import Client, ORIGIN, has_notification


def sign_in(email, password):
    client=Client()
    client.session()
    client.request("login",dict(email=email,password=password))
    client.session()
    return client


def invite(owner,role,password,suffix):
    email=f"qa-{role}-{suffix}@example.test"
    token=owner.request("invite-staff",dict(email=email,role=role))["token"]
    client=Client()
    client.session()
    client.request("register",dict(token=token,email=email,name="QA "+role,password=password))
    account=client.session()
    assert account["role"]==role
    return client,account


def grant_finance(owner,book,*enabled):
    member=book.session()["id"]
    row=next(r for r in owner.request("staff")["accounts"] if r["id"]==member)
    rights={k:k in enabled for k in ("issue","refund","correction","reversal")}
    owner.request("staff-finance-access",dict(rights,id=member,finance_version=row["finance_version"]))
    access=book.request("documents",finance="1")["finance_access"]
    assert all(access[key]==value for key,value in rights.items())
    return access["version"]


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    suffix=uuid.uuid4().hex[:8]
    receiver,receiver_user=invite(owner,"storekeeper",fixture["password"],suffix)
    purchaser,purchaser_user=invite(owner,"purchaser",fixture["password"],suffix)
    assert {row["role"] for row in owner.request("staff")["accounts"]}>={"accountant","storekeeper","purchaser"}
    assert all(row["role"]=="accountant" for row in owner.request("accounting-staff")["accounts"])
    owner.request("accountant-access",dict(id=receiver_user["id"],enabled=False),expect=404)
    for member in (receiver,purchaser):
        for action in ("orders","settings","staff","document","finance-clinics","production-queue","clinic-chat"):
            member.request(action,expect=403)
        member.request("payment",{},expect=403)
        member.request("invite-staff",dict(role="owner"),expect=403)

    material=receiver.request("material",dict(name="QA материал",sku="QA-ROLE-"+suffix,unit="г",minimum="3",target="3"))["id"]
    assert has_notification(purchaser,"stock",material)
    receiver.request("suppliers",expect=403)
    receiver.request("stock-expiry-policy",dict(material=material,block_expired=True),expect=403)
    purchaser.request("stock-receipt",dict(material=material,quantity="1"),expect=403)
    purchaser.request("stock-lot-audit",{},expect=403)
    assert "movements" not in purchaser.request("material",id=material)
    supplier=purchaser.request("supplier",dict(name="QA поставщик "+suffix,email="qa@example.test"))["id"]
    receiver.request("supplier",id=supplier,expect=403)
    purchaser.request("supplier-auto",dict(id=supplier,auto_email=True,auto_budget="100"),expect=403)
    vendor=dict(supplier_id=supplier,material_id=material,supplier_sku="S-"+suffix,preferred=True,unit_price="25",auto_limit="10")
    owner.request("supplier-material",vendor)
    purchaser.request("supplier-material",dict(vendor,auto_limit="99"))
    assert int(owner.request("material",id=material)["suppliers"][0]["auto_limit"])==10000
    purchaser.request("supplier-material",dict(vendor,unit_price="28",auto_limit="99"))
    assert int(owner.request("material",id=material)["suppliers"][0]["auto_limit"])==0
    batch=purchaser.request("purchase-prepare",dict(supplier_id=supplier))["id"]
    receiver.request("purchase-batch",id=batch,expect=404)
    receiver.request("purchase-pdf",id=batch,expect=403)
    url=ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="purchase-pdf",id=batch))
    with purchaser.http.open(url,timeout=20) as response:
        purchase_pdf=response.read()
        assert response.headers["Content-Type"]=="application/pdf" and purchase_pdf.startswith(b"%PDF-")
    purchaser.request("purchase-sent",dict(id=batch))
    purchaser.request("supplier-invoice",dict(id=batch,invoice_number=suffix,invoice_date="2026-12-01",invoice_amount="84"))
    pay=dict(id=batch,paid_on="2026-12-02",payment_reference=suffix)
    purchaser.request("purchase-paid",pay,expect=403)
    receiver.request("purchase-paid",pay,expect=403)
    owner.request("purchase-paid",pay)
    assert has_notification(receiver,"purchase_paid",batch)
    current=receiver.request("purchase-batch",id=batch)
    assert not {"invoice_amount","invoice_file","payment_reference","recipient","party_snapshot"}.intersection(current)
    file_upload=dict(id=batch,attachment=dict(name="QA invoice.pdf",base64=base64.b64encode(purchase_pdf).decode("ascii")))
    receiver.request("supplier-invoice-attachment",file_upload,expect=403)
    receiver.request("supplier-invoice-pdf",id=batch,expect=403)
    purchaser.request("supplier-invoice-attachment",file_upload)
    invoice_url=ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="supplier-invoice-pdf",id=batch))
    with purchaser.http.open(invoice_url,timeout=20) as response:
        assert response.read()==purchase_pdf
    line=current["items"][0]["id"]
    receipt=dict(id=batch,checked=True,quantities={line:"1"},lots={line:dict(lot="QA-A")})
    purchaser.request("purchase-check",receipt,expect=403)
    receiver.request("purchase-check",receipt)
    assert has_notification(purchaser,"purchase_short",batch)
    partial=purchaser.request("purchase-batch",id=batch)
    assert partial["status"]=="partial" and partial["discrepancy"]
    receiver.request("purchase-check",dict(receipt,quantities={line:"2"},lots={line:dict(lot="QA-B")}))
    assert purchaser.request("purchase-batch",id=batch)["status"]=="received"
    storage=receiver.request("material",id=material)
    assert int(storage["stock"])==3000 and len(storage["lots"])==2 and storage["movements"][0]["author"]==receiver_user["name"]
    lot=next(row for row in storage["lots"] if row["label"]=="QA-A")
    receiver.request("stock-lot-audit",dict(material=material,kind="count",lot_id=lot["id"],expected_remaining=1000,
                                          quantity="0.5",reason="QA пересчёт"))
    assert int(receiver.request("material",id=material)["stock"])==2500
    owner.request("staff-access",dict(id=purchaser_user["id"],enabled=False))
    purchaser.request("suppliers",expect=401)
    print("OK: separated supplier and warehouse roles, paid handoff, partial receipts, inventory and revocation")


if __name__=="__main__":
    main()
