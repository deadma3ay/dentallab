"""Verify ordinary and journal lookup on the disposable browser peer."""
import re
import sys
from isolated_browser_client import button,expect,launch,session


def run(pw,peer,folder):
    _,visit,_,errors,browser=session(pw,peer)
    journal="--journal-lookup" in " ".join(sys.argv)
    try:
        p=visit("administrator","journal" if journal else "orders")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        p.set_default_timeout(30000)
        p.set_viewport_size(dict(width=1366,height=768))
        box=p.get_by_role("searchbox",name="Найти наряд" if journal else "Поиск заказов",exact=True)
        controls=p.get_by_role("group",name="Где искать номер")
        box.fill("11")
        expect(controls).to_be_visible()
        if journal:
            expect(p.get_by_text("Найдено 24",exact=True)).to_be_visible()
            button(controls,"Зуб 11").click()
            expect(p.get_by_text("Найдено 23",exact=True)).to_be_visible()
            button(controls,"Наряд № 11").click()
            expect(p.get_by_text("Найдено 1",exact=True)).to_be_visible()
            expect(p.locator("body")).to_contain_text("31")
            p.screenshot(path=folder/"Dental-lookup-journal.png",animations="disabled")
            button(controls,"Везде").click()
            expect(p.get_by_text("Найдено 24",exact=True)).to_be_visible()
            assert not errors,errors
            print("PASS quick journal distinguishes order 11 from tooth 11",flush=True)
            return
        panel=p.get_by_role("region",name="Реестр заказов")
        rows=panel.locator("tbody tr")
        def count(n):
            expect(panel).to_contain_text(re.compile(r"Найдено в этой вкладке · "+str(n)+r"(?!\d)"))
        def verify_order(row,number,title):
            link=row.locator("[data-order-link]")
            label=f"№ {number} · {title} · Цифровой"
            expect(link).to_have_text(f"№ {number}")
            expect(link).to_have_accessible_name(label)
            expect(link).to_have_attribute("title",label)
        def assert_tooth_list():
            expect(panel.locator('[data-order-link][aria-label*="Проверка 11"]')).to_have_count(0)
            expect(rows.locator("[data-order-work] > span:last-child")).to_have_text(
                [re.compile(r"^11 · B1(?: · ещё 2)?$") for _ in range(rows.count())])
        count(24)
        verify_order(rows.first,11,"Проверка 11")
        button(controls,"Наряд № 11").click()
        count(1)
        expect(rows).to_have_count(1)
        verify_order(rows,11,"Проверка 11")
        expect(rows.locator("[data-order-work] > span")).to_have_text(["Коронка временная","31 · B1"])
        p.screenshot(path=folder/"Dental-lookup-number.png",animations="disabled")
        button(controls,"Зуб 11").click()
        count(23)
        expect(rows).to_have_count(20)
        assert_tooth_list()
        print("PASS one exact number, 23 tooth records and no date-only result",flush=True)
        def visit_and_return(row):
            link=row.locator("[data-order-link]")
            link.evaluate("e=>e.scrollIntoView({block:'center'})")
            y=link.bounding_box()["y"]
            path=p.evaluate("location.hash")
            link.click()
            p.get_by_role("link",name="Назад",exact=True).click()
            expect(link).to_be_focused()
            expect(link).to_be_in_viewport()
            assert p.evaluate("location.hash")==path
            assert abs(link.bounding_box()["y"]-y)<10,(y,link.bounding_box())
        visit_and_return(rows.nth(12))
        button(panel,"Следующая страница").click()
        expect(rows).to_have_count(3)
        assert_tooth_list()
        item=rows.filter(has=p.get_by_role("link",name="№ 1 · Примерка · Цифровой",exact=True))
        verify_order(item,1,"Примерка")
        expect(item.locator("[data-order-work] > span")).to_have_text(["Винир прессованный","11 · B1 · ещё 2"])
        visit_and_return(item)
        expect(box).to_have_value("зуб 11")
        expect(rows).to_have_count(3)
        print("PASS restore same search, page, order focus and scroll position",flush=True)
        for w in (1920,1440,1366,1024,768,390,360,320):
            p.set_viewport_size(dict(width=w,height=768 if w>400 else 844))
            p.evaluate("window.scrollTo(0,0)")
            p.evaluate("() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve(true))))")
            verify_order(item,1,"Примерка")
            expect(item.get_by_text("Винир прессованный",exact=True)).to_be_visible()
            expect(item.get_by_text("11 · B1 · ещё 2",exact=True)).to_be_visible()
            assert panel.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),w
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            assert panel.locator('[data-slot="table-container"]').evaluate("e=>e.scrollWidth<=e.clientWidth+1"),w
            if w<=390:
                assert button(controls,"Зуб 11").bounding_box()["height"]>=44
            if w>=1440:
                for name in ['Работа','Врач','Исполнитель']:
                    expect(panel.locator('thead').get_by_text(name,exact=True)).to_be_visible()
            if w in (1920,1366,390):
                p.screenshot(path=folder/f"Dental-lookup-tooth-{w}.png",animations="disabled")
        box.fill("ВИНиР")
        count(1)
        expect(controls).to_have_count(0)
        expect(rows).to_contain_text("Винир прессованный")
        box.fill("zr-crown")
        expect(item.locator("[data-order-work] > span:last-child")).to_have_text("ZR-CROWN · 21 · A2 · ещё 2")
        box.fill("зуб 12")
        count(0)
        expect(panel).to_contain_text("Подходящих нарядов нет")
        button(controls,"Везде").click()
        count(1)
        verify_order(rows,12,"Проверка 12")
        assert not errors,errors
        print("PASS secondary work and SKU, empty tooth, return to general results, 320–1920",flush=True)
    except Exception:
        if not p.is_closed():
            p.screenshot(path=folder/"Dental-lookup-problem.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
