"""Synthetic case from resume_order.prepare, with an isolated account supplied on stdin."""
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
with tempfile.TemporaryDirectory(prefix="resume-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    number=fixture.get("legacy","0018")
    target="Рабочий наряд № "+str(fixture.get("number",1))
    p.on("pageerror",lambda e: errors.append(str(e)))
    if fixture.get("opening"):
        from opening_browser import stage_stock, confirm_stock
        stage_stock(p,fixture,folder)
    p.goto(ORIGIN+"/#/journal")
    p.get_by_label("Найти наряд",exact=True).fill(number)
    p.get_by_role("button",name="№ "+number,exact=False).click()
    sheet=p.get_by_role("dialog")
    def field(name):
        return sheet.get_by_label(name,exact=True)
    def pick(label, option):
        field(label).click()
        p.get_by_role("option",name=option,exact=False).first.click()
    def fits():
        assert sheet.evaluate("node=>node.scrollWidth<=node.clientWidth+1")
    def save(name):
        prefix="Dental-reserved-" if fixture.get("opening") else "Dental-transfer-"
        if fixture.get("free"):
            prefix="Dental-free-transfer-"
        sheet.screenshot(path=str(folder/(prefix+name+".png")))
    expect(sheet).to_contain_text("Участок CAD")
    if button(sheet,target).is_visible():
        button(sheet,target).click()
    else:
        if fixture.get("free"):
            expect(sheet).to_contain_text("Для каждого укажите основание")
        button(sheet,"Подготовить перенос").click()
        expect(field("Клиника в Dental")).to_be_disabled()
        pick("Врач","Смирнова")
        pick("Филиал","Центральный")
        pick("Выдача","Самовывоз")
        field("Срок сдачи").fill(fixture["due"])
        pick("Работа из каталога","Мост целиком")
        pick("Конструкция","Мост")
        pick("Исходник","Цифровой")
        field("Зубы FDI").fill("14 15 16")
        field("Оттенок").fill("A2")
        pick("Этап 1 · Подготовить каркас","T-05")
        pick("Этап 2 · Моделирование","T-04")
        pick("Техник","Техник смены")
        field("Срок этапа").fill(fixture["step"])
        pick("Примерка после этапа","T-04")
        pick("Формат примерки","Цифровая")
        field("Дата примерки").fill(fixture["fitting"])
        field("Начало").fill("10:00")
        field("Окончание").fill("11:00")
        field("Контакт").fill("Тестовый врач")
        field("Основание переноса").fill("Сверена ведомость В-32А")
        if fixture.get("free"):
            reason=field("Основание бесплатной работы · I-02")
            expect(reason).to_have_attribute("required","")
            reason.fill("Пробная сверка")
            field("Зубы FDI").fill("14 15")
            expect(reason).to_have_value("")
            field("Зубы FDI").fill("14 15 16")
            reason.fill("Согласован учебный образец")
        fits()
        button(sheet,"Проверить перенос").click()
        expect(sheet).to_contain_text("Сохраняем цену наряда")
        if fixture.get("free"):
            expect(sheet).to_contain_text("Без оплаты · Согласован учебный образец")
            expect(sheet).to_contain_text("Весь наряд без оплаты")
        expect(sheet).to_contain_text("нужно 1,5 г")
        if fixture.get("opening"):
            expect(sheet).to_contain_text("резерв 1,5 г на T-04 ожидает переноса")
        expect(sheet).to_contain_text("состоялась 10.04.2025")
        expect(sheet).to_contain_text("останутся в истории",ignore_case=True)
        expect(button(sheet,"Перенести в журнал")).to_be_disabled()
        p.set_viewport_size(dict(width=390,height=844))
        fits()
        sheet.get_by_text("Сверка перед переносом",exact=True).evaluate("e=>e.scrollIntoView()")
        save("mobile")
        button(sheet,"Изменить").click()
        expect(field("Зубы FDI")).to_have_value("14 15 16")
        fits()
        button(sheet,"Проверить перенос").click()
        expect(sheet).to_contain_text("Сохраняем цену наряда")
        p.set_viewport_size(dict(width=1366,height=975))
        sheet.get_by_role("checkbox").click()
        expect(button(sheet,"Перенести в журнал")).to_be_enabled()
        p.wait_for_timeout(250)
        sheet.get_by_text("Сверка перед переносом",exact=True).evaluate("e=>e.scrollIntoView()")
        save("review")
        button(sheet,"Перенести в журнал").click()
    expect(sheet.get_by_role("region",name="История до переноса")).to_contain_text("Участок CAD")
    expect(sheet).to_contain_text("Без оплаты" if fixture.get("free") else "Цена до переноса")
    expect(sheet).to_contain_text("Подготовка каркаса")
    expect(sheet).to_contain_text("Первая примерка · состоялась 10.04.2025")
    fits()
    save("live")
    p.keyboard.press("Escape")
    expect(sheet).not_to_be_visible()
    p.get_by_role("button",name="№ "+number,exact=False).click()
    expect(button(sheet,target)).to_be_visible()
    expect(button(sheet,"Подготовить перенос")).not_to_be_visible()
    if fixture.get("opening"):
        p.keyboard.press("Escape")
        expect(sheet).not_to_be_visible()
        confirm_stock(p,fixture,folder)
    assert not errors,errors
    browser.close()
    print("Transfer UI OK. Live lookup by legacy number, role, FDI, fitting, 1.5 g, review, edit and replay guard.")
