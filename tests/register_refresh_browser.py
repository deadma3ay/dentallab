"""Run with the --standard-office peer. Only its temporary laboratory is changed."""
from analytics_browser import Fixture
from isolated_browser_client import button, expect, launch, session


def run(pw, peer, folder):
    fixture, visit, _, errors, browser = session(pw, peer)
    try:
        assert fixture["standard"]
        owner = Fixture(peer, "email")
        page = visit("email", "clinics")
        base = page.url.split("#")[0] + "#/"
        directory = page.get_by_role("region", name="Реестр клиник")
        search = directory.get_by_role("searchbox")
        rows = directory.get_by_role("table").locator("tbody tr")
        expect(rows.first).to_be_visible()
        search.fill("Орион")
        expect(directory).to_contain_text("Найдено · 1")
        button(directory, "Фильтры").click()
        popup = page.get_by_role("dialog", name="Фильтры")
        popup.get_by_text("Без нарядов", exact=True).click()
        button(popup, "Применить").click()
        expect(directory.get_by_text("Клиники не найдены")).to_be_visible()
        owner.request("clinic", dict(name="Орион Тестовая"))
        owner.request("clinic", dict(name="Офис Тестовый"))
        page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
        expect(rows).to_have_count(1)
        expect(rows.first).to_contain_text("Орион Тестовая")
        expect(search).to_have_value("Орион")
        expect(directory).to_contain_text("Без нарядов")
        button(directory, "Сбросить фильтры").click()
        expect(rows).to_have_count(2)

        def unavailable(route):
            route.fulfill(status=503, json={"error":"Временно недоступно"})

        page.route("**/api.php?action=clinic-directory*", unavailable, times=1)
        page.evaluate("window.dispatchEvent(new Event('online'))")
        expect(directory).to_contain_text("Не удалось обновить список")
        expect(rows).to_have_count(2)
        page.evaluate("window.dispatchEvent(new Event('online'))")
        expect(directory).not_to_contain_text("Не удалось обновить список")
        expect(rows).to_have_count(2)
        expect(search).to_have_value("Орион")
        print("PASS automatic list update, search, active filters, offline recovery", flush=True)

        page.goto(base+"staff")
        accounts = page.get_by_role("region", name="Учётные записи")
        expect(button(accounts, "Столбцы")).to_be_visible()
        accounts.get_by_role("searchbox").fill("несуществующий")
        expect(accounts).to_contain_text("Ничего не найдено")
        accounts.get_by_role("searchbox").fill("")
        expect(accounts.get_by_role("table")).to_be_visible()
        page.goto(base+"messages")
        expect(page.get_by_role("searchbox",name="Найти переписку")).to_be_visible()
        expect(button(page,"Обновить")).to_have_count(0)
        expect(button(page,"Фильтры")).to_be_visible()
        assert not errors, errors
        print("PASS staff directory and order conversations", flush=True)
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
