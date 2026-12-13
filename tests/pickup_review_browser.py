"""Confirm a clinic pickup in the browser against the disposable CGI peer."""
from isolated_browser_client import button, check, choose, expect, launch, session


def run(pw,peer,folder):
    _,visit,_,errors,browser=session(pw,peer)
    def fill(p):
        choose(p,"Филиал","Боковой · Тестовая 2")
        expect(p.get_by_label("Контакт на точке")).to_have_value("Стойка")
        expect(p.get_by_label("Время с",exact=True)).to_have_value("10:00")
        expect(p.get_by_label("Время до",exact=True)).to_have_value("12:00")
        p.get_by_label("Дата визита",exact=True).fill("2038-01-13")
        p.get_by_label("Количество отправлений").fill("2")
        p.get_by_label("Состав отправления 1",exact=True).fill("Слепок")
        p.get_by_label("Состав отправления 2",exact=True).fill("Модель")
        p.get_by_label("Комментарий для курьера").fill("Вход со двора")
        button(p,"Проверить заявку").click()
        d=p.get_by_role("dialog",name="Проверьте забор")
        expect(d.get_by_text("Белая линия · Боковой",exact=True)).to_be_visible()
        expect(d.get_by_text("Модель",exact=True)).to_be_visible()
        expect(button(d,"Подтвердить забор")).to_be_disabled()
        return d
    try:
        p=visit("doctor","logistics/new")
        posts=[]
        def record(req):
            if "action=logistics-new" in req.url and req.method=="POST":
                posts.append((req.headers["x-request-id"],req.post_data))
        p.on("request",record)
        d=fill(p)
        d.get_by_role("checkbox").click()
        button(d,"Исправить").click()
        expect(p.get_by_label("Состав отправления 1",exact=True)).to_have_value("Слепок")
        p.locator('[name=window_from]').fill("10:30")
        button(p,"Проверить заявку").click()
        expect(button(d,"Подтвердить забор")).to_be_disabled()
        expect(d.get_by_text("Все места будут готовы к 10:30")).to_be_visible()
        d.get_by_role("checkbox").click()
        check(p,d,folder,"doctor","pickup-review")
        assert not posts
        # The request reaches the test server, but the client loses the reply.
        p.evaluate("""() => {
            const send=window.fetch
            let once=true
            window.fetch=async (...args)=>{
                const response=await send(...args)
                if(once && String(args[0]).includes('action=logistics-new') && response.ok) {
                    once=false
                    throw new TypeError('Lost response')
                }
                return response
            }
        }""")
        button(d,"Подтвердить забор").click()
        expect(button(d,"Повторить подтверждение")).to_be_visible()
        expect(button(d,"Исправить")).to_have_count(0)
        check(p,d,folder,"retry","pickup-review")
        button(d,"Повторить подтверждение").click()
        expect(p.get_by_text("Подтверждена готовность всех мест к забору с 10:30 13.01.2038.")).to_be_visible()
        assert len(posts)==2 and posts[0]==posts[1] and posts[0][0]
        office=visit("administrator","logistics/new")
        choose(office,"Клиника","Белая линия")
        summary=fill(office)
        check(office,summary,folder,"admin","pickup-review")
        summary.get_by_role("checkbox").click()
        button(summary,"Подтвердить забор").click()
        expect(office.get_by_text("Подтверждена готовность всех мест к забору с 10:00 13.01.2038.")).to_be_visible()
        single=visit("administrator","logistics/new")
        single.set_viewport_size(dict(width=360,height=800))
        choose(single,"Клиника","Один филиал")
        expect(single.get_by_label("Контакт на точке")).to_have_value("Стойка 3")
        expect(single.locator('[name=address]')).to_have_value("Тестовая 3")
        single.get_by_label("Дата визита",exact=True).fill("2038-01-14")
        single.get_by_label("Количество отправлений").fill("20")
        single.get_by_label("Состав отправления 20",exact=True).fill("А"*240)
        single.get_by_label("Комментарий для курьера").fill("Б"*500)
        button(single,"Проверить заявку").click()
        panel=single.get_by_role("dialog",name="Проверьте забор")
        expect(panel.get_by_text("Место 20",exact=True)).to_be_visible()
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
        panel.get_by_role("checkbox").click()
        expect(button(panel,"Подтвердить забор")).to_be_enabled()
        button(panel,"Исправить").click()
        expect(single.get_by_label("Количество отправлений")).to_have_value("20")
        print("PASS single branch automatically selected and 20 places with maximum text on phone")
        expect(visit("administrator","logistics").get_by_role("row")).to_have_count(6)
        expect(visit("doctor","logistics").get_by_role("row")).to_have_count(5)
        expect(visit("other","logistics").get_by_text("Заявок пока нет")).to_be_visible()
        assert not errors,errors
        print("PASS portal doctor and administrator, corrected window, readiness, no early post, lost reply, same key, one visit, six viewport sizes")
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
