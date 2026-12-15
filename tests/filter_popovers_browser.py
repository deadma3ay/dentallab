"""Use the isolated --queue-time fixture for the two order registries."""
from isolated_browser_client import button, choose, expect, launch, session


def run(pw, peer, folder):
    _, visit, _, errors, browser = session(pw, peer)
    try:
        page = visit("email", "journal")
        for path in ("journal", "orders"):
            if path == "orders":
                page.goto(page.url.split("#")[0] + "#/orders")
            trigger = button(page, "Фильтры")
            popup = page.get_by_role("dialog", name="Фильтры", exact=True)
            apply = button(popup, "Применить")
            for width, height in [(1440, 900), (320, 740), (844, 390)]:
                page.set_viewport_size(dict(width=width, height=height))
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
        assert not errors, errors
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
