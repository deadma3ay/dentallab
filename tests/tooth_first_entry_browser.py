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
        expect(p.get_by_label("Комментарий к наряду")).to_be_visible()
        p.get_by_label("Комментарий к наряду").fill("Тестовый комментарий для техника")

        def pick_work(title):
            search = p.get_by_label("Работа из прайса", exact=True)
            expect(search).to_have_count(1)
            expect(button(p, "Выбрать из прайса")).to_have_count(0)
            expect(button(p, "Работа вне прайса")).to_be_visible()
            search.click()
            search.fill(title)
            p.get_by_role("option", name=re.compile(re.escape(title))).click()

        def change_shade(tooth, index, shade):
            row = p.get_by_role("region", name=f"Работа {index}", exact=True)
            expect(row.get_by_label("Зубы FDI", exact=True)).to_have_value(str(tooth))
            shade_field = row.get_by_label("Оттенок", exact=True)
            shade_field.click()
            shade_field.fill(shade)
            p.get_by_role("option", name=shade, exact=True).click()
            return row

        expect(button(p,"Мультивыбор").locator("svg")).to_be_visible()
        for label in ("Мультивыбор","Работа без номера","Работа вне прайса"):
            expect(button(p,label)).to_have_attribute("data-variant","outline")
        button(p,"Работа без номера").click()
        expect(p.get_by_role("heading",name="Работы без номера")).to_be_visible()
        button(grid,"12").click()
        button(grid,"13").click(modifiers=["Control"])
        button(p,"Работа вне прайса").click()
        custom=p.get_by_role("region",name="Работа 1",exact=True)
        expect(custom.get_by_label("Зубы FDI",exact=True)).to_have_value("12 13")
        table=p.get_by_role("table",name="Позиции наряда")
        remove=button(table,"Удалить позицию 1")
        expect(remove).to_have_count(1)
        button(table,"Настроить по зубам").click()
        expect(p.locator("[data-order-work]")).to_have_count(2)
        expect(p.get_by_role("region",name="Работа 1",exact=True).get_by_label("Зубы FDI",exact=True)).to_have_value("12")
        button(grid,"13").click()
        expect(p.get_by_role("region",name="Работа 2",exact=True).get_by_label("Зубы FDI",exact=True)).to_have_value("13")
        button(table,"Удалить позицию 2").click()
        remove.click()
        button(p,"Мультивыбор").click()
        button(grid, "11").click()
        button(grid, "11").click()
        expect(button(grid, "11")).to_have_attribute("aria-pressed","false")
        button(grid, "11").click()
        button(grid, "21").click(modifiers=["Control"])
        button(grid, "22").click(modifiers=["Shift"])
        button(grid, "22").click(modifiers=["Shift"])
        expect(p.get_by_role("heading",name="Выбрано зубов 2 · 11, 21")).to_be_visible()
        pick_work("Коронка прессованная")
        expect(p.locator("[data-order-work]")).to_have_count(1)
        first=change_shade("11 21",1,"A2")
        table=p.get_by_role("table",name="Позиции наряда")
        expect(table.get_by_text("11, 21",exact=True)).to_be_visible()
        pick_work("Коронка прессованная")
        expect(p.get_by_text("Эта работа уже есть на зубах",exact=False)).to_be_visible()
        expect(p.locator("[data-order-work]")).to_have_count(1)
        button(grid,"14").click(modifiers=["Control"])
        expect(p.get_by_role("heading",name="Выбрано зубов 1 · 14")).to_be_visible()
        button(grid,"15").click(modifiers=["Control"])
        button(grid,"16").click(modifiers=["Shift"])
        expect(p.get_by_role("heading",name="Выбрано зубов 3 · 14, 15, 16")).to_be_visible()
        pick_work("Мост для проверки")
        expect(p.locator("[data-order-work]")).to_have_count(2)
        bridge=change_shade("14 15 16",2,"A3")
        expect(first.get_by_label("Оттенок",exact=True)).to_be_hidden()
        button(grid,"21").click()
        expect(first.get_by_label("Оттенок",exact=True)).to_be_visible()
        expect(bridge.get_by_label("Оттенок",exact=True)).to_be_hidden()
        button(grid,"15").click()
        expect(bridge.get_by_label("Оттенок",exact=True)).to_be_visible()
        expect(first.get_by_label("Оттенок",exact=True)).to_be_hidden()
        button(p,"Выбрать звенья на схеме").click()
        button(grid,"17").click()
        button(grid,"17").click()
        button(p,"Закончить выбор звеньев").click()
        expect(bridge.get_by_label("Звеньев в мосте",exact=True)).to_have_value("3")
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
            ("11","A2",1),("21","A2",1),("14 15 16","A3",3),
        }
        expect(p.get_by_role("heading",name=re.compile("Наряд №"))).to_be_visible()
        p.evaluate("value=>location.hash=value", "#/orders/"+card["id"]+"?mode=edit")
        expect(p.get_by_role("heading",name=re.compile("Редактировать наряд №"))).to_be_visible()
        expect(p.get_by_role("dialog")).to_have_count(0)
        edit_table=p.get_by_role("table",name="Позиции наряда")
        expect(edit_table.get_by_text("11, 21",exact=True)).to_be_visible()
        grid=p.get_by_role("group",name="Зубная формула",exact=True)
        button(grid,"21").click()
        expect(p.get_by_role("region",name="Работа 1",exact=True)).to_be_visible()
        p.context.unroute_all(behavior="wait")
        assert card["comment"]=="Тестовый комментарий для техника"
        assert not errors, errors
        print("PASS modifier selection, single grouped row, duplicate protection, shared bridge and persisted order", flush=True)
    except Exception:
        p.screenshot(path=folder/"Dental-tooth-first-error.png", animations="disabled")
        raise
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
