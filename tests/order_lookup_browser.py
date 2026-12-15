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
        count(24)
        expect(rows.first).to_contain_text("№ 11 · Проверка 11")
        button(controls,"Наряд № 11").click()
        count(1)
        expect(rows).to_have_count(1)
        expect(rows).to_contain_text("31 · B1")
        p.screenshot(path=folder/"Dental-lookup-number.png",animations="disabled")
        button(controls,"Зуб 11").click()
        count(23)
        expect(rows).to_have_count(20)
        expect(rows.first).to_contain_text("11 · B1")
        expect(panel).not_to_contain_text("Проверка 11")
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
        item=rows.filter(has_text="Примерка")
        expect(item).to_contain_text("Винир прессованный · 11 · B1 · ещё 2")
        visit_and_return(item)
        expect(box).to_have_value("зуб 11")
        expect(rows).to_have_count(3)
        print("PASS restore same search, page, order focus and scroll position",flush=True)
        for w in (1920,1440,1366,1024,768,390,360,320):
            p.set_viewport_size(dict(width=w,height=768 if w>400 else 844))
            p.evaluate("window.scrollTo(0,0)")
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
        expect(item).to_contain_text("ZR-CROWN · 21 · A2")
        box.fill("зуб 12")
        count(0)
        expect(panel).to_contain_text("Подходящих нарядов нет")
        button(controls,"Везде").click()
        count(1)
        expect(rows).to_contain_text("№ 12")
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
