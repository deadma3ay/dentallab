"""Exercise dispatch with a simulated timed proposal, never the paid provider."""
from playwright.sync_api import expect
from isolated_browser_client import launch, session, read_peer, check, button


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","logistics/routes")
    button(p,"Данные для расчёта").click()
    p.get_by_label("Дата маршрута",exact=True).fill(f["date"])
    scope=p.get_by_role("region",name="Частичный расчёт",exact=True)
    expect(scope).to_contain_text("Готовы к расчёту 2 из 5")
    for window in ("07:00–08:00","09:00–11:00","11:00–12:00"):
        expect(scope).to_contain_text(window)
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"))
    for name in ("Нужны координаты","Не задана смена","не помещаются в смену"):
        expect(scope).to_contain_text(name)
    for k in ("missing","shift","early"):
        expect(scope.locator('a[href="#/logistics/'+f[k]+'"]')).to_have_count(1)
    check(p,scope,folder,"review","routing")
    open_review=button(p,"Рассчитать проверенные заявки")
    open_review.click()
    dialog=p.get_by_role("dialog")
    expect(dialog).to_contain_text("2 из 5")
    button(dialog,"Отмена").click()
    assert not saved
    open_review.click()
    button(dialog,"Поставить в очередь").click()
    plan=p.get_by_role("region",name="Предложение маршрута",exact=True)
    expect(plan).to_contain_text("Частичный расчёт · вне расчёта 3")
    expect(plan).to_contain_text("Заявка на расчёт сохранена")
    assert len(saved)==1
    print('{"simulation":"valid"}',file=peer.stdin,flush=True)
    assert read_peer(peer)=={"ready":True}
    button(plan,"Обновить статус").click()
    expect(plan).to_contain_text("Предложение готово")
    expect(plan).to_contain_text("Прибытие 15:20")
    expect(plan).to_contain_text("Обслуживание 15:20–15:40")
    expect(plan).to_contain_text("Совмещённый визит")
    expect(plan).to_contain_text("Точки вне предложения")
    check(p,plan,folder,"proposal","routing")
    p.set_viewport_size(dict(width=390,height=844))
    expect(plan.get_by_text("Предложение",exact=True)).to_be_visible()
    expect(plan.get_by_role("table")).to_be_hidden()
    button(plan,"Опубликовать предложение").click()
    expect(dialog).to_contain_text("останутся в очереди")
    button(dialog,"Опубликовать").click()
    expect(plan).to_contain_text("Предложение опубликовано")
    assert [a for _,a,_ in saved]==["routing-calculate","routing-publish"]
    assert saved[-1][2]["revisions"]==[dict(courier_id=f["driver"],revision=1)]
    assert not errors,errors
    browser.close()
    print("PASS routing UI: 2 of 5, three links, cancel, queue, simulated 15:20, publish once, six sizes.")


if __name__=="__main__":
    launch(run)
