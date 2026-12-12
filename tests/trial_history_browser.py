"""Download both samples and rehearse a migration only in an empty synthetic lab."""
import base64
import csv
import json
import hashlib
import io
import zipfile
import os
import sys
import tempfile
import uuid
import urllib.error
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN
from supply_roles import sign_in

fixture=json.load(sys.stdin)
assert all(fixture[k].endswith("@example.test") for k in ("email","administrator"))
owner,office=[sign_in(fixture[k],fixture["password"]) for k in ("email","administrator")]
assert owner.session()["lab_id"]==office.session()["lab_id"]==fixture["lab"]
assert owner.session()["journal"] and not owner.request("journal",filter="all")["count"]
history=lambda:owner.request("trial-import")["history"]
assert not history() or history()[0]["reverted_at"]
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
def button(root,name):
    return root.get_by_role("button",name=name,exact=True)

def archive_pages(p,folder):
    template=owner.request("trial-import",template="csv")["file"]
    rows=list(csv.reader(io.StringIO(base64.b64decode(template).decode("utf-8-sig")),delimiter=";"))
    for i in range(1,25):
        order=rows[3].copy()
        order[1],order[4],order[5]=f"X-{i:02}",f"000-{i:02}-0017",f"ШТИФТ-{i:02}"
        rows.append(order)
    sheet=io.StringIO()
    csv.writer(sheet,delimiter=";").writerows(rows)
    cmd=dict(source="ztl12",organization="LAB-01",as_of="2025-04-30",format="csv",
             file=base64.b64encode(sheet.getvalue().encode("utf-8-sig")).decode(),
             mapping=owner.request("trial-import")["columns"])
    def save():
        plan=owner.request("trial-preview",cmd)
        assert plan["can_save"]
        return owner.request("trial-confirm",dict(cmd,version=plan["version"]))["number"]
    batch=save()
    try:
        page=office.request("journal",q="0017")
        assert page["archive_count"]==25 and len(page["archive"])==12 and not page["count"]
        second=office.request("journal-archive-page",q="0017",batch=batch,page=2)
        assert second["archive"][0]["external_key"]=="X-12"
        p.goto(ORIGIN+"/#/journal")
        field=p.get_by_label("Найти наряд",exact=True)
        field.fill("0017")
        archive=p.get_by_role("region",name="Совпадения в пробной копии")
        nav=archive.get_by_role("navigation",name="Страницы архива")
        expect(archive).to_contain_text("Найдено 25")
        expect(archive.get_by_role("button",name="№ ").first).to_contain_text("№ 0017")
        button(nav,"Далее").click()
        expect(archive).to_contain_text("ШТИФТ-12")
        archive.screenshot(path=str(folder/"Dental-archive-pages.png"))
        p.set_viewport_size(dict(width=390,height=844))
        button(nav,"Далее").click()
        result=archive.get_by_role("button",name="№ 000-24-0017")
        expect(result).to_be_visible()
        expect(button(nav,"Далее")).to_be_disabled()
        assert archive.evaluate("node=>node.scrollWidth<=node.clientWidth+1")
        archive.screenshot(path=str(folder/"Dental-archive-pages-mobile.png"))
        result.click()
        expect(p.get_by_role("dialog")).to_contain_text("Старый наряд № 000-24-0017")
        p.keyboard.press("Escape")
        expect(nav).to_contain_text("3 из 3")
        button(nav,"Назад").click()
        expect(archive).to_contain_text("ШТИФТ-12")
        owner.request("trial-rollback",dict(number=batch))
        previous,batch=batch,save()
        office.request("journal-archive-page",q="0017",batch=previous,page=3,expect=409)
        button(nav,"Далее").click()
        button(archive,"Обновить поиск").click()
        expect(nav).to_contain_text("1 из 3")
        expect(archive).to_contain_text("Пробная копия № "+str(batch))
        field.fill("штифт-24")
        expect(archive).to_contain_text("Найдено 1")
        expect(nav).not_to_be_visible()
        expect(result).to_be_visible()
    finally:
        if not history()[0]["reverted_at"] and history()[0]["number"]==batch:
            owner.request("trial-rollback",dict(number=batch))
    print("U03 OK. Paged 25 results, exact match, mobile, card, back, stale copy rejection and refresh.")

with tempfile.TemporaryDirectory(prefix="archive-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    ctx=browser.new_context(viewport=dict(width=1366,height=850),locale="ru-RU")
    session=ctx.request.get(ORIGIN+"/api.php?action=session").json()
    response=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=fixture["email"],password=fixture["password"]),
        headers={"X-CSRF-Token":session["csrf"],"X-Request-Id":str(uuid.uuid4())})
    assert response.ok
    p=ctx.new_page()
    p.set_default_timeout(12000)
    def editor():
        p.goto(ORIGIN+"/#/settings/import")
        p.get_by_label("Код организации").fill("LAB-01")
        p.get_by_label("Дата переноса").fill("2025-04-30")
    def check(file):
        p.get_by_label("Файл CSV или XLSX",exact=False).set_input_files(file)
        button(p,"Проверить файл").click()
    editor()
    p.get_by_text("Только наряды и сальдо",exact=True).first.click()
    p.get_by_role("option",name="Наряды, операции и документы").click()
    for fmt in ["xlsx","csv"]:
        with p.expect_download() as waiting:
            button(p,"Расширенный "+fmt.upper()).click()
        waiting.value.save_as(folder/("Dental-history."+fmt))
    check(folder/"Dental-history.xlsx")
    audit=p.get_by_role("region",name="Сверка выработки")
    expect(audit).to_contain_text("Открытых операций 1")
    expect(audit).to_contain_text("Техник Б")
    audit.evaluate("node=>node.scrollIntoView({block:'center',behavior:'instant'})")
    p.evaluate("()=>document.fonts.ready")
    audit.screenshot(path=str(folder/"Dental-history-earnings.png"),animations="disabled")
    button(p,"Сохранить пробную копию").click()
    expect(button(p,"Откатить копию")).to_be_visible()
    batch=history()[0]["number"]
    report=owner.request("trial-import")["report"]
    assert report["audit"]["booked"]==185000 and report["balance"]==449975
    pdf=os.environ.get("DENTAL_TRIAL_PDF")
    if pdf:
        original=Path(pdf).read_bytes()
        row=p.get_by_role("row").filter(has_text="С-041")
        button(row,"Приложить PDF").click()
        modal=p.get_by_role("dialog")
        modal.get_by_label("Обезличенный PDF до 4 МБ").set_input_files(pdf)
        modal.get_by_role("checkbox").click()
        button(modal,"Сохранить PDF").click()
        expect(row.get_by_role("link",name="Скачать PDF",exact=False)).to_be_visible()
        file,=owner.request("trial-import")["files"]
        assert file["sha256"]==hashlib.sha256(original).hexdigest()
        office.request("trial-pdf",id=file["id"],expect=403)
        with owner.http.open(ORIGIN+"/api.php?action=lab-export",timeout=30) as resp:
            with zipfile.ZipFile(io.BytesIO(resp.read())) as z:
                docs=[json.loads(line) for line in z.read("data/trial_document_files.jsonl").splitlines()]
                meta=next(f for f in docs if f["id"]==file["id"])
                assert z.read(meta["export_path"])==original
                assert len(z.read("data/trial_archive_orders.jsonl").splitlines())>=2
    editor()
    check(folder/"Dental-history.csv")
    expect(p.get_by_text("Новых записей нет.",exact=False)).to_be_visible()
    assert history()[0]["number"]==batch
    assert len(office.request("journal",q="0017")["archive"])==1
    # Client.request reserves key for POST idempotency. Send the read key in the URL.
    card_url=ORIGIN+"/api.php?action=journal-archive&batch="+str(batch)+"&key=O-01"
    with office.http.open(card_url,timeout=12) as res:
        card=json.load(res)
    assert card["order"]["price"]==900000 and "paid" not in card["order"]
    assert not card["staff"] and not any("rate" in row or "statement" in row for row in card["rows"])
    office.request("trial-import",expect=403)
    p.goto(ORIGIN+"/#/journal")
    def search(number):
        p.get_by_label("Найти наряд",exact=True).fill(number)
        p.get_by_role("button",name="№ "+number,exact=False).click()
        return p.get_by_role("dialog")
    sheet=search("0017")
    expect(sheet).to_contain_text("Ведомость № В-31")
    expect(sheet).to_contain_text("Счёт № С-041")
    expect(sheet).to_contain_text("Акт № А-018")
    if pdf:
        with p.expect_download() as waiting:
            sheet.get_by_role("link",name="Скачать PDF",exact=False).click()
        assert waiting.value.path().read_bytes()==original
    sheet.locator('section[aria-label="Операции"]').screenshot(path=str(folder/"Dental-history-operations.png"))
    sheet.get_by_role("region",name="Документы").screenshot(path=str(folder/"Dental-history-documents.png"))
    p.keyboard.press("Escape")
    expect(sheet).not_to_be_visible()
    p.set_viewport_size(dict(width=390,height=844))
    sheet=search("0018")
    expect(sheet).to_contain_text("Моделирование моста")
    expect(sheet).to_contain_text("Открыто · до 07.05.2025")
    expect(sheet).to_contain_text("Участок CAD")
    assert sheet.evaluate("node=>node.scrollWidth<=node.clientWidth+1")
    sheet.screenshot(path=str(folder/"Dental-history-open.png"))
    p.keyboard.press("Escape")
    expect(sheet).not_to_be_visible()
    p.set_viewport_size(dict(width=1366,height=850))
    p.goto(ORIGIN+"/#/settings/import")
    button(p,"Откатить копию").click()
    button(p,"Подтвердить откат").click()
    expect(button(p,"Откатить копию")).not_to_be_visible()
    assert history()[0]["reverted_at"]
    if pdf:
        with owner.http.open(ORIGIN+"/api.php?action=trial-pdf&id="+file["id"],timeout=15) as result:
            assert result.read()==original
        print("Original verified from journal card, lab ZIP and after rollback. Office role denied.")
    assert not owner.request("journal",filter="all",q="0018")["archive"]
    try:
        office.http.open(card_url,timeout=12)
        raise AssertionError("Reverted order still accessible")
    except urllib.error.HTTPError as error:
        assert error.code==404
    assert not owner.request("journal",filter="all")["count"]
    archive_pages(p,folder)
    browser.close()
    print("Trial archive: XLSX saved, CSV matched 19 rows, protected office lookup, 0017 and 0018, desktop/mobile, rollback OK.")
