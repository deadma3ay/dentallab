"""Ordinary Dental front desk, using the disposable --order-entry fixture."""
import re
import uuid

from analytics_browser import Fixture
from isolated_browser_client import button, choose, expect, launch, session


def run(pw, peer, folder):
    _, visit, _, errors, browser = session(pw, peer)
    owner = Fixture(peer, "email")
    owner.request("catalog-item", dict(name="Мост для проверки", sku="BR-"+uuid.uuid4().hex[:6], unit="зв.",
        price="2000", material="Цирконий", journal_kind="bridge"))
    p = visit("email", "orders/new")
    try:
        grid = p.get_by_role("group", name="Зубная формула", exact=True)
        expect(grid).to_be_visible()
        expect(grid.get_by_role("button")).to_have_count(32)
        expect(p.get_by_label("Работа из прайса", exact=True)).to_have_count(0)
        choose(p, "Клиника", "Клиника «Орион»")
        p.get_by_label("Срок", exact=True).fill("12022031")
        actions = p.locator("[data-order-work-actions]")
        expect(actions.get_by_role("button", name="Работа без номера зуба", include_hidden=True)).to_be_hidden()
        actions.locator("summary").click()
        expect(button(actions, "Работа без номера зуба")).to_be_visible()
        expect(button(actions, "Вставить задание врача")).to_be_visible()
        expect(button(actions, "Добавить работу вне прайса")).to_be_enabled()
        actions.locator("summary").click()

        def add(tooth, title, index, shade):
            button(grid, str(tooth)).click()
            search = p.get_by_label("Работа из прайса", exact=True)
            expect(search).to_have_count(1)
            expect(button(p, "Выбрать из прайса")).to_have_count(0)
            expect(button(p, "Добавить работу вне прайса")).to_have_count(0)
            search.click()
            search.fill(title)
            p.get_by_role("option", name=re.compile(re.escape(title))).click()
            row = p.get_by_role("region", name=f"Работа {index}", exact=True)
            expect(row.get_by_label("Зубы FDI", exact=True)).to_have_value(str(tooth))
            shade_field = row.get_by_label("Оттенок", exact=True)
            shade_field.click()
            shade_field.fill(shade)
            p.get_by_role("option", name=shade, exact=True).click()
            return row

        first = add(11, "Коронка прессованная", 1, "A2")
        second = add(21, "Коронка прессованная", 2, "B2")
        expect(first.get_by_label("Оттенок", exact=True)).to_be_hidden()
        expect(button(grid, "11")).to_have_attribute("data-assigned", "true")
        button(grid, "11").click()
        expect(first.get_by_label("Оттенок", exact=True)).to_have_value("A2")
        expect(second.get_by_label("Оттенок", exact=True)).to_be_hidden()

        bridge = add(14, "Мост для проверки", 3, "A3")
        button(p, "Выбрать звенья на схеме").click()
        button(grid, "15").click()
        button(grid, "16").click()
        button(p, "Готово").click()
        expect(bridge.get_by_label("Зубы FDI", exact=True)).to_have_value("14 15 16")
        expect(bridge.get_by_label("Звеньев в мосте", exact=True)).to_have_value("3")
        p.set_viewport_size(dict(width=320, height=800))
        assert grid.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
        p.set_viewport_size(dict(width=1440, height=900))
        grid.scroll_into_view_if_needed()
        p.screenshot(path=folder/"Dental-tooth-first.png", animations="disabled")
        submit = button(p, "Сохранить заявку")
        expect(submit).to_be_enabled()
        with p.expect_response(lambda r:"action=new-order" in r.url) as reply:
            submit.click()
        assert reply.value.ok, reply.value.text()
        card = owner.request("order", id=reply.value.json()["id"])
        assert {(item["teeth"], item["shade"], int(item["quantity"])) for item in card["items"]} == {
            ("11","A2",1),("21","B2",1),("14 15 16","A3",3),
        }
        assert not errors, errors
        print("PASS tooth first, separate work parameters, shared bridge, mobile and persisted order", flush=True)
    except Exception:
        p.screenshot(path=folder/"Dental-tooth-first-error.png", animations="disabled")
        raise
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
