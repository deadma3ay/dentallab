import json
import subprocess
import tempfile
import urllib.error
import urllib.parse
import uuid
from email.message import EmailMessage
from pathlib import Path

from smoke import ORIGIN, has_notification
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    buyer = sign_in(fixture["clinic_email"], fixture["password"])
    suffix = uuid.uuid4().hex[:8]
    sender = f"qa-{suffix}@example.test"
    material = owner.request("material",
        dict(name="QA материал", sku="QA-IMAP-" + suffix, unit="г", minimum="1", target="2"))["id"]
    supplier = owner.request("supplier", dict(name="QA поставщик " + suffix, email=sender))["id"]
    owner.request("supplier-material", dict(supplier_id=supplier, material_id=material, supplier_sku="QA-" + suffix,
        preferred=True, unit_price="10"))
    batch = owner.request("purchase-prepare", dict(supplier_id=supplier))["id"]
    purchase = owner.request("purchase-batch", id=batch)
    assert batch not in purchase["subject"] and str(purchase["number"]) in purchase["subject"]
    owner.request("purchase-sent", dict(id=batch))
    pdf = owner.http.open(ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="purchase-pdf", id=batch))).read()

    def receive(address, subject, document=pdf):
        message = EmailMessage()
        message["From"] = address
        message["To"] = "unused-inbox@example.test"
        message["Subject"] = subject
        message.set_content("QA fixture")
        message.add_attachment(document, maintype="application", subtype="pdf", filename="Счёт " + suffix + ".pdf")
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "reply.eml"
            path.write_bytes(message.as_bytes())
            output = subprocess.check_output(["python3", "scripts/receive-supplier-mail.py", "--file", str(path)], text=True)
            return int(output.rsplit(":", 1)[1])

    subject = "Re: " + purchase["subject"] + f" [DL-{batch}]"  # reply to a legacy request
    assert receive("unknown@example.test", subject) == 0
    assert receive(sender, "Счёт без идентификатора") == 0
    assert receive(sender, subject, b"not a PDF") == 0
    assert receive(sender, subject) == 1
    assert receive(sender, subject) == 0
    assert has_notification(owner, "purchase_invoice_received", batch)
    sent = owner.request("purchase-batch", id=batch)
    assert sent["status"] == "sent" and len(sent["invoice_inbox"]) == 1
    inbox, = sent["invoice_inbox"]
    assert inbox["sender"] == sender and inbox["original_name"] == "Счёт " + suffix + ".pdf"
    assert next(row for row in owner.request("purchase-workspace")["batches"] if row["id"] == batch)["has_incoming_invoice"]
    url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="supplier-invoice-inbox-pdf", id=inbox["id"]))
    with owner.http.open(url) as response:
        assert response.read() == pdf and response.headers["Content-Disposition"].startswith("attachment")
    try:
        buyer.http.open(url)
    except urllib.error.HTTPError as error:
        assert error.code == 403
    else:
        raise AssertionError("Clinic can download supplier PDF")
    data = dict(id=batch, invoice_number="QA-" + suffix, invoice_date="2026-12-01", invoice_amount="20")
    owner.request("supplier-invoice", dict(data, inbox_id=str(uuid.uuid4())), expect=404)
    owner.request("supplier-invoice", dict(data, inbox_id=inbox["id"]))
    registered = owner.request("purchase-batch", id=batch)
    assert registered["status"] == "invoiced" and registered["invoice_number"] == data["invoice_number"]
    assert registered["invoice_source"].endswith(sender) and registered["invoice_file"]["original_name"] == inbox["original_name"]
    assert receive(sender, subject) == 0
    print("OK: MIME import, sender and reference checks, deduplication, protected PDF, reviewed invoice registration")


if __name__ == "__main__":
    main()
