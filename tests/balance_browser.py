"""Synthetic case from journal_shift.setup, with an isolated account supplied on stdin."""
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
assert all(fixture[k].endswith("@example.test") for k in ("email","administrator"))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
def button(root,name):
    return root.get_by_role("button",name=name,exact=True)
with tempfile.TemporaryDirectory(prefix="balance-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    ctx=browser.new_context(viewport=dict(width=1366,height=850),locale="ru-RU")
    session=ctx.request.get(ORIGIN+"/api.php?action=session").json()
    response=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=fixture["email"],password=fixture["password"]),
        headers={"X-CSRF-Token":session["csrf"],"X-Request-Id":str(uuid.uuid4())})
    assert response.ok
    p=ctx.new_page()
    p.set_default_timeout(12000)
    assert ctx.request.get(ORIGIN+"/api.php?action=session").json()["user"]["lab_id"]==fixture["lab"]
    errors=[]
    p.on("pageerror",lambda e: errors.append(str(e)))
    p.goto(ORIGIN+"/#/settings/import")
    card=p.locator("#opening-balances")
    dialog=p.get_by_role("dialog")
    check=button(card,"Сверить остатки")
    posted=card.get_by_text("Перенесено в расчёты",exact=False)
    if not ctx.request.get(ORIGIN+"/api.php?action=trial-balance&batch="+str(fixture["batch"])).json()["payers"][0]["posted"]:
        check.click()
        expect(card.get_by_text("Наряд № 0017",exact=False)).to_be_visible()
        confirm=button(card,"Перенести в расчёты")
        expect(confirm).to_be_disabled()
        card.get_by_label("Основание переноса").fill("Проверка на учебной копии · контрольное сальдо 5 500 ₽")
        card.get_by_role("checkbox").click()
        expect(confirm).to_be_enabled()
        card.screenshot(path=folder/"Dental-balance-review.png")
        confirm.click()
    expect(posted).to_be_visible()
    card.get_by_role("link",name="Платежи и авансы").click()
    def receipt_action(label):
        first=p.get_by_role("table",name="Поступления клиники").locator("tbody tr").first
        first.locator('button[aria-label^="Действия поступления "]').click()
        p.get_by_role("menuitem",name=label,exact=True).click()
    receipt_action("История")
    expect(dialog.get_by_text("Распределений нет.").or_(button(dialog,"Отменить зачёт"))).to_be_visible()
    expect(button(dialog,"Сторнировать")).to_have_count(0)
    if button(dialog,"Отменить зачёт").count():
        button(dialog,"Отменить зачёт").click()
        dialog.get_by_label("Причина сторно").fill("Проверка повторного распределения")
        button(dialog,"Подтвердить сторно").click()
        expect(dialog).to_have_count(0)
    else:
        p.keyboard.press("Escape")
    receipt_action("Распределить")
    expect(dialog.get_by_text("Начальный долг на 30.04.2025")).to_be_visible()
    dialog.get_by_role("checkbox").first.click()
    dialog.get_by_role("textbox",name="0017",exact=False).fill("500")
    button(dialog,"Проверить распределение").click()
    button(dialog,"Подтвердить зачёт").click()
    expect(dialog).to_have_count(0)
    receipt_action("История")
    expect(dialog.get_by_text("Начальный долг",exact=False).first).to_be_visible()
    expect(button(dialog,"Отменить зачёт")).to_be_visible()
    p.keyboard.press("Escape")
    p.goto(ORIGIN+"/#/settings/import")
    card.get_by_role("link",name="Открыть сверку").click()
    area=p.get_by_role("region",name="Начальные расчёты")
    area.get_by_text("Долги и авансы при переносе").click()
    expect(area.get_by_text("Долг ",exact=False).last).to_contain_text("осталось")
    expect(p.get_by_text("Зачёт в начальный долг",exact=False).last).to_be_visible()
    p.get_by_role("region",name="Акт сверки").screenshot(path=folder/"Dental-balance-report.png")
    for title in ("CSV","Скачать акт сверки"):
        data=ctx.request.get(ORIGIN+p.get_by_role("link",name=title,exact=True).get_attribute("href"))
        assert data.ok
        if title=="CSV":
            csv=data.body().decode("utf-8-sig")
            assert "Входящий остаток" in csv and "5500,00" in csv and "0017" in csv
        else:
            assert data.body().startswith(b"%PDF")
    p.set_viewport_size(dict(width=390,height=844))
    p.goto(ORIGIN+"/#/settings/import")
    expect(posted).to_be_visible()
    card.get_by_role("combobox").first.click()
    p.get_by_role("option",name="K-02",exact=False).click()
    card.get_by_role("combobox").last.click()
    p.get_by_role("option",name="Вторая клиника",exact=False).click()
    check.click()
    expect(button(card,"Перенести в расчёты")).to_be_disabled()
    assert card.evaluate("e=>e.getBoundingClientRect().right<=innerWidth && e.scrollWidth<=e.clientWidth+1")
    card.screenshot(path=folder/"Dental-balance-mobile.png")
    assert not errors, errors
    browser.close()
    print("OK owner transfer, payment picker, credit history, statement CSV/PDF, manual match at 390px")
