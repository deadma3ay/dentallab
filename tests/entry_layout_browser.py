"""Physical visibility and hit testing on a laptop. Use --incoming-scans."""
from fdi_entry_browser import check_rows
from isolated_browser_client import button, choose, expect, launch, session, add
from datetime import datetime, timedelta, timezone


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","journal/new?fresh=1")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    try:
        p.set_viewport_size(dict(width=1366,height=768))
        search=p.get_by_label("Клиника",exact=True)
        search.fill("Смирнова")
        expect(p.get_by_role("option")).to_have_count(1)
        search.press("Enter")
        expect(p.get_by_role("combobox",name="Клиника")).to_be_focused()
        choose(p,"Филиал","Центральный")
        due=p.get_by_label("Срок",exact=True)
        for offset,name in enumerate(("Срок на сегодня","Срок на завтра")):
            button(p,name).click()
            local=datetime.now(timezone(timedelta(hours=5))).date()
            expect(due).to_have_value((local+timedelta(days=offset)).strftime("%d.%m.%Y"))
            expect(button(p,name)).to_have_attribute("aria-pressed","true")
        p.get_by_label("Срок",exact=True).fill("2031-02-11")
        add(p,"Коронка ZrO₂","Выбрать")
        material=p.get_by_label("Материал",exact=True)
        material.click()
        expect(material).to_have_attribute("aria-expanded","true")
        material.fill("диокс")
        expect(p.get_by_role("option",name="Диоксид циркония",exact=True)).to_be_visible()
        p.get_by_role("option",name="Диоксид циркония",exact=True).click()
        material.click()
        selected=p.get_by_role("option",name="Диоксид циркония",exact=True)
        expect(selected).to_have_attribute("aria-selected","true")
        expect(selected.locator("svg")).to_be_visible()
        material.press("Escape")
        expect(material).to_have_value("Диоксид циркония")
        button(p,"Выбрать оттенок").click()
        p.get_by_role("option",name="A2",exact=True).click()
        grid=p.get_by_role("group",name="Зубная формула",exact=True)
        accept=button(p,"Принять наряд")
        for t in ("11","12"):
            button(grid,t).click()
        expect(accept).to_be_enabled()
        expect(p.get_by_label("Зубы FDI",exact=True)).to_have_value("11 12")
        p.reload()
        expect(accept).to_be_enabled()
        expect(p.get_by_label("Материал",exact=True)).to_have_value("Диоксид циркония")
        expect(p.get_by_label("Оттенок",exact=True)).to_have_value("A2")
        p.evaluate("()=>document.fonts.ready")
        visible="""el=>{
          const b=el.getBoundingClientRect()
          return b.top>=0&&b.bottom<=innerHeight&&b.x>=0&&b.right<=innerWidth&&
            el.contains(document.elementFromPoint(b.x+b.width/2,b.y+b.height/2))
        }"""
        for width in (1920,1366):
            p.set_viewport_size(dict(width=width,height=768))
            p.evaluate("window.scrollTo(0,0)")
            check_rows(p,grid)
            expect(grid.locator('button svg')).to_have_count(32)
            assert all(grid.locator('button').evaluate_all("els=>els.map("+visible+")")),grid.bounding_box()
            assert accept.evaluate(visible),accept.bounding_box()
            assert grid.bounding_box()["y"]+grid.bounding_box()["height"]<p.locator(".entry-confirm").bounding_box()["y"]
            print(width,grid.bounding_box(),accept.bounding_box())
        p.screenshot(path=folder/"Dental-entry-journal.png",animations="disabled")
        button(p,"К расчёту").click()
        expect(p.locator('[aria-label="Расчёт по работам"]')).to_be_focused()
        expect(p.locator('[aria-label="Расчёт по работам"]')).to_contain_text("9 000,00")
        assert not errors and not saved
        print("PASS 32 teeth and accept in first viewport, draft shade and material, price and keyboard")
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
