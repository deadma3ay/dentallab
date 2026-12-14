"""Real CGI and postgres in a throwaway lab. Stub only the virus scanner."""
import hashlib
import os
import time
import subprocess
import tempfile
import uuid
from pathlib import Path
from smoke import mesh_upload
from journal_shift import setup, toggle
from supply_roles import sign_in


def fixture():
    root=Path.cwd()
    if (os.environ.get("DENTAL_TEST_ORIGIN")!="https://dental.invalid"
        or root.parent!=Path("/tmp") or not root.name.startswith("dental-check-")):
        raise RuntimeError("Requires disposable CGI test root")
    f=setup()
    subprocess.run(["php8.5","server/admin.php","viewer",f["lab"],"on"],check=True)
    db=Path(tempfile.mkdtemp(prefix="scanner-fixture-",dir=root))
    for name in ("main","daily"):
        (db/(name+".cvd")).write_bytes(f"ClamAV-VDB:TEST:51:1:90:hash:sig:builder:{int(time.time())}".encode().ljust(512)+b"test")
    with (root/"server/private/cad-scanner.ini").open("x") as config:
        config.write('binary="/usr/bin/true"\n'+"".join(k+'="'+str(db)+'"\n' for k in ("certs","library_path","database")))
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner=users["email"]
    owner.request("clinic-branch",dict(id=f["branch"],clinic=f["clinic"],name="Центральный",address="Тестовая, 1",
        phone="+7 (900) 000-01-02",revision=1))
    f["second_branch"]=owner.request("clinic-branch",dict(clinic=f["clinic"],name="Западный",address="Тестовая, 2",phone="89000000102"))
    return users,f


def run():
    users,f=fixture()
    try:
        verify(users,f)
    finally:
        # fixture creates this file exclusively inside the disposable CGI root.
        Path("server/private/cad-scanner.ini").unlink()


def verify(users,f):
    owner,admin,tech=users.values()
    view="journal-scans"
    create="journal-scan-register"
    edit="journal-scan-update"
    match="journal-scan-match"
    lookup=lambda sender,c=admin:c.request(match,dict(sender=sender))["rows"]
    tech.request(match,dict(sender="Смирнова"),expect=403)
    assert lookup("СМИРНОВА")[0]["doctor_id"]==f["doctors"][0]
    assert not lookup("Смир") and not lookup("90001")
    assert {r["branch_id"] for r in lookup("900 000 01 02")}=={f["branch"],f["second_branch"]["id"]}
    owner.request("clinic-branch-active",dict(f["second_branch"],clinic=f["clinic"],active=False))
    central,=lookup("8 (900) 000-01-02")
    assert central["branch_id"]==f["branch"] and central["doctor_id"] is None
    assert not lookup("9000000102@test.example") and not lookup(f["email"])
    base=dict(sender="Доктор <sender@example.test>",channel="mail",message_id="source-A",clinic=f["clinic"],branch=f["branch"],doctor=f["doctors"][0])
    tech.request(view,expect=403)
    tech.request(create,base,expect=403)
    admin.request(create,dict(base,source_url="file:///not-allowed"),expect=422)
    link=dict(base,source_url="https://example.test/receipt")
    admin.request(create,dict(link,branch=""),expect=422)
    mid=admin.request(create,link)["id"]
    def read():
        return owner.request(view,id=mid)
    def change(row,expect=200,**changes):
        return admin.request(edit,dict(id=mid,revision=row["revision"],**changes),expect=expect)
    assert owner.request(create,dict(link,message_id="forward"))["id"]==mid
    initial=read()
    assert not lookup('sender@example.test')
    assert not initial["ready"] and not initial["complete"]
    change(initial,expired=True)
    change(initial,assignment="late",expect=409)
    change(read(),expired=False,expect=422)
    change(read(),expired=False,source_url="https://example.test/new")
    a=b"solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid fixture\n"
    b=a.replace(b"1 0 0",b"2 0 0")
    manifest=[hashlib.sha256(x).hexdigest() for x in (a,b)]
    change(read(),manifest=manifest*2,expect=422)
    change(read(),manifest=[hashlib.sha256(b"not an STL").hexdigest()])
    mesh_upload(admin,mid,"broken.stl",b"not an STL",expect=422,incoming_revision=read()["revision"])
    assert not read()["files"]
    change(read(),manifest=manifest)
    rev=read()["revision"]
    def upload(contents,name="upper.stl",status=200,revision=rev):
        return mesh_upload(admin,mid,name,contents,expect=status,incoming_revision=revision)
    upload(b"wrong file",status=409)
    first=upload(a)
    assert upload(a,"copy.stl")["id"]==first["id"]
    change(read(),manifest=[manifest[1]],expect=409)
    owner.request("cad-download",id=first["id"],expect=404)
    tech.request("journal-scan-download",incoming=mid,id=first["id"],expect=403)
    upload(b,status=409)
    upload(b,status=409,revision=first["revision"])
    assert not read()["complete"]
    upload(b,"lower.stl",revision=first["revision"])
    assert read()["complete"] and not read()["ready"]
    body=dict(clinic=f["clinic"],branch=f["branch"],doctor=f["doctors"][0],incoming_id=mid)
    admin.request("journal-draft-save",dict(body=body),expect=409)
    save="journal-draft-save"
    manual=dict(clinic=f["clinic"],reference="ref-17",due="2031-02-11",
                works=[dict(key=str(uuid.uuid4()),item=dict(id=f["catalog"]),teeth=["21"],shade="B3",note="Проверить")])
    original=admin.request(save,dict(body=manual))
    def attach(draft,receipt,replace=False,**options):
        return dict(draft_id=draft["draft_id"],revision=draft["revision"],attach_incoming=dict(
            id=mid,revision=receipt["revision"],replace=replace,proposal_version=receipt.get("proposal_version")),**options)
    admin.request(save,attach(original,read()),expect=409)
    change(read(),assignment="Коронки 11, 12")
    assert read()["ready"]
    assert read()["proposal"]["works"]==[dict(kind="single",item=None,teeth=["11","12"])]
    def suggest(text):
        change(read(),assignment=text)
        return read()["proposal"]
    sample="Работа: Коронка ZrO₂\nЗубы FDI: 11, 12\nОттенок: А2\nСрок: 01.02.2031"
    values=suggest(sample)
    item=values["works"][0]["item"]
    assert item["id"]==f["catalog"] and not {"price","production_template","billing_rate"}&item.keys(),values
    assert values["works"][0]["teeth"]==["11","12"] and values["works"][0]["shade"]=="A2"
    assert values["due"]=="2031-02-01"
    incoming=read()
    request=attach(original,incoming)
    owner.request(save,request,expect=409)
    admin.request(save,dict(request,body=manual),expect=422)
    admin.request(save,dict(request,draft_id=str(uuid.uuid4())),expect=409)
    admin.request(save,attach(original,dict(incoming,revision=initial["revision"])),expect=409)
    admin.request(save,attach(original,dict(incoming,proposal_version="outdated"),True),expect=409)
    admin.request(save,dict(original,body=dict(manual,**{k:v for k,v in body.items() if k!="clinic"},
        incoming_revision=incoming["revision"])),expect=409)
    wrong=admin.request(save,dict(original,body=dict(manual,doctor=f["doctors"][1])))
    admin.request(save,request,expect=409)
    admin.request(save,attach(wrong,incoming),expect=409)
    wrong=admin.request(save,dict(wrong,body=dict(manual,branch=f["second_branch"]["id"])))
    admin.request(save,attach(wrong,incoming,True),expect=409)
    current=admin.request(save,dict(wrong,body=manual))
    attached=admin.request(save,attach(current,incoming))
    actual=admin.request("journal-draft",incoming=mid)
    assert original["draft_id"]==attached["draft_id"]==actual["draft_id"]
    kept=actual["body"]
    assert kept["doctor"]==f["doctors"][0] and kept["branch"]==f["branch"] and kept["reference"]=="ref-17"
    assert kept["due"]==manual["due"] and kept["works"][0]["teeth"]==["21"] and kept["works"][0]["note"]=="Проверить"
    admin.request(save,attach(attached,incoming),expect=409)
    blank=admin.request(save,dict(body=dict(clinic=f["clinic"]),separate=True))
    admin.request(save,attach(blank,incoming),expect=409)
    admin.request("journal-draft-clear",attached)
    filled=admin.request(save,attach(blank,incoming,True))
    restored=admin.request("journal-draft",draft=blank["draft_id"])["body"]
    assert restored["works"][0]["teeth"]==["11","12"] and restored["works"][0]["input"]=="digital"
    assert restored["due"]==values["due"] and restored["works"][0]["item"]["id"]==f["catalog"]
    admin.request("journal-draft-clear",filled)
    print("OK attach scan to saved draft, preserve or replace works, reject incomplete, duplicate, stale and wrong recipient")
    plain=suggest("Коронки 11, 12. Цирконий, оттенок А2.")
    assert plain["works"]==[dict(kind="single",item=None,teeth=["11","12"],shade="A2")]
    assert not suggest("Заявка 11,12. Срок уточнить, позвонить 12345678")["works"]
    assert not suggest("Срок: 30.02.2031")["due"] and not suggest("Срок: 1990-01-01")["due"]
    assert not suggest("Срок: 2031-01-01; срок: 2031-02-01")["due"]
    for raw in ("11-13","11, 11","12,,13","12,19","11\nЗубы: 12","12.11.2031","11 111"):
        bad=suggest("FDI: "+raw+"\nОттенок: А2\nОттенок: A3")
        assert not bad["works"][0]["teeth"] and "shade" not in bad["works"][0] and bad["warnings"],bad
    other_item=owner.request("catalog-item",dict(name=item["name"],sku="ZR-ALT",unit="шт.",price="3800",
        material="Zr",journal_kind="bridge"))["id"]
    ambiguous=suggest(sample)
    assert not ambiguous["works"][0]["item"] and "несколько" in "".join(ambiguous["warnings"])
    conflict=suggest("Артикул: ZR-ALT; конструкция: отдельные изделия; зубы: 11,12")
    assert not conflict["works"][0]["item"]
    pair=suggest("Артикул: zr-crown; FDI: 21; цвет: В2\nАртикул: ZR-ALT; зубы: 13 14 15; цвет: D2; материал: Zr")
    assert [w["item"]["id"] for w in pair["works"]]==[f["catalog"],other_item]
    mixed=suggest("Артикул: ZR-CROWN; зубы: 11; оттенок: уточнить; работа: Коронка ZrO₂; зубы: 22")
    assert len(mixed["works"])==2 and mixed["works"][0]["item"]["id"]==f["catalog"]
    assert "shade" not in mixed["works"][0] and mixed["works"][1]["item"] is None
    assert pair["works"][0]["shade"]=="B2" and pair["works"][1]["kind"]=="bridge"
    assert pair["works"][1]["teeth"]==["13","14","15"] and "material" not in pair["works"][1]
    assert not suggest("Артикул: ZR-ALT\nРабота: Другое имя")["works"][0]["item"]
    assert not suggest("Артикул: ZR-CROWN\n"*21)["works"]
    print("OK assignment fields, repeated numbers, conflicting shades, invalid dates, same names, two catalog positions, no price copied")
    change(read(),assignment="Артикул: ZR-CROWN\n"+sample)
    duplicate=dict(base,manifest=manifest[::-1],message_id="B",channel="whatsapp")
    assert admin.request(create,duplicate)["duplicate"]
    admin.request(create,dict(duplicate,manifest=manifest[:1]),expect=409)
    other=owner.request("clinic",dict(name="Другой получатель"))["id"]
    admin.request(create,dict(duplicate,clinic=other,branch="",doctor=""),expect=409)
    assert owner.request("journal")["incoming"]==1
    other_lab=setup()
    foreign=sign_in(other_lab["email"],other_lab["password"])
    foreign.request(view,id=mid,expect=404)
    assert not lookup("+79000000102",foreign)
    cmd=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    quote=admin.request("journal-quote",**cmd)
    order=dict(cmd,branch=f["branch"],kind="single",source="digital",handover_mode="self",version=quote["version"],
               shade="A2",teeth=["11","12"],due_on="2031-02-01",incoming_reviewed=True,incoming_revision=read()["revision"])
    admin.request("journal-draft-save",dict(body=body),expect=409)
    body["incoming_revision"]=read()["revision"]
    drafts=[client.request("journal-draft-save",dict(body=body))["revision"] for client in (admin,owner)]
    admin.request("journal-draft-save",dict(body=body,separate=True),expect=409)
    assert admin.request("journal-draft",incoming=mid)["revision"]==drafts[0]
    saved_other=owner.request("journal-draft-save",dict(body=dict(clinic=f["clinic"]),separate=True))
    assert owner.request("journal-draft",incoming=mid)["revision"]==drafts[1]
    assert owner.request("journal-draft",list=1)["count"]==2
    order.update(draft_revision=drafts[0])
    admin.request("journal-create",order,expect=409)
    order.update(incoming_id=mid)
    admin.request("journal-create",dict(order,incoming_reviewed=False),expect=422)
    change(read(),assignment="11 и 12, A2")
    admin.request("journal-create",order,expect=409)
    assert admin.request("journal-draft")["revision"]==drafts[0]
    order["incoming_revision"]=read()["revision"]
    admin.request("journal-create",order,expect=409)
    admin.request("journal-draft-save",dict(revision=drafts[0],body=body),expect=409)
    assert admin.request("journal-draft")["body"]["incoming_revision"]==body["incoming_revision"]
    body["incoming_revision"]=order["incoming_revision"]
    order["draft_revision"]=admin.request("journal-draft-save",dict(revision=drafts[0],body=body))["revision"]
    print("OK refreshed request cannot submit an earlier draft until it has been reviewed and saved")
    key=str(uuid.uuid4())
    created=admin.request("journal-create",order,key=key)
    assert created==admin.request("journal-create",order,key=key)
    owner.request("journal-create",dict(order,draft_revision=drafts[1]),expect=409)
    owner.request("journal-draft-clear",dict(revision=drafts[1]))
    assert owner.request("journal-draft")["revision"]==saved_other["revision"]
    owner.request("journal-draft-clear",dict(revision=saved_other["revision"]))
    assert owner.request(create,link)["order_id"]==read()["order_id"]==created["id"]
    upload(a,status=409)
    prior,=lookup("SENDER@example.test")
    assert prior["branch_id"]==f["branch"] and prior["doctor_id"]==f["doctors"][0] and prior["priority"]==4,prior
    assert not lookup("sender@example.test",foreign)
    assert not {"order_id","assignment","sender","phone","email"}&prior.keys()
    print("OK exact doctor, shared branch phone, archived contact, known sender after acceptance only, no cross-lab results")
    assert owner.request(view)["open"]==0 and owner.request("journal")["count"]==1
    assert admin.request("journal",id=created["id"])["incoming_id"]==mid and read()["source_url"]==""
    files=owner.request("cad-files",order=created["id"])["files"]
    assert len(files)==2 and all(v["decision"]=="pending" for v in files)
    assert [r["type"] for r in owner.request("notifications")["rows"]
            if r["reference_id"]==created["id"] and r["type"].startswith("cad_")]==["cad_set_uploaded"]
    tasks=lambda: owner.request("order",id=created["id"])["tasks"]
    assert tasks() and not any(t["source_ready"] for t in tasks())
    for file in files:
        owner.request("cad-decision",dict(id=file["version_id"],decision="approved"))
    assert all(t["source_ready"] for t in tasks())
    toggle(f["lab"],False)
    owner.request(view,expect=403)
    owner.request(match,dict(sender="Смирнова"),expect=403)
    print("OK link renewal, verified files, retries, scope, revision, competing receptionists, single order, pending CAD")


if __name__=="__main__":
    run()
