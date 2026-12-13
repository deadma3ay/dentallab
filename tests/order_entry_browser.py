"""The non-journal owner's form from Orders. Real saves only in --order-entry."""
import re
from fdi_entry_browser import check_rows
from isolated_browser_client import button, choose, expect, launch, session


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","orders/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)

    def capture(name,part,width):
        p.set_viewport_size(dict(width=width,height=768 if width>400 else 844))
        p.evaluate("()=>document.fonts.ready")
        if name.startswith("work-"):
            check_rows(p,grid)
            if width==1366:
                name_box=field("Конструкция").bounding_box()
                material=field("Материал").bounding_box()
                price_box=field("Цена за ед., ₽").bounding_box()
                assert name_box["width"]>2*material["width"]
                assert price_box["x"]==name_box["x"] and price_box["y"]>name_box["y"]
        else:
            # Radix measures the anchor again after the viewport changes.
            expect(part).to_be_in_viewport(ratio=0.99)
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),(name,width)
        assert part.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),(name,width)
        part.screenshot(path=folder/("Dental-entry-"+name+".png"),animations="disabled")

    def field(name):
        return p.get_by_label(name,exact=True)

    try:
        price=button(p,"Выбрать из прайса")
        expect(price).to_be_disabled()
        choose(p,"Клиника","Клиника «Орион»")
        field("Название заказа").fill("Тестовая работа")
        field("Срок").fill("2031-02-11")
        choose(p,"Что передаёт клиника","Слепок или модель")
        field("Номер работы в клинике").fill("K-142")
        row=p.get_by_role("region",name="Работа 1",exact=True)
        field("Конструкция").fill("Временная коронка")
        field("Количество").fill("2")
        field("Цена за ед., ₽").fill("1234,56")
        button(p,"Выбрать материал").click()
        materials=p.get_by_role("dialog",name="Материалы")
        expect(button(materials,"Керамика из прайса")).to_be_visible()
        expect(materials).not_to_contain_text("Скрытая проба")
        capture("materials",materials,1366)
        action=button(materials,"Ввести своё")
        expect(action).to_be_in_viewport(ratio=1)
        assert action.evaluate("""el=>el.getBoundingClientRect().bottom<=
            el.closest('[role="dialog"]').getBoundingClientRect().bottom""")
        button(materials,"Диоксид циркония").click()
        expect(field("Материал")).to_have_value("Диоксид циркония")
        button(p,"Выбрать оттенок").click()
        shades=p.get_by_role("dialog",name="Оттенки")
        capture("shades",shades,1366)
        button(shades,"A2").click()
        expect(field("Оттенок")).to_have_value("A2")
        grid=row.get_by_role("group",name="Зубная формула")
        expect(grid.locator('button svg')).to_have_count(32)
        assert grid.locator("button svg").evaluate_all("els=>els.every(el=>el.getBoundingClientRect().height>=16)")
        button(grid,"11").click()
        button(grid,"12").click()
        expect(field("Зубы FDI")).to_have_value("11 12")
        button(grid,"12").click()
        expect(field("Зубы FDI")).to_have_value("11")
        field("Зубы FDI").fill("11 11")
        expect(button(grid,"12")).to_be_disabled()
        button(p,"Создать заказ").click()
        assert not saved
        field("Зубы FDI").fill("11, 12")
        expect(button(grid,"12")).to_have_attribute("aria-pressed","true")
        for w in (1366,1024,768,390,320):
            capture("work-"+str(w),row,w)
        p.set_viewport_size(dict(width=1366,height=768))
        price.click()
        p.get_by_role("checkbox",name="Выбрать Коронка прессованная",exact=True).click()
        button(p,"Добавить в заказ · 1").click()
        second=p.get_by_role("region",name="Работа 2",exact=True)
        fixed=second.get_by_label("Материал",exact=True)
        expect(fixed).to_have_value("Керамика из прайса")
        expect(fixed).not_to_be_editable()
        button(second,"21").click()
        button(second,"22").click()
        expect(second.get_by_label("Количество",exact=True)).to_have_value("2")
        second.get_by_label("Оттенок",exact=True).fill("Spec-27")
        button(p,"Добавить работу вне прайса").click()
        button(p,"Удалить позицию 3").click()
        expect(row.get_by_label("Оттенок",exact=True)).to_have_value("A2")
        expect(second.get_by_label("Оттенок",exact=True)).to_have_value("Spec-27")
        button(p,"Создать заказ").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(p.locator("body")).to_contain_text("K-142")
        expect(p.locator("body")).to_contain_text("Диоксид циркония")
        expect(p.locator("body")).to_contain_text("Spec-27")
        expect(p.locator("body")).to_contain_text("8 469,12")
        assert len(saved)==1 and not errors,(len(saved),errors)
        print("PASS ordinary lab, 32 icons, 320–1366, manual and catalog, price material, A2, custom shade, physical, K-142, 8469.12")
        # Outside the journal there is no intake version. Two owner sessions
        # must nevertheless agree on the exact price revision under review.
        rival=visit("second",p.url.split("#/")[1])
        def edit(page,price,reason):
            button(page,"Скорректировать цены").click()
            dialog=page.get_by_role("dialog",name="Цены позиций")
            dialog.get_by_label(re.compile("^Временная коронка")).fill(price)
            dialog.get_by_label("Причина корректировки").fill(reason)
            return dialog
        first=edit(p,"1400","Первая стоимость")
        other=edit(rival,"1450,16","Уточнённая стоимость")
        button(first,"Сохранить цены").click()
        expect(first).to_have_count(0)
        expect(p.get_by_role("table",name="Позиции заказа")).to_contain_text(re.compile(r"2\s*800,00"))
        with rival.expect_response(lambda r:"action=order-price-override" in r.url) as reply:
            button(other,"Сохранить цены").click()
        assert reply.value.status==409
        compare=other.get_by_role("region",name="Сравнение цен")
        expect(compare).to_contain_text("Первая стоимость")
        expect(button(compare,"Перенести выбор в форму")).to_be_disabled()
        rival.set_viewport_size(dict(width=320,height=660))
        expect(compare).to_be_visible()
        assert other.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
        expect(other.get_by_role("checkbox")).to_have_count(0)
        compare.get_by_role("button",name=re.compile("^Моя цена")).click()
        button(compare,"Перенести выбор в форму").click()
        expect(other.get_by_label("Причина корректировки")).to_have_value("Уточнённая стоимость")
        button(other,"Сохранить цены").click()
        expect(other).to_have_count(0)
        p.reload()
        expect(p.locator("body")).to_contain_text("8 900,32")
        p.get_by_role("tab",name="История",exact=True).click()
        history=p.get_by_role("region",name="История цен")
        expect(history).to_contain_text("Первая стоимость")
        expect(history).to_contain_text("Уточнённая стоимость")
        assert not errors,errors
        print("OR13 OK. Ordinary lab, 320px, reviewed and saved 1450.16 after 1400.00, total 8900.32, both reasons kept.")
    finally:
        if errors:
            print(errors)
        browser.close()


if __name__=="__main__":
    launch(run)
