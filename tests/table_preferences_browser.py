"""Shared column controls on synthetic --stock-search data."""
from isolated_browser_client import button, expect, session, launch


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","stock")
    try:
        table=p.locator("table.stock-register")
        sku=table.locator('tbody tr:first-child td:nth-child(2)')
        name=table.locator("thead th").first
        def size(): return name.bounding_box()["width"]
        def menu():
            button(p,"Столбцы").click()
            panel=p.get_by_role("dialog",name="Столбцы таблицы")
            expect(panel).to_be_visible()
            return panel
        expect(sku).to_be_visible()
        panel=menu()
        panel.get_by_role("checkbox",name="Артикул",exact=True).click()
        expect(sku).to_be_hidden()
        width=panel.get_by_label("Ширина · Материал",exact=True)
        width.fill("270")
        width.press("Enter")
        assert abs(size()-270)<1,size()
        p.screenshot(path=folder/"Dental-columns-options.png",animations="disabled")
        button(panel,"Готово").click()
        grip=p.get_by_role("separator",name="Ширина · Материал",exact=True)
        b=grip.bounding_box()
        x,y=b["x"]+b["width"]/2,b["y"]+b["height"]/2
        p.mouse.move(x,y)
        p.mouse.down()
        p.mouse.move(x+55,y,steps=6)
        p.mouse.up()
        assert abs(size()-325)<1,size()
        p.reload()
        expect(name).to_be_visible()
        expect(sku).to_be_hidden()
        assert abs(size()-325)<1,size()
        button(p,"Столбцы").click()
        panel=p.get_by_role("dialog",name="Столбцы таблицы")
        expect(panel.get_by_label("Ширина · Материал",exact=True)).to_have_value("325")
        button(panel,"Готово").click()
        p.emulate_media(media="print")
        expect(sku).to_be_visible()
        p.emulate_media(media="screen")
        expect(sku).to_be_hidden()
        for w in (390,320,1280):
            p.set_viewport_size(dict(width=w,height=850))
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            panel=menu()
            if w==320:p.screenshot(path=folder/"Dental-columns-phone.png",animations="disabled")
            assert panel.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),w
            if w==1280:button(panel,"Сбросить").click()
            button(panel,"Готово").click()
        expect(sku).to_be_visible()
        assert not p.evaluate("Object.keys(localStorage).some(k=>k.startsWith('dental:columns:'))")
        assert not errors,errors
        print("PASS table preferences: hide, typed width, drag, reload, print, mobile, reset",flush=True)
    except Exception:
        print("UI error",errors,p.locator("body").inner_text()[-700:],flush=True)
        p.screenshot(path=folder/"Dental-columns-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
