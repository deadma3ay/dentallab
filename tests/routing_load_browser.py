"""Exercise manual dispatch on the actual UI with the API wired to a disposable database."""
from playwright.sync_api import expect
from isolated_browser_client import launch, session, check, button, choose


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","logistics/routes")
    p.get_by_label("Дата маршрута",exact=True).fill(f["date"])
    choose(p,"Курьер","Курьер смены")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"))
    summary=p.get_by_role("region",name="Загрузка курьера",exact=True)
    expect(summary).to_contain_text("Вместимость в местах")
    button(p,"Данные для расчёта").click()
    capacity=p.get_by_label("Вместимость, мест",exact=True)
    capacity.fill("2")
    check(p,capacity.locator("xpath=ancestor::form"),folder,"shift","load")
    button(p,"Сохранить смену").click()
    expect(summary).to_contain_text("Перегруз после остановки № 1")
    expect(summary).to_contain_text("4 из 2")
    publish=button(p,"Опубликовать маршрут")
    expect(publish).to_be_disabled()
    button(p,"Данные для расчёта").click()
    section=summary.locator("xpath=ancestor::section[1]")
    check(p,section,folder,"over","load")
    p.set_viewport_size(dict(width=390,height=844))
    button(section,"Выше · Северная клиника").last.click()
    expect(section).to_contain_text("После остановки 0 из 2")
    expect(summary).not_to_contain_text("Перегруз")
    expect(publish).to_be_enabled()
    check(p,section,folder,"fit","load")
    publish.click()
    expect(section).to_contain_text("Опубликована версия 1")
    expect(publish).to_be_disabled()
    assert [a for _,a,_ in saved]==["routing-shift","courier-publish"]
    assert saved[-1][2]["revision"]==1
    assert not errors,errors
    browser.close()
    print("PASS load UI: saved limit 2, peak 4 blocked, reorder on phone, delivery before pickup, peak 2, published once, six sizes.")


if __name__=="__main__":
    launch(run)
