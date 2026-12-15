"""Edge through the isolated clinic API. No messengers or external traffic."""
import re
from isolated_browser_client import button, check, choose, expect, launch, session


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    def queue(user):
        p=visit(user,"logistics")
        p.get_by_role("button",name=re.compile("Ответы ботов")).click()
        d=p.get_by_role("dialog",name="Ответы ботов")
        expect(d.get_by_text("Ответ не подтверждён",exact=True)).to_be_visible()
        return p,d
    def select(d,state,value):
        article=d.get_by_role("article").filter(has_text=state)
        button(article,"Сверить с клиникой").click()
        done=button(article,"Завершить сверку")
        expect(done).to_be_disabled()
        choose(article.page,"Результат сверки",value)
        expect(done).to_be_disabled()
        article.get_by_role("checkbox").click()
        expect(done).to_be_enabled()
        return done
    try:
        doctor=visit("doctor","logistics")
        expect(doctor.get_by_role("row")).to_have_count(4)
        expect(doctor.get_by_role("navigation",name="Разделы логистики")).to_have_count(0)
        first_address=doctor.locator(".visit-list td[data-label=Адрес]").first.inner_text()
        button(doctor,"Мессенджеры").click()
        chat=doctor.get_by_role("dialog")
        expect(button(chat,"Отключить")).to_have_count(2)
        check(doctor,chat,folder,"doctor","pickup-reply")
        expect(doctor.get_by_role("button",name=re.compile("Ответы ботов"))).to_have_count(0)
        second=visit("other","logistics")
        expect(second.get_by_text("Заявок пока нет")).to_be_visible()
        assert first_address
        with second.expect_response(lambda response:"action=logistics&" in response.url and "q=" in response.url) as reply:
            second.get_by_role("searchbox",name="Поиск заявок").fill(first_address[:80])
        assert reply.value.json()==[]
        expect(second.get_by_text("Заявки не найдены")).to_be_visible()
        expect(second.locator(".visit-list tbody tr")).to_have_count(0)
        owner,stale=queue("email")
        office,panel=queue("administrator")
        old=select(stale,"Ответ не подтверждён","Клиника получила ответ")
        done=select(panel,"Ответ не подтверждён","Клиника получила ответ")
        check(office,panel,folder,"review","pickup-reply")
        office.set_viewport_size(dict(width=390,height=844))
        mark=panel.get_by_role("checkbox").bounding_box()
        assert mark["height"]==mark["width"],mark
        assert panel.get_by_role("checkbox").locator("..").bounding_box()["height"]>=44
        done.click()
        expect(panel.get_by_text("Сверка завершена.",exact=False)).to_be_visible()
        expect(panel.get_by_role("article")).to_have_count(1)
        old.click()
        expect(stale.get_by_role("alert").filter(has_text="Статус изменился")).to_be_visible()
        expect(stale.get_by_role("article")).to_have_count(1)
        office.set_viewport_size(dict(width=360,height=800))
        done=select(panel,"Не отправлен","Код сообщили отдельно")
        done.click()
        expect(panel.get_by_text("Все ответы сверены")).to_be_visible()
        panel.get_by_role("tab",name=re.compile("История")).click()
        expect(panel.get_by_role("article")).to_have_count(3)
        for text in ["Принят сервисом","Клиника уведомлена отдельно","Получение подтверждено"]:
            expect(panel.get_by_text(text,exact=True)).to_be_visible()
        check(office,panel,folder,"history","pickup-reply")
        office.reload()
        expect(office.get_by_role("row")).to_have_count(4)
        assert not errors,errors
        print("PASS doctor sees three visits and two linked channels, other doctor sees no visits, owner and admin concurrent review, stale decision rejected, receipt history and no duplicate, 6 viewport sizes")
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
