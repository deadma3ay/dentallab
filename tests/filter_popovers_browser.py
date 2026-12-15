"""Use the isolated --queue-time fixture for the two order registries."""
from isolated_browser_client import button, choose, expect, launch, session


def run(pw, peer, folder):
    _, visit, _, errors, browser = session(pw, peer)
    try:
        page = visit("email", "journal")
        for path in ("journal", "orders"):
            if path == "orders":
                page.goto(page.url.split("#")[0] + "#/orders")
            expect(page.get_by_role("link",name="Сводка",exact=True)).to_have_count(0)
            create=page.get_by_role("link",name="Новый наряд",exact=True)
            expect(create).to_have_count(1)
            expect(page.locator(".page-heading").get_by_role("link",name="Новый наряд")).to_have_count(0)
            trigger = button(page, "Фильтры")
            popup = page.get_by_role("dialog", name="Фильтры", exact=True)
            apply = button(popup, "Применить")
            for width, height in [(1440, 900), (320, 740), (844, 390)]:
                page.set_viewport_size(dict(width=width, height=height))
                expect(create).to_be_visible()
                assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),(path,width)
                if width==1440:
                    expect(button(page,"Столбцы")).to_be_visible()
                    col=button(page,"Столбцы").bounding_box()
                    new=create.bounding_box()
                    assert 0<new["x"]-col["x"]-col["width"]<=13 and abs(new["y"]-col["y"])<1 and new["height"]==col["height"],(path,col,new)
                page.screenshot(path=folder/f"Dental-{path}-toolbar-{width}.png",animations="disabled")
                trigger.click()
                expect(popup).to_have_attribute("data-slot", "popover-content")
                expect(popup.get_by_role("combobox", name="Исполнитель")).to_be_visible()
                expect(apply).to_be_in_viewport()
                assert popup.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
                expect(page.locator('[data-slot="sheet-overlay"]')).to_have_count(0)
                page.screenshot(path=folder/f"Dental-{path}-filter-{width}.png", animations="disabled")
                popup.get_by_text("Выполняется", exact=True).click()
                page.keyboard.press("Escape")
                expect(popup).to_be_hidden()
                expect(trigger).to_be_focused()
            page.set_viewport_size(dict(width=1366, height=768))
            trigger.click()
            current = popup.get_by_text("Выполняется", exact=True)
            expect(current).to_have_attribute("data-state", "off")
            choose(page, "Исполнитель", "Техник смены (1)")
            expect(popup).to_be_visible()
            current.click()
            apply.click()
            expect(popup).to_be_hidden()
            expect(page.get_by_text("Техник смены · Выполняется")).to_be_visible()
            print("PASS filter popover", path, flush=True)
        expect(button(page,"Исполнители")).to_have_count(0)
        page.goto(page.url.split("#")[0]+"#/dashboard")
        expect(page).to_have_url(page.url.split("#")[0]+"#/")
        expect(button(page,"Фильтры")).to_be_visible()
        page.goto(page.url.split("#")[0]+"#/production")
        expect(page.get_by_role("table", name="Производственные задания")).to_be_visible()
        switch=button(page,"Загрузка техников")
        url=page.url
        switch.click()
        expect(switch).to_have_attribute("aria-pressed","true")
        assert page.url==url
        load=page.get_by_role("region", name="Загрузка техников")
        queue=page.get_by_role("table", name="Производственные задания")
        tech=button(load,"Показать задания · Техник смены")
        expect(tech).to_be_visible()
        expect(load.locator('[data-label="Сейчас"] a').first).to_be_visible()
        expect(load.get_by_role("table")).to_be_visible()
        expect(load.locator("thead th")).to_have_text(["Техник","Нарядов","Заданий","Назначено","В работе","На паузе","Осталось по плану","Сейчас","Ближайший срок"])
        expect(load).to_contain_text("Нет открытых заданий")
        expect(queue).to_have_count(0)
        for width in (1440,1024,768,390,320):
            page.set_viewport_size(dict(width=width,height=850))
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            assert load.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
            if width in (1440,390):
                page.screenshot(path=folder/f"Dental-crew-{width}.png",animations="disabled")
        url=page.url
        with page.expect_response(lambda r: "production-queue" in r.url and "worker=" in r.url) as received:
            tech.locator("xpath=ancestor::tr").locator('[data-label="Заданий"]').click()
        assert received.value.ok
        expect(load).to_have_count(0)
        expect(button(page,"Задания")).to_have_attribute("aria-pressed","true")
        expect(queue).to_contain_text("Техник смены")
        expect(page.get_by_role("dialog")).to_have_count(0)
        assert page.url==url
        choose(page,"Исполнитель","Все")
        switch.click()
        expect(tech).to_have_attribute("aria-pressed","false")
        search=load.get_by_role("searchbox")
        search.fill("несуществующий")
        expect(load).to_contain_text("Исполнитель не найден")
        search.fill("смены")
        expect(tech).to_be_visible()
        button(page,"Задания").click()
        expect(queue).to_be_visible()
        assert not errors, errors
        print("PASS inline workload and production filter",flush=True)
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
