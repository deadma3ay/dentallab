"""Ordinary register and private reply on the disposable --office-attention lab."""
from isolated_browser_client import button, check, expect, launch, session


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    def tab(page,name):
        return page.get_by_role("tab",name=name,exact=True)
    def link(page,name):
        return page.get_by_role("link",name=name,exact=True)
    def registry(page):
        return page.get_by_role("region",name="Реестр заказов")
    try:
        admin=visit("administrator","orders")
        print("UI",admin.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        expect(tab(admin,"В работе")).to_have_attribute("aria-selected","true")
        expect(registry(admin)).to_contain_text("Техник смены")
        expect(registry(admin)).not_to_contain_text(f["question"])
        expect(link(admin,"Ответить технику")).to_have_count(0)
        tab(admin,"Нужно действие").click()
        expect(link(admin,"Проверить заявку")).to_be_visible()
        expect(registry(admin)).not_to_contain_text("для примерки")
        link(admin,"Проверить заявку").click()
        expect(link(admin,"Назад")).to_have_attribute("href","#/orders?status=attention")
        link(admin,"Назад").click()
        expect(link(admin,"Проверить заявку")).to_be_visible()
        admin.context.close()
        print("PASS ordinary administrator sees intake only and returns to the same tab",flush=True)

        p=visit("email","orders")
        reply=link(p,"Ответить технику")
        expect(reply).to_be_visible()
        tab(p,"Сегодня").click()
        expect(registry(p)).to_contain_text("Срок сегодня")
        expect(registry(p)).not_to_contain_text("Новая заявка")
        check(p,registry(p),folder,"today","attention")
        tab(p,"Нужно действие").click()
        expect(link(p,"Проверить заявку")).to_be_visible()
        expect(reply).to_be_visible()
        check(p,registry(p),folder,"owner","attention")
        p.set_viewport_size(dict(width=320,height=700))
        tabs=p.get_by_role("tablist",name="Статус заказа")
        assert tabs.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
        expect(tab(p,"Нужно действие")).to_be_in_viewport()
        search=p.get_by_label("Поиск заказов",exact=True)
        search.fill("примерки")
        expect(registry(p)).to_contain_text("Найдено в этой вкладке · 1")
        expect(link(p,"Проверить заявку")).to_have_count(0)
        expect(reply).to_be_visible()
        path=p.evaluate("location.hash")
        reply.click()
        row=p.get_by_role("table",name="Производственные задания").locator("tbody tr").filter(has_text=f["question"])
        button(row,"Ответить технику").click()
        dialog=p.get_by_role("dialog")
        dialog.get_by_label("Ваш ответ",exact=True).fill("Используйте последний скан.")
        button(dialog,"Отправить ответ").click()
        expect(row).to_contain_text("Используйте последний скан.")
        expect(link(p,"Назад")).to_have_attribute("href",path)
        link(p,"Назад").click()
        expect(search).to_have_value("примерки")
        expect(registry(p)).to_contain_text("Найдено в этой вкладке · 0")
        expect(link(p,"Открыть наряд")).to_be_focused()
        expect(reply).to_have_count(0)
        button(p,"Искать во всех статусах").click()
        expect(tab(p,"Все")).to_have_attribute("aria-selected","true")
        expect(registry(p)).to_contain_text("для примерки")
        expect(reply).to_have_count(0)
        expect(search).to_have_value("примерки")
        assert not errors,errors
        print("PASS owner deadline and actions, 320px question, reply, return, same search across archive",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
