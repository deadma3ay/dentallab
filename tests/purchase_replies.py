"""Exercise the actual MIME parser, CLI importer, role-scoped inbox and HTTP commands, without a mailbox."""
from email.message import EmailMessage
import os
import runpy
import secrets
import urllib.parse
import urllib.error
import uuid
from smoke import Client, ORIGIN, owner_token, has_notification
from supply_roles import invite


def lab():
    owner=Client()
    password=secrets.token_urlsafe(24)
    owner.register("Почта закупок",owner_token(),password)
    return owner,owner.session()["lab_id"],password


def prepare(owner,sender,send=True):
    suffix=uuid.uuid4().hex[:8]
    vendor=owner.request("supplier",dict(name="QA "+suffix,email=sender))["id"]
    material=owner.request("material",dict(name="QA",sku=suffix,unit="г",minimum="1",target="2"))["id"]
    owner.request("supplier-material",dict(supplier_id=vendor,material_id=material,supplier_sku=suffix,
        preferred=True,unit_price="100"))
    batch=owner.request("purchase-prepare",dict(supplier_id=vendor))["id"]
    if send:
        owner.request("purchase-sent",dict(id=batch))
    return batch


def exercise():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    receive=runpy.run_path("scripts/receive-supplier-mail.py")["import_message"]
    owner,lab_id,secret=lab()
    purchaser,_=invite(owner,"purchaser",secret,uuid.uuid4().hex[:8])
    store,_=invite(owner,"storekeeper",secret,uuid.uuid4().hex[:8])
    other,other_id,_=lab()
    sender="same@example.test"
    a=prepare(owner,sender)
    b=prepare(owner,sender)
    pending=prepare(owner,sender,False)
    unrelated=prepare(owner,"other@example.test")
    foreign=prepare(other,sender)
    pdf=b"%PDF-1.6\nQA-reply-1\n%%EOF"

    def mail(ids=(),source=sender,file=pdf,lab=None):
        msg=EmailMessage()
        msg["From"]=source
        msg["To"]="inbox@example.test"
        msg["Subject"]="Ответ "+" ".join("[DL-"+v+"]" for v in ids)
        msg.set_content("Private content is kept in the mailbox only")
        if file:
            msg.add_attachment(file,maintype="application",subtype="pdf",filename="Счёт.pdf")
        return receive(msg.as_bytes(),lab)

    reply=lambda who=purchaser,**args: who.request("purchase-workspace",**args)["replies"]
    batch=lambda id: purchaser.request("purchase-batch",id=id)
    assert mail()==mail([a,foreign])==mail([a],lab=other_id)==0
    assert reply()["count"]==reply(other)["count"]==0
    assert mail(lab=lab_id)==mail(lab=lab_id)==0
    row,=reply()["rows"]
    assert row["reason"]=="missing_ref" and {r["id"] for r in row["candidates"]}=={a,b}
    assert reply(other)["count"]==0 and reply(store) is None
    review=row["id"]
    assert has_notification(purchaser,"purchase_reply_review",review)
    assert has_notification(owner,"purchase_reply_review",review)
    url=ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="supplier-invoice-inbox-pdf",review=review))
    with purchaser.http.open(url) as result:
        assert result.read()==pdf
    for actor,code in [(other,404),(store,403)]:
        try:
            actor.http.open(url)
        except urllib.error.HTTPError as error:
            assert error.code==code
        else:
            raise AssertionError("Wrong scope")
    action="purchase-reply-review"
    link=dict(id=review,decision="attach",batch_id=a,confirmed=True)
    store.request(action,link,expect=403)
    other.request(action,link,expect=404)
    for wrong in [unrelated,pending,foreign]:
        owner.request(action,dict(link,batch_id=wrong),expect=409)
    owner.request(action,dict(link,confirmed=False),expect=422)
    key=str(uuid.uuid4())
    saved=purchaser.request(action,link,key=key)
    assert saved==purchaser.request(action,link,key=key)
    owner.request(action,link,expect=409)
    assert reply()["count"]==0 and not has_notification(purchaser,"purchase_reply_review",review)
    assert len(batch(a)["invoice_inbox"])==1 and not batch(b)["invoice_inbox"] and batch(a)["status"]=="sent"
    assert not batch(a)["invoice_number"] and mail(lab=lab_id)==0 and not reply()["count"]
    assert mail([a])==0 and not reply()["count"]
    print("PASS dedicated mailbox, no guessing across labs, PDF access, correct recipient, one reattach, no automatic invoice or payment")
    assert mail([b],file=b"invalid")==0
    nofile,=reply()["rows"]
    assert nofile["reason"]=="missing_pdf" and not nofile["original_name"] and not nofile["candidates"]
    dismiss=dict(id=nofile["id"],decision="dismiss",note="Запросили PDF по телефону")
    owner.request(action,dict(dismiss,note=""),expect=422)
    purchaser.request(action,dismiss)
    assert mail([a,b],file=pdf.replace(b"-1",b"-2"))==0
    assert mail([pending],file=pdf.replace(b"-1",b"-3"))==0
    assert mail([b],"outsider@example.test",lab=lab_id)==0
    rows={r["reason"]:r for r in reply()["rows"]}
    assert sorted(rows)==["address","ambiguous","pending"] and not rows["address"]["original_name"]
    assert mail([b],file=pdf.replace(b"-1",b"-4"))==1
    assert mail([b],file=pdf.replace(b"-1",b"-4"))==0
    assert len(batch(b)["invoice_inbox"])==1
    for n in range(10):
        assert mail([a,b],file=pdf.replace(b"-1",("-test"+str(n)).encode()))==0
    first,second=reply(),reply(reply_page=2)
    assert first["count"]==13 and len(second["rows"])==3
    assert not {r["id"] for r in first["rows"]}.intersection(r["id"] for r in second["rows"])
    assert reply(review=review)["count"]==13
    focus=second["rows"][-1]["id"]
    assert reply(review=focus)["rows"][0]["id"]==focus
    print("PASS missing PDF, dismissal reason, ambiguity, address mismatch, pending delivery, automatic match, 13 unresolved replies in 2 pages")
    return lab_id


if __name__=="__main__":
    exercise()
