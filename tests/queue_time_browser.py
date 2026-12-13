"""Production queue on the isolated API with a real, elapsed synthetic timer."""
from isolated_browser_client import button, check, choose, expect, launch, session


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        path="production?order="+f["order"]
        edit="Оценить время"
        def entry(p,minutes,reason):
            button(p,edit).click()
            panel=p.get_by_role("dialog")
            panel.get_by_label("Осталось активной работы, мин").fill(str(minutes))
            panel.get_by_label("Причина уточнения").fill(reason)
            return panel
        owner=visit("email",path)
        journal=visit("email","journal")
        registry=journal.get_by_role("region",name="Журнал нарядов")
        button(registry,"Фильтры").click()
        drawer=journal.get_by_role("dialog")
        choose(journal,"Исполнитель","Техник смены (1)")
        drawer.get_by_text("Выполняется",exact=True).click()
        button(drawer,"Применить").click()
        active=registry.get_by_text("Техник смены · Выполняется",exact=True)
        expect(active).to_be_visible()
        expect(registry.get_by_role("table",name="Наряды")).to_contain_text("Работает")
        journal.reload()
        expect(active).to_be_visible()
        journal.screenshot(path=folder/"Dental-journal-active.png",animations="disabled")
        for width in (1024,768,390,320):
            journal.set_viewport_size(dict(width=width,height=740))
            expect(button(registry,"Фильтры")).to_be_visible()
            assert journal.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
        button(registry,"Сбросить").click()
        expect(active).not_to_be_visible()
        journal.context.close()
        print("PASS journal with active worker, restore, reset, 320 through 1440")
        choose(owner,"Состояние","Без исполнителя")
        expect(owner.get_by_text("Нет подходящих открытых заданий")).to_be_visible()
        technician=visit("technician",path)
        empty=visit("other",path)
        expect(empty.get_by_text("Нет подходящих открытых заданий")).to_be_visible()
        expect(button(empty,edit)).to_have_count(0)
        empty.context.close()
        choose(owner,"Состояние","Уточнить время")
        expect(owner.get_by_text("Сверх нормы",exact=False)).to_be_visible()
        stale=entry(owner,20,"Предварительно")
        panel=entry(technician,10,"Повторная обработка края")
        check(technician,panel,folder,"edit","queue-time")
        technician.set_viewport_size(dict(width=390,height=844))
        button(panel,"Сохранить оценку").click()
        expect(panel).not_to_be_visible()
        expect(technician.get_by_text("По оценке ещё 10 мин")).to_be_visible()
        check(technician,technician.get_by_role("table",name="Производственные задания"),folder,"tech","queue-time")
        button(stale,"Сохранить оценку").click()
        expect(owner.get_by_text("Нет подходящих открытых заданий")).to_be_visible()
        expect(owner.get_by_role("alert").filter(has_text="Оценка не сохранена")).to_be_visible()
        choose(owner,"Состояние","Все открытые")
        expect(owner.get_by_text("По оценке ещё 10 мин")).to_be_visible()
        owner.reload()
        updated=entry(owner,15,"Проверка прилегания")
        expect(updated.get_by_text("Повторная обработка края")).to_be_visible()
        button(updated,"Сохранить оценку").click()
        expect(updated).not_to_be_visible()
        expect(owner.get_by_role("alert").filter(has_text="Оценка не сохранена")).to_have_count(0)
        expect(owner.get_by_text("По оценке ещё 15 мин")).to_be_visible()
        technician.reload()
        expect(technician.get_by_text("По оценке ещё 15 мин")).to_be_visible()
        card=visit("email","orders/"+f["order"]+"?tab=work")
        history=card.get_by_text("Оценки времени · 2",exact=True)
        history.click()
        expect(card.get_by_text("Проверка прилегания",exact=True)).to_be_visible()
        expect(card.get_by_text("Повторная обработка края",exact=True)).to_be_visible()
        card.locator("details").filter(has_text="Оценки времени").screenshot(path=str(folder/"Dental-queue-time-history.png"))
        assert not errors,errors
        print("PASS queue, expired time filter, technician and owner, isolated colleague, stale form, 10 then 15 min, reload and card history, 6 viewport sizes")
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
