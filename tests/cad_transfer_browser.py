"""Run against the isolated signed-in lab supplied through stdin."""
import json
import os
import sys
import tempfile
import uuid
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert f["email"].startswith("synthetic-") and f["email"].endswith("@example.test")
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]


def check(p,panel):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        p.set_viewport_size(dict(width=w,height=h))
        p.evaluate("()=>document.fonts.ready")
        expect(panel).to_be_visible()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)


with tempfile.TemporaryDirectory(prefix="cad-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",accept_downloads=True)
    def get(action,**params):
        res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
        assert res.ok,(action,res.status)
        return res.json()
    token=get("session")["csrf"]
    res=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=f["email"],password=f["password"]),
        headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
    assert res.ok,res.status
    user=get("session")["user"]
    assert user["lab_id"]==f["lab"] and user["role"]=="owner"
    p=ctx.new_page()
    p.set_default_timeout(12000)
    p.on("pageerror",lambda e: errors.append(str(e)))
    p.goto(ORIGIN+"/#/settings",wait_until="domcontentloaded")
    panel=p.locator("[data-cad-health]")
    expect(panel).to_contain_text("Загрузка доступна")
    health=get("notifications",summary="1",cad="1")["cad"]
    assert health["checked"] and health["available"] and health["source"] and health["activity"]
    expect(panel).to_contain_text("№ "+str(health["version"]))
    panel.screenshot(path=folder/"Dental-cad-health.png")
    check(p,panel)
    panel.screenshot(path=folder/"Dental-cad-health-mobile.png")
    print("PASS CAD status, logged-in owner, six viewport sizes",flush=True)
    p.set_viewport_size(dict(width=1440,height=950))
    order=f["order"]
    url=ORIGIN+"/#/orders/"+order+"?tab=files"
    p.goto(url)
    picker=p.locator("input[name=mesh]")
    expect(picker).to_be_visible()
    def button(name):
        return p.get_by_role("button",name=name,exact=True)
    def send(name,mesh):
        picker.set_input_files(dict(name=name,mimeType="application/octet-stream",buffer=mesh))
        button("Загрузить исходник").click()
    def card(name):
        return p.locator("[data-slot=card]").filter(has_text=name)
    def rows():
        return get("cad-files",order=order)["files"]
    def download(name,mesh):
        with p.expect_download() as downloaded:
            card(name).get_by_role("link",name="Скачать",exact=True).click()
        assert downloaded.value.path().read_bytes()==mesh
    meshes={
        "stl": b"solid qa\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid qa\n",
        "ply": b"ply\nformat ascii 1.0\nelement vertex 3\nproperty float x\nproperty float y\nproperty float z\nelement face 1\nproperty list uchar int vertex_indices\nend_header\n0 0 0\n1 0 0\n0 1 0\n3 0 1 2\n",
        "obj": b"# synthetic triangle\nv 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n",
    }
    suffix=uuid.uuid4().hex[:6]
    title="Модель "+suffix
    names=[title+"."+ext for ext in meshes]
    n=len(rows())
    stl,ply,obj=names
    send(stl,meshes["stl"])
    expect(card(stl)).to_be_visible(timeout=65000)
    download(stl,meshes["stl"])
    note="Проверить край перед согласованием"
    field=card(stl).locator("input[name=note]")
    field.fill(note)
    send(ply,meshes["ply"])
    status=p.get_by_role("status").filter(has_text="Проверяем содержимое файла")
    expect(status).to_be_visible()
    status.screenshot(path=folder/"Dental-cad-upload.png")
    assert len(rows())==n+1
    p.get_by_role("tab",name="Основное",exact=True).click()
    link=p.get_by_role("link").filter(has_text=ply)
    expect(link).to_be_visible()
    link.click()
    expect(field).to_have_value(note)
    p.goto(ORIGIN+"/#/")
    link=p.get_by_role("link").filter(has_text=ply)
    expect(link).to_be_visible()
    assert p.locator("input[name=mesh]").count()==0
    expect(p.get_by_role("heading",name="Наряды",exact=True)).to_be_visible()
    link.locator("..").screenshot(path=folder/"Dental-cad-journal.png")
    link.click()
    expect(field).to_have_value(note)
    expect(card(ply)).to_be_visible(timeout=65000)
    expect(field).to_have_value(note)
    download(ply,meshes["ply"])
    print("PASS STL and PLY downloads. Journal available during scan, note kept twice, file hidden while pending.",flush=True)
    p.route("**/api.php?action=cad-upload",lambda route:route.abort("failed"),times=1)
    send(obj,meshes["obj"])
    retry=button("Повторить загрузку")
    expect(retry).to_be_visible()
    assert len(rows())==n+2
    p.goto(ORIGIN+"/#/")
    p.get_by_role("link").filter(has_text=obj).click()
    expect(field).to_have_value(note)
    check(p,retry.locator(".."))
    retry.locator("..").screenshot(path=folder/"Dental-cad-retry-mobile.png")
    retry.click()
    expect(card(obj)).to_be_visible(timeout=65000)
    expect(field).to_have_value(note)
    download(obj,meshes["obj"])
    p.set_viewport_size(dict(width=1440,height=950))
    send(obj,meshes["obj"])
    expect(p.get_by_text("Версия 1 уже загружена",exact=True)).to_be_visible()
    assert len(rows())==n+3
    with p.expect_response(lambda r:"action=cad-upload" in r.url) as reply:
        send("invalid.stl",b"not a mesh")
    assert reply.value.status==422,reply.value.status
    assert len(rows())==n+3
    expect(field).to_have_value(note)
    card(stl).get_by_role("button",name="Согласовать",exact=True).click()
    expect(card(stl).get_by_text("Согласован",exact=True)).to_be_visible()
    saved=next(row for row in rows() if row["title"]==title and row["format"]=="stl")
    assert saved["decision_note"]==note and saved["decision"]=="approved"
    expect(panel).not_to_be_attached()
    p.route("**/api.php?action=notifications&summary=1&cad=1",lambda route:route.fulfill(
        json={"unread":0,"cad":dict(health,available=False,issue="expired")}))
    p.goto(ORIGIN+"/#/")
    p.reload()
    warning=p.get_by_role("link").filter(has_text="Срок действия антивирусной базы истёк")
    expect(warning).to_be_visible()
    warning.click()
    expect(panel).to_contain_text("Загрузка закрыта")
    print("PASS Return via order tab and journal, preview of owner warning with a simulated expiry.")
    assert not errors,errors
    browser.close()
    print("PASS OBJ retry after simulated disconnect without reselecting, exact file bytes, duplicate avoided, malformed STL rejected, reviewer note approved.")
