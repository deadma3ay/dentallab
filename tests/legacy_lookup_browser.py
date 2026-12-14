"""Verify that two transferred orders can be identified without opening them."""
from isolated_browser_client import expect, launch, session


def run(pw, peer, folder):
    f, visit, _, errors, browser = session(pw, peer)
    try:
        for path, label in (("journal", "Найти наряд"), ("orders", "Поиск заказов")):
            p = visit("administrator", path)
            print("UI", p.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
            box = p.get_by_role("searchbox",name=label,exact=True)
            box.fill("0018")
            for width in (1366,390,320):
                p.set_viewport_size(dict(width=width,height=864))
                labels = p.locator("[data-previous-order]:visible")
                expect(labels).to_have_count(2)
                for code, year, clinic, key in (("DL-018","2025","Белая линия","first"),
                                                ("DL-042","2024","Клиника «Север»","second")):
                    old = labels.filter(has_text=code)
                    expect(old).to_have_text(f"Прежний № 0018 · {year} г. · {code}")
                    row = old.locator("xpath=ancestor::*[self::tr or self::li][1]")
                    expect(row).to_contain_text(clinic)
                    assert row.inner_text().count("0018")==1
                    expect(row.locator('a[href*="'+f[key]+'"]').first).to_be_visible()
                    assert old.evaluate("e=>e.scrollWidth<=e.clientWidth+1 && e.getBoundingClientRect().right<=innerWidth+1")
                assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
                if width!=320:
                    p.screenshot(path=folder/f"Dental-previous-{path}-{width}.png",animations="disabled")
            box.fill("dl-042")
            expect(labels).to_have_count(1)
            expect(labels).to_contain_text("2024")
            box.fill("прежний № 0018")
            expect(labels).to_have_count(2)
            box.fill("№ 1")
            expect(labels).to_have_count(1)
            expect(labels).to_contain_text("2025")
            print("PASS",path,"two clinics, original years, old number, case, exact new number, 320–1366",flush=True)
            p.close()
        assert not errors,errors
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
