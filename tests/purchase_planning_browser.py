"""Supplier pack and confirmed arrival, with an isolated account supplied on stdin."""
import json
import os
import sys
import tempfile
import uuid
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

fixture=json.load(sys.stdin)
assert fixture["email"].endswith("@example.test")
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
def button(root,name):
    return root.get_by_role("button",name=name,exact=True)
with tempfile.TemporaryDirectory(prefix="supply-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1366,height=850) if role=="email" else dict(width=390,height=844),locale="ru-RU")
        token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
        def post(action,**data):
            response=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert response.ok,(action,response.status)
            return response.json()
        post("login", email=fixture[role],password=fixture["password"])
        auth=ctx.request.get(ORIGIN+"/api.php?action=session").json()
        token=auth["csrf"]
        assert auth["user"]["lab_id"]==fixture["lab"] and auth["user"]["journal"]
        p=ctx.new_page()
        p.set_default_timeout(10000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,post
    def read(p,action):
        r=p.context.request.get(ORIGIN+"/api.php?action="+action)
        assert r.ok
        return r.json()
    owner,post=login("email")
    tag=uuid.uuid4().hex[:8]
    supplier="Поставщик "+tag
    post("supplier",name=supplier,email=tag+"@example.test")
    name="Цирконий "+tag
    material=post("material",name=name,sku=tag,unit="г",minimum="4",target="6")["id"]
    owner.goto(ORIGIN+"/#/stock/"+material)
    owner.get_by_role("tab",name="Поставщики",exact=True).click()
    owner.get_by_label("Поставщик",exact=True).click()
    owner.get_by_role("option",name=supplier,exact=True).click()
    owner.get_by_label("Артикул поставщика").fill(tag)
    owner.get_by_label("Цена за г, ₽").fill("100")
    owner.get_by_label("В упаковке, г").fill("5")
    button(owner,"Сохранить привязку").click()
    expect(owner.get_by_text("упаковка 5 г",exact=False)).to_be_visible()
    owner.goto(ORIGIN+"/#/stock")
    row=owner.locator("table.stock-register tbody tr").filter(has_text=name)
    button(row,"Действия · "+name).click()
    owner.get_by_role("menuitem",name="Добавить в закупку",exact=True).click()
    button(owner,"Корзина · 1").click()
    cart=owner.get_by_role("dialog",name="Корзина закупки")
    expect(cart).to_contain_text(supplier)
    button(cart,"В корзине · "+name).click()
    owner.get_by_role("menuitem",name="Изменить",exact=True).click()
    form=owner.get_by_role("dialog",name="Изменить позицию")
    expect(form).to_contain_text("В упаковке 5 г")
    form.get_by_label("Количество, г").fill("5")
    button(form,"Сохранить").click()
    button(owner,"Создать закупку").click()
    expect(owner.locator("pre").first).to_contain_text("5 г (1 уп. по 5 г)")
    batch=owner.url.split("/")[-1].split("?")[0]
    result=owner.context.request.get(ORIGIN+"/api.php?action=purchase-pdf&id="+batch)
    assert result.ok and result.body().startswith(b"%PDF-")
    (folder/"Dental-pack-list.pdf").write_bytes(result.body())
    # Simulate the external handoff only. Never queue a message.
    button(owner,"Отметить отправку").click()
    owner.locator("summary").filter(has_text="Срок поставки").click()
    expect(owner.get_by_text("Поставщик пока не подтвердил срок.")).to_be_visible()
    data=read(owner,"purchase-workspace")
    alert=next(r for r in data["alerts"] if r["id"]==material)
    assert alert["shortage"]==4000 and not alert["additional"] and alert["review"]==4000
    owner.goto(ORIGIN+"/#/purchases")
    register=owner.get_by_role("region",name="Закупочные листы")
    link=register.locator('a[href*="'+batch+'"]')
    expect(link).to_be_visible()
    expect(owner.get_by_text("Что нужно докупить",exact=False)).to_have_count(0)
    link.click()
    owner.locator("summary").filter(has_text="Срок поставки").click()
    owner.get_by_label("Ожидаемая дата").fill(alert["today"])
    owner.get_by_label("Основание",exact=True).first.fill("Подтверждение склада поставщика")
    button(owner,"Сохранить срок").click()
    owner.locator("summary").filter(has_text="Срок поставки").click()
    expect(owner.get_by_text("Поставщик подтвердил поставку",exact=False)).to_be_visible()
    owner.get_by_text("История сроков").click()
    expect(owner.get_by_text("Подтверждение склада поставщика",exact=False)).to_be_visible()
    owner.screenshot(path=folder/"Dental-supply-date.png")
    owner.set_viewport_size(dict(width=390,height=844))
    owner.goto(ORIGIN+"/#/purchases")
    expect(link).to_be_visible()
    expect(owner.get_by_text("Черновики по минимальному остатку",exact=False)).to_have_count(0)
    assert not any(r["id"]==material and r["additional"] for r in read(owner,"purchase-workspace")["alerts"])
    assert owner.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
    owner.screenshot(path=folder/"Dental-supply-mobile.png")
    assert not errors,errors
    browser.close()
    print("OK supplier pack, pending arrival, manual external handoff, PDF, confirmed ETA, history, no duplicate, mobile")
