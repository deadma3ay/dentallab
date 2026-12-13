"""Lost receipt, confirmed receipt and one allowed poll, all via a local transport fixture."""
import json
from playwright.sync_api import expect
from isolated_browser_client import launch, session, read_peer, check, button, choose


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","logistics/routes")
    button(p,"Данные для расчёта").click()
    p.get_by_label("Дата маршрута",exact=True).fill(f["date"])
    plan=p.get_by_role("region",name="Предложение маршрута",exact=True)
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"))
    button(plan,"Рассчитать проверенные заявки").click()
    dialog=p.get_by_role("dialog")
    button(dialog,"Поставить в очередь").click()
    expect(plan).to_contain_text("Заявка на расчёт сохранена")
    def simulate(action):
        print(json.dumps({"simulation":action}),file=peer.stdin,flush=True)
        assert read_peer(peer)=={"ready":True}
        button(plan,"Обновить статус").click()
    simulate("lost")
    review=p.get_by_role("region",name="Сверка отправки",exact=True)
    expect(review).to_contain_text("Нужна сверка отправки")
    expect(review).to_contain_text("Запросов 1 из 3")
    expect(review).to_contain_text("Резерв 5,00")
    expect(button(plan,"Рассчитать проверенные заявки")).to_have_count(0)
    check(p,review,folder,"pending","receipt")
    button(review,"Сверить отправку").click()
    choose(p,"Ответ сервиса","Расчёт не принят")
    expect(dialog.get_by_label("Номер задачи в сервисе")).to_have_count(0)
    button(dialog,"Отмена").click()
    assert len(saved)==1
    p.set_viewport_size(dict(width=390,height=844))
    button(review,"Сверить отправку").click()
    choose(p,"Ответ сервиса","Расчёт принят")
    dialog.get_by_label("Номер задачи в сервисе").fill("routing-task-20381201")
    dialog.get_by_label("Номер обращения").fill("TEST-102")
    submit=button(dialog,"Сохранить результат")
    expect(submit).to_be_disabled()
    dialog.get_by_role("checkbox").check()
    expect(submit).to_be_enabled()
    check(p,dialog,folder,"review","receipt")
    p.set_viewport_size(dict(width=390,height=844))
    submit.click()
    expect(dialog).to_be_hidden()
    expect(plan).to_contain_text("Задача принята сервисом")
    expect(plan).to_contain_text("Запросов 1 из 3")
    expect(review).to_have_count(0)
    plan.get_by_text("Последние сверки",exact=True).click()
    expect(plan.get_by_text("routing-task-20381201",exact=False)).to_be_visible()
    simulate("poll")
    expect(plan).to_contain_text("Запросов 2 из 3")
    expect(plan).to_contain_text("Резерв 10,00")
    expect(plan).to_contain_text("Предложение готово")
    expect(plan).to_contain_text("Прибытие 15:20")
    check(p,plan,folder,"resume","receipt")
    button(plan,"Опубликовать предложение").click()
    button(dialog,"Опубликовать").click()
    expect(plan).to_contain_text("Предложение опубликовано")
    assert [a for _,a,_ in saved]==["routing-calculate","routing-reconcile","routing-publish"]
    assert saved[-1][2]["revisions"]==[dict(courier_id=f["driver"],revision=1)]
    assert not errors,errors
    browser.close()
    print("PASS receipt UI: cancel, confirm, one poll, history, 2/3 requests, 10 RUB reserved, publish once, six sizes.")


if __name__=="__main__":
    launch(run)
