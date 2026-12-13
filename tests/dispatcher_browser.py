"""Publish an ordinary route as a dispatcher through the isolated browser peer."""
from playwright.sync_api import expect
from isolated_browser_client import launch, session, check, button, choose


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("planner","")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"))
    expect(p.get_by_role("heading",name="Рейсы",exact=True)).to_be_visible()
    area=p.get_by_role("region",name="Заявки на рейс",exact=True)
    expect(area).to_contain_text("Заявки на рейс · 2")
    expect(area).to_contain_text("Без курьера")
    expect(button(p,"Сохранить лабораторию")).to_have_count(0)
    for section in ("finance","settings","staff","documents","logistics/couriers"):
        expect(p.locator('a[href="#/'+section+'"]')).to_have_count(0)
    check(p,area,folder,"queue","dispatcher")
    search=area.get_by_role("searchbox",name="Поиск заявок")
    search.fill(f["extra"][:8])
    expect(area.locator("li")).to_have_count(1)
    expect(area.locator("li a")).to_have_attribute("href","#/logistics/"+f["extra"])
    search.fill("северная клиника")
    expect(area.locator("li")).to_have_count(2)
    search.fill("")
    button(area,"Требуют внимания · 2").click()
    area.locator('a[href="#/logistics/'+f["visit"]+'"]').click()
    form=p.get_by_role("region",name="Данные визита")
    expect(form).to_contain_text("Улица Мира, 2")
    check(p,form,folder,"visit","dispatcher")
    form.get_by_text("Перенести визит",exact=True).click()
    p.get_by_label("Время с",exact=True).fill("11:30")
    p.get_by_label("Причина переноса",exact=True).fill("Подтверждено клиникой")
    button(p,"Сохранить перенос").click()
    expect(p.get_by_text("11:30–16:00",exact=False)).to_be_visible()
    choose(p,"Курьер на выезд","Курьер смены")
    button(p,"Назначить курьера").click()
    p.get_by_role("link",name="Маршрут курьера",exact=True).click()
    expect(area).to_contain_text("Не задана смена")
    p.get_by_label("Начало смены",exact=True).fill("08:00")
    p.get_by_label("Конец смены",exact=True).fill("18:00")
    p.get_by_label("Вместимость, мест",exact=True).fill("4")
    button(p,"Сохранить смену").click()
    expect(area).to_contain_text("Требуют внимания · 0")
    expect(p.get_by_text("Маршрут ожидает публикации",exact=True)).to_be_visible()
    button(p,"Опубликовать маршрут").click()
    expect(p.get_by_text("Опубликована версия 1",exact=True)).to_be_visible()
    expect(button(p,"Опубликовать маршрут")).to_be_disabled()
    expect(p.get_by_role("link",name="PDF маршрута")).to_have_count(1)
    p.goto(p.url.split("#")[0]+"#/logistics/routes")
    button(area,"Требуют внимания · 1").click()
    expect(area.locator("li")).to_have_count(1)
    expect(area.locator("li a")).to_have_attribute("href","#/logistics/"+f["extra"])
    owner=visit("email","staff")
    choose(owner,"Роль","Диспетчер")
    assert [a for _,a,_ in saved]==["logistics-reschedule","dispatch-assign","routing-shift","courier-publish"],saved
    assert not errors,errors
    browser.close()
    print("PASS dispatcher UI: isolated workplace, attention filter, visit, time, assignment, shift, publication, role picker, six sizes.")


if __name__=="__main__":
    launch(run)
