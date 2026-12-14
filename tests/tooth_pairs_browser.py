"""Catalogue pair controls through the isolated PHP and PostgreSQL peer."""
import re
from playwright.sync_api import expect
from smoke import ORIGIN
from isolated_browser_client import launch, session, add, choose, check, button


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    owner=visit("email","catalog/"+f["P-ZR"])
    heading=owner.get_by_text("Работы на одном зубе",exact=True)
    expect(heading).to_be_visible()
    print("UI",owner.locator('script[src*="assets/index-"]').get_attribute("src"))
    add(owner,"Мост","Выбрать работу")
    panel=heading.locator("../..")
    check(owner,panel,folder,"allow")
    button(owner,"Разрешить сочетание").click()
    expect(owner.locator('[aria-label="Разрешённые сочетания"]')).to_contain_text("P-BR")
    owner.goto(ORIGIN+"/#/catalog/"+f["P-BR"])
    owner.reload()
    expect(owner.locator('[aria-label="Разрешённые сочетания"]')).to_contain_text("P-ZR")
    print("PASS owner pair persisted and read from the other item")
    doctor=visit("doctor","orders/new")
    doctor.get_by_text("Название, срочность и номер работы",exact=True).click()
    doctor.get_by_label("Название заказа").fill("Две работы из каталога")
    doctor.get_by_label("Срок",exact=True).fill(f["due"])
    for n,(name,teeth) in enumerate([("Коронка из циркония","14"),("Мост","14 15 16")],1):
        add(doctor,name,"Добавить в заказ")
        row=doctor.get_by_role("region",name="Работа "+str(n))
        row.get_by_label("Зубы FDI").fill(teeth)
        row.get_by_label("Оттенок",exact=True).fill("A2")
    total=doctor.get_by_role("region",name="Расчёт по каталогу")
    expect(total).to_contain_text(re.compile(r"16\s*200,00"))
    check(doctor,doctor.locator("form").filter(has=total),folder,"portal")
    button(doctor,"Создать заказ").click()
    doctor.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
    print("PASS doctor submitted at personal price 16200")
    admin=visit("administrator","journal/new")
    choose(admin,"Клиника","Белая линия")
    choose(admin,"Врач","Ким")
    admin.get_by_label("Срок",exact=True).fill(f["due"])
    for n,(name,teeth) in enumerate([("Коронка из циркония",["14"]),("Мост",["14","15","16"])]):
        if n:
            button(admin,"Добавить работу").click()
        add(admin,name,"Выбрать")
        admin.get_by_label("Оттенок",exact=True).fill("А2")
        for t in teeth:
            button(admin,t).click()
    confirm=button(admin,"Принять наряд")
    expect(confirm).to_be_enabled()
    block=admin.locator('[aria-label="Состав наряда"]')
    check(admin,block,folder,"works")
    button(owner,"Запретить").click()
    button(owner,"Запретить сочетание").click()
    expect(owner.get_by_text(re.compile("Удалено разрешение"))).to_be_visible()
    doctor.goto(ORIGIN+"/#/orders/new")
    for n,(name,teeth) in enumerate([("Мост","14 15 16"),("Коронка из циркония","14")],1):
        add(doctor,name,"Добавить в заказ")
        row=doctor.get_by_role("region",name="Работа "+str(n))
        row.get_by_label("Зубы FDI").fill(teeth)
    expect(total).to_contain_text("Зуб 14 выбран дважды. Для этой пары нет разрешения")
    expect(button(doctor,"Создать заказ")).to_be_disabled()
    row.get_by_label("Зубы FDI").fill("13")
    expect(total).to_contain_text(re.compile(r"16\s*200,00"))
    print("PASS portal warns about the conflict and recalculates after changing the tooth")
    button(admin,"Сверить работы с каталогом").click()
    expect(block).to_contain_text("нет разрешения")
    expect(confirm).to_be_disabled()
    check(admin,block,folder,"conflict")
    add(owner,"Коронка из циркония","Выбрать работу")
    button(owner,"Разрешить сочетание").click()
    expect(owner.locator('[aria-label="Разрешённые сочетания"]')).to_contain_text("P-ZR")
    button(admin,"Сверить работы с каталогом").click()
    expect(confirm).to_be_enabled()
    confirm.click()
    admin.wait_for_url(re.compile(r".*#/journal/[0-9a-f-]{36}"))
    assert [a for _,a,_ in saved]==["journal-tooth-pair","new-order","journal-tooth-pair","journal-tooth-pair","journal-create"]
    assert not errors,errors
    browser.close()
    print("PASS administrator recheck blocked and released. Two orders, three rule changes, six viewport sizes.")


if __name__=="__main__":
    launch(run)
