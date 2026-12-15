"""Check concurrent price edits in a dedicated synthetic QA laboratory only."""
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

with tempfile.TemporaryDirectory(prefix="tariff-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU")
    def get(action,**params):
        res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
        assert res.ok,(action,res.status)
        return res.json()
    def post(action,**data):
        res=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
            headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
        assert res.ok,(action,res.status)
    token=get("session")["csrf"]
    post("login",email=f["email"],password=f["password"])
    auth=get("session")
    assert auth["user"]["role"]=="owner" and auth["user"]["lab_id"]==f["lab"]
    token=auth["csrf"]
    page=ctx.new_page()
    errors=[]
    page.on("pageerror",lambda e: errors.append(str(e)))
    page.set_default_timeout(12000)

    def verify(panel,name):
        for w,h in [(1024,810),(768,1024),(844,390),(360,800),(390,844),(1440,950)]:
            page.set_viewport_size(dict(width=w,height=h))
            page.evaluate("()=>document.fonts.ready")
            expect(panel).to_be_visible()
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",name,w)
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",name,w)
        panel.scroll_into_view_if_needed()
        page.screenshot(path=folder/("Dental-prices-"+name+".png"))
    def button(root,title):
        return root.get_by_role("button",name=title,exact=True)
    def row():
        data=get("catalog",id=f["item"],clinic=f["clinic"])
        assert data["sku"]=="REV-ZR"
        return data

    initial=row()
    page.goto(ORIGIN+"/#/catalog/"+f["item"])
    form=page.locator("form").filter(has=page.locator('input[name="sku"]'))
    money=form.locator('input[name="price"]')
    money.fill("4700")
    next_material="Цирконий" if initial["material"]!="Цирконий" else "Керамика"
    post("catalog-item",id=f["item"],name="Коронка",sku="REV-ZR",unit="шт.",price="4600",
        material=next_material,tariff_revision=initial["tariff_revision"])
    save=button(form,"Сохранить")
    save.click()
    panel=page.get_by_role("region",name="Сверка каталога")
    expect(panel).to_contain_text("4600.00")
    expect(save).to_be_disabled()
    verify(panel,"catalog")
    button(panel,"Сверить и обновить форму").click()
    expect(money).to_have_value("4700")
    expect(form.locator('input[name="material"]')).to_have_value(next_material)
    assert row()["list_price"]==460000
    button(form,"Сохранить").click()
    page.wait_for_url("**/#/catalog")
    r=row()
    assert r["list_price"]==470000 and r["tariff_revision"]==initial["tariff_revision"]+2 and r["material"]==next_material
    print("Catalog OK. Form kept 4700 and merged the concurrent material. Only a second save replaced 4600.")
    page.goto(ORIGIN+"/#/clinics/"+f["clinic"]+"?mode=pricing")
    item=page.get_by_role("row").filter(has_text="REV-ZR")
    item.locator("td:first-child button.table-link").click()
    dialog=page.get_by_role("dialog",name="Индивидуальная цена")
    field=dialog.locator('input[name="price"]')
    field.fill("4400")
    concurrent="4200" if r["clinic_price"]!=420000 else "4300"
    post("clinic-catalog-price",clinic=f["clinic"],item=f["item"],price=concurrent,
        **{k:r[k] for k in ("tariff_revision","contract_revision","pricing_revision")})
    button(dialog,"Сохранить").click()
    panel=page.get_by_role("region",name="Сверка прайса")
    expect(panel).to_be_visible()
    expect(button(dialog,"Сохранить")).to_be_disabled()
    verify(panel,"clinic")
    button(panel,"Сверить и продолжить").click()
    expect(field).to_have_value("4400")
    assert row()["clinic_price"]==int(concurrent)*100
    button(dialog,"Сохранить").click()
    expect(dialog).to_be_hidden()
    expect(page.get_by_text("Прайс сохранён",exact=True)).to_be_visible()
    final=row()
    assert final["clinic_price"]==440000 and final["contract_revision"]==r["contract_revision"]+2
    assert not errors,errors
    print("Clinic price OK. Confirmed "+concurrent+" before explicit save of 4400. Six widths per panel, no JS errors.")
    browser.close()
