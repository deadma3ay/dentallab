"""Owner, doctor and administrator use the same template. Preserve conflicting draft input."""
import re
from playwright.sync_api import expect
from isolated_browser_client import launch, session, add, choose, check, button


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","journal/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"))
    choose(p,"Клиника","Белая линия")
    choose(p,"Врач","Ким")
    p.get_by_label("Срок",exact=True).fill(f["due"])
    add(p,"Комплект кап","Выбрать")
    p.get_by_label("Оттенок",exact=True).fill("QA-A2")
    p.get_by_label("Комментарий для техника").fill("Два изделия в комплекте")
    confirm=button(p,"Принять наряд")
    expect(confirm).to_be_enabled()
    p.wait_for_timeout(1200)
    expect(p.get_by_text(re.compile("Черновик сохранён")).first).to_be_visible()
    owner=visit("email","catalog/"+f["kit"])
    choose(owner,"Система импланта","Не показывать")
    choose(owner,"Оттенок","Не показывать")
    choose(owner,"Выбор материала","Обязательно")
    form=owner.locator("form").filter(has=owner.get_by_label("Артикул",exact=True))
    check(owner,form,folder,"setting","work-fields")
    button(form,"Сохранить").click()
    owner.wait_for_url(re.compile(r".*#/catalog$"))
    p.reload()
    expect(p.get_by_text("Оттенок · QA-A2",exact=True)).to_be_visible()
    expect(confirm).to_be_disabled()
    button(p,"Убрать прежние значения").click()
    expect(p.get_by_label("Комментарий для техника")).to_have_value("Два изделия в комплекте")
    expect(p.get_by_label("Оттенок",exact=True)).to_have_count(0)
    expect(p.get_by_label("Система импланта",exact=True)).to_have_count(0)
    expect(confirm).to_be_disabled()
    p.get_by_label("Материал",exact=True).fill("Полимер")
    expect(confirm).to_be_enabled()
    check(p,p.locator("fieldset").filter(has=confirm),folder,"journal","work-fields")
    confirm.click()
    p.wait_for_url(re.compile(r".*#/journal/[0-9a-f-]{36}"))
    print("PASS owner changed the template while a draft was open. Explicit removal, preserved note, missing material blocked.")
    d=visit("doctor","orders/new")
    d.get_by_label("Название заказа").fill("Комплект по согласованию")
    d.get_by_label("Срок",exact=True).fill(f["due"])
    add(d,"Комплект кап","Добавить в заказ")
    row=d.get_by_role("region",name="Работа 1")
    expect(row.get_by_label("Система импланта")).to_have_count(0)
    expect(row.get_by_label("Оттенок")).to_have_count(0)
    expect(row.get_by_label("Материал")).to_be_visible()
    expect(row).to_contain_text("Для приёмки укажите материал")
    expect(button(d,"Создать заказ")).to_be_enabled()
    check(d,row,folder,"doctor","work-fields")
    button(d,"Создать заказ").click()
    d.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
    assert [a for _,a,_ in saved]==["journal-create","new-order"]
    assert not errors,errors
    browser.close()
    print("PASS work fields UI, doctor sends an incomplete request. Six viewport sizes, three roles.")


if __name__=="__main__":
    launch(run)
