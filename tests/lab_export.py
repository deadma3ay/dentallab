import base64
import io
import json
import urllib.error
import urllib.parse
import uuid
from zipfile import ZipFile

from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        fixture = json.load(file)
    owner = sign_in(fixture["email"], fixture["password"])
    buyer = sign_in(fixture["clinic_email"], fixture["password"])
    session = owner.session()
    clinic = buyer.session()["clinic_id"]
    second = Client()
    suffix = uuid.uuid4().hex[:8]
    second.register("QA чужая лаборатория " + suffix, owner_token(), fixture["password"])
    other_lab = second.session()["lab_id"]
    other_clinic = second.request("clinic", dict(name="QA чужая клиника " + suffix))["id"]
    sample = dict(title="QA чужой заказ " + suffix, source="digital", priority="normal", due_on="2031-02-01",
                  items=[dict(name="QA позиция", price="150", quantity=1)])
    foreign_order = second.request("new-order", dict(sample, clinic=other_clinic))["id"]
    own_order = owner.request("new-order", dict(sample, clinic=clinic, title="QA свой заказ " + suffix))["id"]
    for status in ("accepted", "production", "quality", "ready"):
        owner.request("status", dict(id=own_order, status=status))
    invoice = owner.request("issue", dict(id=own_order, kind="invoice",
        preview_hash=owner.request("document-preview",id=own_order)["preview_hash"]))["id"]
    owner.request("payment", dict(id=invoice, amount="30", reference="QA-" + suffix))
    material = owner.request("material",
        dict(name="QA склад", sku="QA-EXPORT-" + suffix, unit="г", minimum="1", target="2"))["id"]
    supplier = owner.request("supplier", dict(name="QA поставщик " + suffix, email="qa@example.test"))["id"]
    owner.request("supplier-material", dict(supplier_id=supplier, material_id=material,
        supplier_sku="QA-" + suffix, preferred=True, unit_price="10"))
    batch = owner.request("purchase-prepare", dict(supplier_id=supplier))["id"]
    owner.request("purchase-sent", dict(id=batch))
    purchase_pdf_url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="purchase-pdf", id=batch))
    with owner.http.open(purchase_pdf_url) as response:
        pdf = response.read()
    owner.request("supplier-invoice", dict(id=batch, invoice_number="QA-" + suffix, invoice_date="2026-12-01",
        invoice_amount="20", attachment=dict(name="QA счёт.pdf", base64=base64.b64encode(pdf).decode())))

    url = ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="lab-export", lab=other_lab))
    try:
        buyer.http.open(url)
    except urllib.error.HTTPError as error:
        assert error.code == 403
    else:
        raise AssertionError("Clinic can export laboratory data")

    with owner.http.open(url, timeout=30) as response:
        assert response.headers["Content-Type"] == "application/zip"
        assert response.headers["Cache-Control"] == "no-store"
        assert "attachment" in response.headers["Content-Disposition"]
        archive = response.read()
        assert len(archive) == int(response.headers["Content-Length"])

    with ZipFile(io.BytesIO(archive)) as zip_file:
        assert zip_file.testzip() is None
        manifest = json.loads(zip_file.read("manifest.json"))
        assert manifest["lab_id"] == session["lab_id"] and manifest["version"] == 1
        assert "data/users.jsonl" not in zip_file.namelist()
        assert "data/invitations.jsonl" not in zip_file.namelist()

        def table(name):
            records = [json.loads(row) for row in zip_file.read(f"data/{name}.jsonl").splitlines()]
            assert len(records) == manifest["tables"][name]
            return records

        for name in manifest["tables"]:
            if name != "lab":
                assert all(row.get("lab_id", session["lab_id"]) == session["lab_id"] for row in table(name))
        assert [row["id"] for row in table("lab")] == [session["lab_id"]]
        assert {own_order, fixture["order_id"]} <= {row["id"] for row in table("orders")}
        assert foreign_order not in {row["id"] for row in table("orders")}
        assert all(set(row) <= {"id", "name", "role", "clinic_id"} for row in table("actors"))
        assert next(row for row in table("documents") if row["id"] == invoice)["snapshot"]["items"]
        assert next(row for row in table("payments") if row["document_id"] == invoice)["amount"] == 3000
        saved = next(row for row in table("supplier_invoice_files") if row["batch_id"] == batch)
        assert zip_file.read(saved["export_path"]) == pdf
    print("OK: scoped ZIP, tested every table, order and payment data, unchanged PDF bytes, role denial")


if __name__ == "__main__":
    main()
