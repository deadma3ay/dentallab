"""Exercise the administrator form and the doctor basket on isolated data."""
import re
from playwright.sync_api import expect
from isolated_browser_client import launch, session, add, choose, check, button


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    doctor=visit("doctor","orders/new")
    doctor.get_by_text("Название, срочность и номер работы",exact=True).click()
    doctor.get_by_label("Название заказа").fill("Две работы из каталога")
    doctor.get_by_label("Срок",exact=True).fill(f["due"])
    print("UI",doctor.locator('script[src*="assets/index-"]').get_attribute("src"))
    add(doctor,"Комплект кап","Добавить в заказ")
    row=doctor.get_by_role("region",name="Работа 1")
    row.get_by_label("Зубы FDI").fill("11 12 13")
    row.get_by_label("Состав комплекта").fill("Две капы и футляр")
    expect(row.get_by_label("Количество по тарифу")).to_have_value("1")
    add(doctor,"Ремонт протеза","Добавить в заказ")
    second=doctor.get_by_role("region",name="Работа 2")
    second.get_by_label("Количество по тарифу").fill("2")
    second.get_by_label("Что отремонтировать").fill("Восстановить два элемента")
    total=doctor.get_by_role("region",name="Расчёт по каталогу")
    expect(total).to_contain_text(re.compile(r"5\s*000,00"))
    check(doctor,doctor.locator("form").filter(has=total),folder,"visit","tariff-items")
    button(doctor,"Создать заказ").click()
    doctor.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
    print("PASS portal basket: one kit with three teeth and two billed repairs, 5000 RUB")
    admin=visit("administrator","journal/new")
    choose(admin,"Клиника","Белая линия")
    choose(admin,"Врач","Ким")
    admin.get_by_label("Срок",exact=True).fill(f["due"])
    add(admin,"Ремонт протеза","Выбрать")
    admin.get_by_label("Что отремонтировать").fill("Восстановить два элемента")
    admin.get_by_label("Количество по тарифу").fill("2")
    button(admin,"Добавить работу").click()
    add(admin,"Комплект кап","Выбрать")
    admin.get_by_label("Состав комплекта").fill("Две капы и футляр")
    for t in ("11","12","13"):
        button(admin,t).click()
    count=admin.get_by_label("Количество по тарифу")
    expect(count).to_have_value("1")
    confirm=button(admin,"Принять наряд")
    expect(confirm).to_be_enabled()
    count.fill("0")
    expect(confirm).to_be_disabled()
    count.fill("1")
    expect(confirm).to_be_enabled()
    expect(admin.get_by_text("Итого · изделий 2")).to_be_visible()
    calc=admin.locator('[aria-label="Расчёт по работам"]')
    expect(calc).to_contain_text("2 ед.")
    expect(calc).to_contain_text("1 компл.")
    check(admin,admin.locator('[aria-label="Состав наряда"]').locator('..'),folder,"queue","tariff-items")
    confirm.click()
    admin.wait_for_url(re.compile(r".*#/journal/[0-9a-f-]{36}"))
    assert [a for _,a,_ in saved]==["new-order","journal-create"]
    assert not errors,errors
    browser.close()
    print("PASS tariff UI: 2 deliverables, blocked zero, saved by administrator, six viewport sizes")


if __name__=="__main__":
    launch(run)
