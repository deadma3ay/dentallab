"""An owner grants an exception, the administrator reviews it on a clean clinic change."""
import re
from playwright.sync_api import expect
from isolated_browser_client import launch, session, add, choose, check, button


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    rule="Стандартный комплект по артикулу"
    owner=visit("email","catalog/"+f["kit"])
    print("UI",owner.locator('script[src*="assets/index-"]').get_attribute("src"))
    owner.get_by_text("Работа без исходника",exact=True).click()
    reason=owner.get_by_label("Основание по шаблону")
    reason.fill(rule)
    form=owner.locator("form").filter(has=reason)
    check(owner,form,folder,"setting","input-rules")
    button(form,"Сохранить").click()
    owner.wait_for_url(re.compile(r".*#/catalog$"))
    p=visit("administrator","journal/new")
    choose(p,"Клиника","Белая линия")
    choose(p,"Врач","Ким")
    p.get_by_label("Срок",exact=True).fill(f["due"])
    add(p,"Комплект кап","Выбрать")
    qty=p.get_by_label("Количество по тарифу")
    qty.fill("2")
    content=p.get_by_label("Состав комплекта")
    content.fill("Прежний текст")
    note=p.get_by_label("Комментарий для техника")
    note.fill("Первая клиника")
    confirm=button(p,"Принять наряд")
    expect(confirm).to_be_enabled()
    choose(p,"Что передаёт клиника","Без исходника")
    expect(p.get_by_text(rule,exact=True)).to_be_visible()
    choose(p,"Клиника","Новая линия")
    button(p,"Оставить состав без описаний").click()
    expect(qty).to_have_value("2")
    for field in [content,note,p.get_by_label("Срок",exact=True)]:
        expect(field).to_have_value("")
    expect(p.get_by_role("combobox",name="Что передаёт клиника",exact=True)).to_have_value(re.compile(re.escape("Скан")))
    expect(p.get_by_text(rule,exact=True)).to_have_count(0)
    print("PASS clinic switch: 2 units preserved. No description, note, date or exemption carried forward.")
    choose(p,"Врач","Крылов")
    p.get_by_label("Срок",exact=True).fill(f["due"])
    content.fill("Два стандартных набора")
    expect(confirm).to_be_enabled()
    choose(p,"Что передаёт клиника","Без исходника")
    expect(p.get_by_text(rule,exact=True)).to_be_visible()
    expect(confirm).to_be_enabled()
    check(p,p.locator("fieldset").filter(has=confirm),folder,"journal","input-rules")
    confirm.click()
    p.wait_for_url(re.compile(r".*#/journal/[0-9a-f-]{36}"))
    expect(p.get_by_text("Без исходника · "+rule,exact=True)).to_be_visible()
    assert [a for _,a,_ in saved]==["journal-create"]
    assert not errors,errors
    browser.close()
    print("PASS input rules UI: catalog to journal, no false pickup, saved with the reason, six viewport sizes")


if __name__=="__main__":
    launch(run)
