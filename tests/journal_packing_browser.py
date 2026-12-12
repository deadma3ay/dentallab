"""Synthetic printing, packing, labels and pickup on a separate laboratory."""
import json
import os
import re
import sys
import tempfile
import uuid
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert all(f[k].startswith("synthetic-") and f[k].endswith("@example.test") for k in ("email",))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]

def button(p,text):
    return p.get_by_role("button",name=text,exact=True)

def check(p,panel):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        p.set_viewport_size(dict(width=w,height=h))
        p.evaluate("()=>document.fonts.ready")
        expect(panel).to_be_visible()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)

with tempfile.TemporaryDirectory(prefix="pack-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU")
        def get(action,**params):
            res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
            assert res.ok,(action,res.status)
            return res.json()
        token=get("session")["csrf"]
        def post(action,**data):
            res=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert res.ok,(action,res.status)
            return res.json()
        post("login",email=f[role],password=f["password"])
        auth=get("session")
        token=auth["csrf"]
        assert auth["user"]["role"]==("owner" if role=="email" else "technician") and auth["user"]["lab_id"]==f["lab"]
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,get,post
    p,get,post=login("email")
    a,b,c=f["orders"]
    p.goto(ORIGIN+"/#/journal")
    button(p,"Выбрать наряды").click()
    for num in (1,2,3):
        p.get_by_role("checkbox",name="Выбрать наряд № "+str(num),exact=True).click()
    button(p,"Печать нарядов").click()
    dialog=p.get_by_role("dialog")
    sheets=p.locator(".batch-paper > article")
    expect(sheets).to_have_count(3)
    dialog.get_by_role("checkbox").first.click()
    expect(sheets).to_have_count(2)
    dialog.get_by_role("checkbox").first.click()
    expect(sheets).to_have_count(3)
    check(p,dialog)
    p.set_viewport_size(dict(width=1440,height=1100))
    p.pdf(path=folder/"Dental-pack-papers.pdf",format="A4",print_background=True)
    p.keyboard.press("Escape")
    expect(dialog).to_have_count(0)
    print("Print OK. Selected three orders, excluded one, restored it, exported A4. Six viewport sizes.")
    lists=get("journal-packing")["rows"]
    if not lists:
        button(p,"Собрать к передаче").click()
        total="Нарядов 3 · изделий 4 · мест 4"
        expect(dialog).to_contain_text(total)
        entire=dialog.get_by_role("region",name="Наряд № 1",exact=True).get_by_role("checkbox")
        entire.first.click()
        expect(entire.last).not_to_be_checked()
        expect(dialog).to_contain_text("Нарядов 2 · изделий 2 · мест 2")
        entire.last.click()
        expect(entire.first).to_be_checked()
        expect(dialog.locator('[role="checkbox"][disabled]')).to_have_count(2)
        dialog.get_by_label("Дата доставки",exact=True).fill(f["day"])
        dialog.get_by_label("С",exact=True).fill("10:00")
        dialog.get_by_label("До",exact=True).fill("16:00")
        dialog.get_by_label("Контакт в филиале",exact=True).fill("Стойка регистрации")
        check(p,dialog)
        button(dialog,"Проверить сборку").click()
        expect(dialog).to_contain_text("Предпросмотр сборки")
        expect(dialog).to_contain_text("Не войдут в сборку · 2")
        expect(dialog).to_contain_text(total)
        check(p,dialog)
        p.set_viewport_size(dict(width=1440,height=1100))
        dialog.evaluate("el=>el.scrollTo(0,0)")
        p.screenshot(path=folder/"Dental-pack-review.png")
        submit=button(dialog,"Подтвердить сборку")
        expect(submit).to_be_disabled()
        dialog.get_by_role("checkbox",name="Проверены состав, упаковка и назначение каждого места").click()
        submit.click()
        p.wait_for_url("**/#/journal/packing?list=*")
        assert all(get("journal",id=k)["charged"] is None for k in f["orders"])
        print("Review OK. All-or-none and partial orders. Four places, two exclusions, one courier request, zero charges.")
    else:
        p.goto(ORIGIN+"/#/journal/packing?list="+lists[0]["id"])
    card=get("journal",id=a)
    if not card["handoffs"]:
        expect(p.get_by_text("К самовывозу",exact=True)).to_have_count(3)
        button(p,"Бирки мест · 4").click()
        expect(p.locator(".tag-page > .tag-sheet")).to_have_count(4)
        p.pdf(path=folder/"Dental-pack-labels.pdf",format="A4",print_background=True)
        p.keyboard.press("Escape")
        expect(dialog).to_have_count(0)
        check(p,p.get_by_role("main"))
        p.screenshot(path=folder/"Dental-pack-mobile.png",full_page=True)
        print("Sheet OK. Four labels exported. Six viewport sizes.")
        p.goto(ORIGIN+"/#/journal/"+a)
        expect(dialog).to_contain_text("Сверьте места перед выдачей")
        dialog.get_by_label("Получатель",exact=True).fill("Получатель проверки")
        receipt=dialog.get_by_role("checkbox",name="Указанные изделия переданы получателю")
        places=dialog.get_by_role("checkbox",name=re.compile("Лист № 1 · место"))
        submit=button(dialog,card["next_action"])
        expect(places).to_have_count(2)
        for i in range(2):
            receipt.click()
            expect(submit).to_be_disabled()
            places.nth(i).click()
            expect(receipt).not_to_be_checked()
        receipt.click()
        expect(submit).to_be_enabled()
        with p.expect_response(lambda r:"action=journal-handoff" in r.url) as reply:
            submit.click()
        assert reply.value.ok
    card=get("journal",id=a)
    assert card["charged"]==900000 and len(card["handoffs"])==1
    assert all(get("journal",id=k)["charged"] is None for k in (b,c))
    assert not errors,errors
    print("Pickup OK. One receipt, two verified places, 9000 RUB, no other charges or JS errors.")
    # Read labels made by the application using its local photo decoder.
    # This uses an uncollected pickup and an adjacent courier item on the same list.
    p.set_viewport_size(dict(width=1440,height=950))
    p.goto(ORIGIN+"/#/journal/packing?list="+get("journal-packing")["rows"][0]["id"])
    button(p,"Бирки мест · 2").click()
    marks=dialog.locator(".tag-list .tag-sheet")
    expect(marks).to_have_count(2)
    images=[marks.nth(i).locator("svg[role=img],svg:has(title)").last.screenshot() for i in range(2)]
    p.pdf(path=folder/"Dental-pack-remaining.pdf",format="A4",print_background=True)
    p.keyboard.press("Escape")
    expect(dialog).to_have_count(0)
    p.set_viewport_size(dict(width=390,height=844))
    p.goto(ORIGIN+"/#/journal/"+c)
    expect(dialog).to_contain_text("Сверьте места перед выдачей")
    def scan(index,message):
        button(dialog,"Сканировать").click()
        reader=p.get_by_role("dialog",name="Сканировать бирку")
        reader.locator('[type="file"]').set_input_files(dict(name="mark.png",mimeType="image/png",buffer=images[index]))
        expect(reader).to_have_count(0)
        expect(dialog).to_contain_text(message)
    field=dialog.get_by_role("checkbox",name=re.compile("Лист № 1 · место 4"))
    scan(1,"Место 4 проверено")
    expect(field).to_be_checked()
    scan(1,"Место 4 уже проверено")
    receipt=dialog.get_by_role("checkbox",name="Указанные изделия переданы получателю")
    receipt.click()
    scan(0,"Этой бирки нет в выбранной выдаче")
    expect(receipt).not_to_be_checked()
    expect(field).not_to_be_checked()
    scan(1,"Место 4 проверено")
    expect(field).to_be_checked()
    field.scroll_into_view_if_needed()
    p.screenshot(path=folder/"Dental-pack-scan.png")
    assert get("journal",id=c)["charged"] is None and not errors,errors
    print("Scan OK. Pickup QR, repeated scan, courier mismatch resets both confirmations. No charge.")
    browser.close()
