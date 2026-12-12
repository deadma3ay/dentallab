import base64
import json
import subprocess
import uuid

from smoke import Client, ORIGIN, has_notification, sample_photo
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json",encoding="utf-8") as file:
        fixture=json.load(file)
    owner=sign_in(fixture["email"],fixture["password"])
    buyer=sign_in(fixture["clinic_email"],fixture["password"])
    clinic_account=buyer.session()
    assert not clinic_account["support_operator"]
    suffix=uuid.uuid4().hex[:8]
    request=dict(subject="QA обращение "+suffix,body="QA ошибка интерфейса",
                 photos=[base64.b64encode(sample_photo()).decode("ascii")])
    key=str(uuid.uuid4())
    ticket=owner.request("support-create",request,key=key)["id"]
    assert owner.request("support-create",request,key=key)["id"]==ticket
    own=owner.request("support-ticket",id=ticket)
    assert own["ticket"]["state"]=="open" and len(own["messages"])==1
    photo=own["messages"][0]["photos"][0]
    buyer.request("support-ticket",id=ticket,expect=404)
    buyer.request("support-photo",id=photo,expect=404)
    buyer.request("support-tickets",desk="1",expect=403)
    buyer.request("support-reply",dict(id=ticket,desk="1",body="QA чужой ответ"),expect=403)
    Client().request("support-ticket",id=ticket,expect=401)

    customer_ticket=buyer.request("support-create",dict(subject="QA клиника "+suffix,body="QA частное обращение"))["id"]
    assert buyer.request("support-ticket",id=customer_ticket)["ticket"]["id"]==customer_ticket
    owner.request("support-ticket",id=customer_ticket,expect=404)
    report=owner.request("support-tickets",state="open",q=suffix)
    assert [row["id"] for row in report["rows"]]==[ticket]

    admin=["php8.5","server/admin.php"]
    subprocess.run([*admin,"support-grant",clinic_account["email"]],check=True,capture_output=True)
    try:
        assert buyer.session()["support_operator"]
        rows=buyer.request("support-tickets",desk="1",q=suffix)["rows"]
        assert {row["id"] for row in rows}=={ticket,customer_ticket}
        assert buyer.request("support-ticket",id=ticket,desk="1")["ticket"]["id"]==ticket
        url=f"{ORIGIN}/api.php?action=support-photo&desk=1&id={photo}"
        with buyer.http.open(url,timeout=15) as result:
            data=result.read()
            assert result.headers["Content-Type"]=="image/jpeg" and result.headers["Cache-Control"]=="no-store"
            assert data.startswith(b"\xff\xd8") and b"fixture metadata" not in data
        buyer.request("settings",expect=403)
        reply=dict(id=ticket,desk="1",body="QA ответ оператора")
        key=str(uuid.uuid4())
        assert buyer.request("support-reply",reply,key=key)==buyer.request("support-reply",reply,key=key)
        assert has_notification(owner,"support_reply",ticket)
        answered=owner.request("support-ticket",id=ticket)
        assert answered["ticket"]["state"]=="answered" and len(answered["messages"])==2
        assert answered["messages"][-1]["author"]=="Поддержка"
        assert next(row for row in owner.request("notifications")["rows"] if row["reference_id"]==ticket)["read_at"]
        owner.request("support-reply",dict(id=ticket,body="QA уточнение"))
        assert buyer.request("support-ticket",id=ticket,desk="1")["ticket"]["state"]=="open"
        buyer.request("support-status",dict(id=ticket,desk="1",state="closed"))
        owner.request("support-reply",dict(id=ticket,body="QA закрыто"),expect=409)
        owner.request("support-status",dict(id=ticket,state="open"))
        assert owner.request("support-ticket",id=ticket)["ticket"]["state"]=="open"
    finally:
        subprocess.run([*admin,"support-revoke",clinic_account["email"]],check=True,capture_output=True)

    assert not buyer.session()["support_operator"]
    buyer.request("support-ticket",id=ticket,desk="1",expect=403)
    buyer.request("support-photo",id=photo,desk="1",expect=403)
    buyer.request("support-ticket",id=ticket,expect=404)
    audit=json.loads(subprocess.check_output([*admin,"support-audit"]))
    actions={entry["action"] for entry in audit if entry["operator_id"]==clinic_account["id"] and entry["ticket_id"]==ticket}
    assert actions=={"read","photo","reply","close"},actions
    print("OK: private tickets and screenshots, operator queue, audited access, idempotent reply, notifications, reopen and revocation")


if __name__=="__main__":
    main()
