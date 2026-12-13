"""On-demand route preparation in an isolated laboratory, without provider traffic."""
from playwright.sync_api import expect
from isolated_browser_client import launch, session, check, button, choose


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","logistics/routes")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"))
    button(p,"Данные для расчёта").click()
    area=p.get_by_role("region",name="Подготовка рейса",exact=True)
    expect(area).to_contain_text("Вручную")
    button(area,"Включить по календарю").click()
    dialog=p.get_by_role("dialog")
    expect(dialog).to_contain_text("Отправка в Яндекс")
    button(dialog,"Отмена").click()
    assert not saved
    button(area,"Включить по календарю").click()
    button(dialog,"Включить подготовку").click()
    expect(area).to_contain_text("Часть данных требует проверки")
    expect(area).to_contain_text("Заявок 1")
    expect(area).to_contain_text("подходит 0")
    check(p,area,folder,"hold","morning")
    p.goto(p.url.split("#")[0]+"#/notifications")
    notice=p.get_by_role("link",name="Проверьте заявки на рейс",exact=False)
    expect(notice).to_have_count(1)
    expect(notice).to_have_attribute("href","#/logistics/routes?date="+f["date"]+"&inputs=1")
    notice.click()
    expect(area).to_contain_text("По календарю лаборатории")
    expect(p.get_by_label("Дата маршрута",exact=True)).to_have_value(".".join(reversed(f["date"].split("-"))))
    choose(p,"Курьер","Курьер смены")
    p.get_by_label("Начало смены",exact=True).fill("08:00")
    p.get_by_label("Конец смены",exact=True).fill("18:00")
    p.get_by_label("Вместимость, мест",exact=True).fill("4")
    button(p,"Сохранить смену").click()
    expect(p.get_by_label("Вместимость, мест",exact=True)).to_have_value("4")
    choose(p,"Курьер","Все курьеры")
    expect(area).to_contain_text("Заявки собраны в очередь")
    expect(area).to_contain_text("подходит 1")
    check(p,area,folder,"ready","morning")
    plan=p.get_by_role("region",name="Предложение маршрута",exact=True)
    expect(plan).to_contain_text("подготовка к открытию лаборатории")
    expect(button(plan,"Запросить расчёт")).to_be_disabled()
    p.set_viewport_size(dict(width=390,height=844))
    button(area,"Отключить подготовку").click()
    expect(dialog).to_contain_text("Ручные расчёты")
    button(dialog,"Отключить").click()
    expect(area).to_contain_text("Вручную")
    assert [a for _,a,_ in saved]==["routing-day-save","routing-shift","routing-day-save"],saved
    assert not errors,errors
    browser.close()
    print("PASS morning UI: opt-in, cancel, one notice, exact day, missing shift, queue, opt-out, six sizes.")


if __name__=="__main__":
    launch(run)
