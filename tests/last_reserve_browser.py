"""Verify the second worker's open form after the other user consumes a lot."""
import json
import os
from isolated_browser_client import button, expect, launch, read_peer, session


def run(pw, peer, folder):
    f, visit, _, errors, browser = session(pw, peer)
    prefix = os.getenv("DENTAL_REVIEW", "reserve")
    try:
        page = visit("waiting", "production?order=" + f["waiting"]["order_id"])
        print("UI", page.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
        amount = page.get_by_label("Фактический расход, г", exact=True)
        finish = button(page, "Готово")
        form = page.locator("form").filter(has=amount.first)

        def capture(step):
            page.evaluate("document.fonts.ready")
            for width in [1440, 768, 390, 320]:
                page.set_viewport_size(dict(width=width, height=890))
                page.evaluate("()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))")
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth+1"), (step, width)
                if width in (1440, 390):
                    page.screenshot(path=folder/f"{prefix}-{step}-{width}.png", full_page=True, animations="disabled")
            page.set_viewport_size(dict(width=390, height=844))

        def advance(action):
            print(json.dumps({"simulation": action}), file=peer.stdin, flush=True)
            assert read_peer(peer)["ok"]

        def choose(index, label):
            page.get_by_label("Партия " + str(index), exact=True).click()
            page.get_by_role("option").filter(has_text=label).click()

        expect(amount).to_be_visible()
        capture("waiting")
        expect(amount).to_have_value("")
        expect(finish).to_be_disabled()
        expect(button(page,"Запросить сверх 2,5 г")).to_be_visible()
        button(page,"Запросить сверх 2,5 г").click()
        dialog=page.get_by_role("dialog",name="Запросить дополнительный материал")
        expect(dialog).to_contain_text("Уже ждём 0,5 г. Укажите только дополнительное количество.")
        page.keyboard.press("Escape")
        expect(dialog).to_be_hidden()
        expect(form.get_by_text("Повторять запрос не нужно.", exact=False)).to_be_visible()
        choose(1, "KA-1")
        amount.fill("1,75")
        measured = form.get_by_role("checkbox", name="Расход измерен · Керамика")
        measured.check()
        expect(finish).to_be_enabled()
        advance("consume")
        # The regular queue poll keeps the mounted consumption form and its entered quantity.
        with page.expect_response(lambda r: "action=production-queue" in r.url, timeout=32000):
            pass
        expect(page.get_by_text("KA-2", exact=False).first).to_be_visible()
        expect(amount).to_have_value("1,75")
        expect(finish).to_be_disabled()
        expect(measured).not_to_be_checked()
        capture("changed")
        expect(form.get_by_text("Выбранная партия больше недоступна.", exact=False)).to_be_visible()
        button(form, "Выбрать KA-2").click()
        expect(measured).not_to_be_checked()
        expect(amount).to_have_value("1,75")
        expect(finish).to_be_enabled()
        amount.fill("2,5")
        expect(finish).to_be_disabled()
        expect(form.get_by_text("В резерве 2 г из 2,5 г", exact=False)).to_be_visible()
        expect(form.get_by_text("Повторять запрос не нужно.", exact=False)).to_be_visible()
        advance("deliver")
        expect(form.get_by_text("Керамика · резерв 2,5 г", exact=True)).to_be_visible(timeout=32000)
        expect(form.get_by_text("Повторять запрос не нужно.", exact=False)).to_have_count(0)
        expect(button(page, "Запросить материал")).to_be_visible()
        expect(amount).to_have_value("2,5")
        expect(finish).to_be_disabled()
        amount.fill("2")
        button(page,"Ещё партия").click()
        expect(amount.nth(1)).to_have_value("0,5")
        choose(2,"KA-3")
        button(page,"Указать время вручную").click()
        page.get_by_label("Фактическое время, мин",exact=True).fill("10")
        expect(finish).to_be_enabled()
        capture("received")
        with page.expect_response(lambda r: "action=production-finish" in r.url) as finished:
            finish.click()
        assert finished.value.ok
        expect(page.get_by_text("Нет подходящих открытых заданий", exact=True)).to_be_visible()
        expect(finish).to_have_count(0)
        page.goto("about:blank")
        page.context.unroute_all(behavior="wait")
        advance("check")
        assert not errors,errors
        print("PASS T06 visible shortage, explicit lot switch, preserved input, automatic update and split consumption", flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
