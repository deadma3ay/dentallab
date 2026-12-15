"""Only use an isolated synthetic pilot owner from stdin. No actual user sessions."""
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
with tempfile.TemporaryDirectory(prefix="obs-check-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1366,height=850),locale="ru-RU")
    token=ctx.request.get(ORIGIN+"/api.php?action=session").json()["csrf"]
    response=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=fixture["email"],password=fixture["password"]),
        headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
    assert response.ok
    auth=ctx.request.get(ORIGIN+"/api.php?action=session").json()
    assert auth["user"]["lab_id"]==fixture["lab"] and auth["user"]["journal"] and auth["user"]["role"]=="owner"
    p=ctx.new_page()
    p.set_default_timeout(10000)
    p.on("pageerror",lambda e: errors.append(str(e)))
    def select(label,value):
        p.get_by_role('combobox',name=label,exact=True).click()
        p.get_by_role("option",name=value,exact=True).click()
    def field(name):
        return p.get_by_role("spinbutton",name=name,exact=True)
    def no_overflow():
        assert p.evaluate("document.documentElement.scrollWidth <= innerWidth")
        assert p.evaluate("Array.from(document.querySelectorAll('[role=dialog]')).every(node=>node.scrollWidth<=node.clientWidth+1)")
    def snapshot(file):
        p.screenshot(path=folder/("Dental-"+file+".png"))
    def start():
        button(p,'Новый замер').click()
        expect(p.get_by_role("dialog")).to_be_visible()
    def save():
        button(p,'Сохранить замер').click()
        expect(p.get_by_role("dialog")).to_have_count(0)
    p.goto(ORIGIN+"/#/settings")
    p.get_by_role("link",name="Открыть замеры").click()
    expect(p.get_by_role("heading",name="Замеры смены",exact=True)).to_be_visible()
    select("Сценарий","U03 · Поиск, выдача и оплата")
    select("Тип работы","С исключениями")
    expect(p.get_by_text("Нет данных",exact=True).first).to_be_visible()
    start()
    field("Номер участника").fill("3")
    select("Результат попытки","Всё верно")
    button(p,"Начать отсчёт").click()
    p.wait_for_timeout(160)
    button(p,"Наряд найден").click()
    button(p,"Ждём файл").click()
    p.wait_for_timeout(160)
    button(p,"Ждём человека").click()
    p.wait_for_timeout(160)
    button(p,"Продолжить").click()
    p.wait_for_timeout(150)
    button(p,"Стоп").click()
    for key in ["Ожидание файла","Ожидание человека","До нахождения наряда"]:
        assert float(field(key).input_value())>=0.1,key
    field("Активная работа").fill("100")
    field("До нахождения наряда").fill("12")
    field("Заполнено вручную").fill("4")
    field("Из них повторно").fill("2")
    field("Переходы").fill("3")
    snapshot("observations-form")
    save()
    p.reload()
    select("Сценарий","U03 · Поиск, выдача и оплата")
    select("Тип работы","С исключениями")
    expect(p.get_by_text("Dental · попытка 2 из 2",exact=True)).to_be_visible()
    p.set_viewport_size({"width":390,"height":844})
    no_overflow()
    start()
    expect(field("Номер участника")).to_have_value("3")
    assert field("Номер участника").get_attribute("readonly") is not None
    select("Результат попытки","Всё верно")
    field("Активная работа").fill("70")
    field("До нахождения наряда").fill("8")
    field("Заполнено вручную").fill("1")
    no_overflow()
    save()
    expect(p.get_by_text("Быстрее на 30%",exact=True)).to_be_visible()
    expect(p.get_by_text("Dental · попытка 1 из 2",exact=True)).to_be_visible()
    no_overflow()
    snapshot("observations-mobile")
    p.set_viewport_size({"width":1440,"height":1150})
    p.evaluate("window.scrollTo(0,0)")
    snapshot("observations")
    with p.expect_download() as download:
        button(p,"Скачать CSV").click()
    lines=download.value.path().read_text(encoding="utf-8-sig").splitlines()
    assert len(lines)==3 and "70000" in lines[1] and "100000" in lines[2] and "Участник" in lines[0]
    p.get_by_role("button",name="Действия пары №").first.click()
    p.get_by_role("menuitem",name="Исключить пару",exact=True).click()
    select("Причина исключения","Ошибка записи")
    button(p,"Исключить").click()
    expect(p.get_by_text("Исключено пар · 1",exact=True)).to_be_visible()
    expect(p.get_by_text("Завершённых пар · 0",exact=True)).to_be_visible()
    select("Тип работы","Типовая работа")
    expect(p.get_by_text("Пара № 1",exact=False)).to_be_visible()
    expect(button(p,"Скачать CSV")).to_have_count(0)
    assert not errors,errors
    browser.close()
    print("U03 and U08 OK, stopwatch, both waits, paired reload, 30%, CSV, exclusion and separate samples, 390px.")
