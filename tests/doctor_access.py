import base64
import json
import urllib.error
import urllib.parse
import uuid
from datetime import datetime
from zoneinfo import ZoneInfo

from smoke import Client, ORIGIN, sample_photo
from supply_roles import sign_in


def binary(client, action, identifier, content_type=None, denied=False):
    url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action=action, id=identifier))
    try:
        with client.http.open(url, timeout=15) as result:
            assert not denied and result.headers["Content-Type"] == content_type
    except urllib.error.HTTPError as error:
        assert denied and error.code == 404, (action, error.code)


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    suffix = uuid.uuid4().hex[:8]
    clinic = owner.request("clinic", dict(name="QA врач " + suffix))["id"]
    doctor_a = owner.request("clinic-doctor", dict(clinic=clinic, name="QA Врач А"))["id"]
    doctor_b = owner.request("clinic-doctor", dict(clinic=clinic, name="QA Врач Б"))["id"]
    access = owner.request("invite", dict(id=clinic, clinic_doctor_id=doctor_a))["token"]
    doctor = Client()
    doctor.register("QA Врач А", access, fixture["password"])
    member = doctor.session()
    assert member["clinic_doctor_id"] == doctor_a
    assert [row["id"] for row in doctor.request("clinic-doctors")] == [doctor_a]
    assert owner.request("clinic-workspace-members", id=clinic)["members"][0]["id"] == member["id"]

    sample = dict(title="QA заказ " + suffix, source="digital", priority="normal", due_on="2031-02-01",
                  items=[dict(name="QA конструкция", price="100", quantity=1)])
    own = doctor.request("new-order", sample)["id"]
    assert owner.request("order", id=own)["doctor_id"] == doctor_a
    doctor.request("new-order", dict(sample, doctor_id=doctor_b), expect=403)
    foreign = owner.request("new-order", dict(sample, clinic=clinic, doctor_id=doctor_b))["id"]
    mixed_own = owner.request("new-order", dict(sample, clinic=clinic, doctor_id=doctor_a))["id"]
    mixed_other = owner.request("new-order", dict(sample, clinic=clinic, doctor_id=doctor_b))["id"]
    assert {row["id"] for row in doctor.request("orders")["rows"]} == {own, mixed_own}
    assert doctor.request("dashboard")["active"] == 2
    doctor.request("orders", doctor_id=doctor_b, expect=404)
    doctor.request("order", id=foreign, expect=404)
    doctor.request("cad-files", order=foreign, expect=404)
    doctor.request("message", dict(id=foreign, body="QA"), expect=404)
    doctor.request("clinic-chat", expect=403)
    doctor.request("clinic-chat-send", dict(body="QA"), expect=403)
    image = base64.b64encode(sample_photo()).decode()
    for order in (own, foreign):
        owner.request("message", dict(id=order, body="QA фото", photos=[image]))
        photo = owner.request("order", id=order)["messages"][0]["photos"][0]
        binary(doctor, "chat-photo", photo, "image/jpeg", denied=(order==foreign))
    assert [row["id"] for row in doctor.request("inbox")] == [own]

    visit = dict(kind="pickup", address="QA улица, 73", contact="QA контакт",
                 visit_date="2031-02-01", window_from="10:00", window_to="11:00")
    doctor.request("logistics-new", visit, expect=403)
    doctor.request("logistics-new", dict(visit, order_id=foreign), expect=404)
    own_visit = doctor.request("logistics-new", dict(visit, order_id=own))["id"]
    foreign_visit = owner.request("logistics-new", dict(visit, order_id=foreign))["id"]
    doctor.request("logistics-item", id=foreign_visit, expect=404)
    assert {row["id"] for row in doctor.request("logistics")} == {own_visit}

    owner.request("clinic-billing", dict(id=clinic, mode="monthly"))
    for order in (own, foreign, mixed_own, mixed_other):
        for state in ("accepted", "production", "quality", "ready"):
            owner.request("status", dict(id=order, status=state))

    def issue(order):
        preview = owner.request("document-preview", id=order)
        return owner.request("issue", dict(id=order, kind="invoice", preview_hash=preview["preview_hash"]))["id"]

    own_invoice, foreign_invoice = issue(own), issue(foreign)
    today = datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    period = dict(clinic=clinic, period=today[:7], orders=mixed_own+","+mixed_other)
    draft = owner.request("period-document-preview", **period)
    bundle = owner.request("period-document-issue", dict(period, preview_hash=draft["preview_hash"]))
    mixed_invoice = bundle["id"]
    correction = owner.request("invoice-correction", dict(id=mixed_invoice, order_id=mixed_own, direction="decrease",
        amount="1", reason="QA корректировка"))["id"]
    assert [row["id"] for row in doctor.request("documents")["rows"]] == [own_invoice]
    assert doctor.request("order-documents", id=mixed_own) == []
    assert "invoice_id" not in doctor.request("order", id=mixed_own)
    for forbidden in (foreign_invoice, mixed_invoice):
        doctor.request("document", id=forbidden, expect=404)
        binary(doctor, "pdf", forbidden, denied=True)
    binary(doctor, "correction-pdf", correction, denied=True)
    binary(doctor, "pdf", own_invoice, "application/pdf")
    owner.request("payment", dict(id=foreign_invoice, amount="1", reference="QA-PAY-" + suffix))
    notices = doctor.request("notifications")
    assert any(row["target"] == "document" and row["reference_id"] == own_invoice for row in notices["rows"])
    assert not {foreign, foreign_visit, foreign_invoice, mixed_invoice} & {row["reference_id"] for row in notices["rows"]}
    doctor.request("notification-read-all", {})
    assert doctor.request("notifications", summary="1")["unread"] == 0

    peer_clinic = owner.request("clinic", dict(name="QA основной кабинет " + suffix))["id"]
    peer = Client()
    peer.register("QA сотрудник", owner.request("invite", dict(id=peer_clinic))["token"], fixture["password"])
    primary = peer.session()
    invited = owner.request("clinic-workspace-invite", dict(clinic=clinic, email=primary["email"],
        clinic_doctor_id=doctor_b))["token"]
    peer.request("workspace-accept", dict(token=invited))
    secondary = peer.session()
    assert secondary["clinic_doctor_id"] == doctor_b
    assert {row["id"] for row in peer.request("orders")["rows"]} == {foreign, mixed_other}
    peer.request("order", id=own, expect=404)
    peer.request("workspace-select", dict(id=primary["id"]))
    assert peer.session()["clinic_doctor_id"] == primary["clinic_doctor_id"]
    owner.request("clinic-workspace-revoke", dict(clinic=clinic, id=secondary["id"]))
    owner.request("clinic-workspace-profile", dict(clinic=clinic, id=member["id"]), expect=422)
    owner.request("clinic-workspace-profile", dict(clinic=clinic, id=member["id"], clinic_doctor_id="clinic"))
    assert doctor.session()["clinic_doctor_id"] is None
    doctor.request("order", id=foreign)
    owner.request("clinic-workspace-profile", dict(clinic=clinic, id=member["id"], clinic_doctor_id=doctor_a))
    doctor.request("order", id=foreign, expect=404)
    print("OK assigned-doctor access to orders, documents, files, visits, notices, and workspace switches")


if __name__ == "__main__":
    main()
