import re

from isolated_browser_client import button, check, choose, expect, launch, session


def run(pw, peer, folder):
    f, visit, saved, errors, browser = session(pw, peer)
    try:
        settings = visit("email", "settings/calendar")
        expect(settings.get_by_role("heading",name="Календарь производства")).to_be_visible()
        expect(settings.get_by_text("Прогноз срока в новом наряде",exact=True)).to_be_visible()
        p = visit("administrator", "orders/new")
        print("UI", p.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Смирнова")
        p.get_by_label("Работа из прайса",exact=True).fill("ZR-CROWN")
        p.get_by_role("option",name=re.compile("ZR-CROWN")).click()
        button(p,"11").click()
        panel = p.get_by_role("region",name="Прогноз срока")
        expect(panel).to_have_count(0)
        button(p,"Рассчитать срок изготовления").click()
        expect(p.get_by_text("Выберите единицу расчёта в каждой работе.")).to_be_visible()
        choose(p,"Единица расчёта","Отдельные изделия")
        expect(panel).to_contain_text("Готовность в лаборатории")
        due = p.locator('input[name="due_on"]')
        expect(due).to_have_value("")
        check(p,panel,folder,"ready","office-forecast")
        panel.get_by_role("button",name=re.compile("Выбрать срок")).click()
        expect(due).to_have_value(f["due"])
        button(p,"Удалить позицию 1").click()
        p.get_by_label("Работа из прайса",exact=True).fill("WAIT-WORK")
        p.get_by_role("option",name=re.compile("WAIT-WORK")).click()
        button(p,"12").click()
        button(p,"Рассчитать срок изготовления").click()
        expect(panel).to_contain_text("По подтверждённым поставкам материала должно хватить к "+f["supply"])
        expect(panel.get_by_role("button",name=re.compile("Выбрать срок"))).to_have_count(0)
        expect(due).to_have_value(f["due"])
        check(p,panel,folder,"supply","office-forecast")
        assert not errors and not saved
        print("PASS ordinary owner calendar, admin forecast, six sizes and explicit date choice",flush=True)
        print("PASS confirmed supplier date, no selectable readiness date until receipt",flush=True)
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
