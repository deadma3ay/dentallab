"""T01/T02. One clinic user, two lab workspaces, the same order number and file name."""
from pathlib import Path

from incoming_scans import fixture as scanned_lab
from journal_shift import toggle
from scan_replacement_browser import mesh
from smoke import Client, ORIGIN, mesh_upload, owner_token


def create(owner, clinic, number, **details):
    order = owner.request("new-order", dict(
        clinic=clinic, title="Коронка", source="digital", priority="normal", due_on="2031-02-01",
        items=[dict(name="Коронка", teeth="11", shade="A2", price="1500", quantity=1)], **details))["id"]
    content = mesh.replace(b"vertex 1", b"vertex " + str(number).encode())
    version = mesh_upload(owner, order, "upper.stl", content)["id"]
    return order, version, content


def check(buyer, own, other):
    order, version, content = own
    result = buyer.request("orders", q="1")
    row, = result["rows"]
    assert result["count"] == 1 and int(row["number"]) == 1 and row["id"] == order
    assert buyer.request("order", id=order)["id"] == order
    attachment, = buyer.request("cad-files", order=order)["files"]
    assert attachment["version_id"] == version
    with buyer.http.open(ORIGIN + "/api.php?action=cad-download&id=" + version, timeout=10) as stream:
        assert stream.read() == content
    buyer.request("order", id=other[0], expect=404)
    buyer.request("cad-files", order=other[0], expect=404)
    buyer.request("cad-download", id=other[1], expect=404)


def exercise(users, f):
    toggle(f["lab"], False)
    owner = users["email"]
    peer, buyer = Client(), Client()
    peer.register("Вторая лаборатория", owner_token(), f["password"])
    second = peer.request("clinic", dict(name="Белая линия"))["id"]
    email = buyer.register("Клиника", owner.request("invite", dict(id=f["clinic"]))["token"], f["password"])
    primary = buyer.session()["id"]
    a = create(owner, f["clinic"], 1, branch=f["branch"], doctor_id=f["doctors"][0])
    b = create(peer, second, 2)
    assert all(x != y for x, y in zip(a, b))
    owner.request("cad-download", id=b[1], expect=404)
    peer.request("cad-download", id=a[1], expect=404)
    check(buyer, a, b)

    invite = peer.request("clinic-workspace-invite", dict(clinic=second, email=email))
    buyer.request("workspace-accept", dict(token=invite["token"]))
    member = buyer.session()["id"]
    assert member != primary
    check(buyer, b, a)
    buyer.request("workspace-select", dict(id=primary))
    assert buyer.session()["id"] == primary
    check(buyer, a, b)
    access, = peer.request("clinic-workspace-members", id=second)["members"]
    peer.request("clinic-workspace-revoke", dict(clinic=second, id=member, version=access["version"]))
    buyer.request("workspace-select", dict(id=member), expect=404)
    check(buyer, a, b)
    print("PASS #1 in both labs, same clinic and file names, exact bytes, scope after switching and revocation")


if __name__ == "__main__":
    users, f = scanned_lab()
    try:
        exercise(users, f)
    finally:
        Path("server/private/cad-scanner.ini").unlink()
