"""Verify the shared dropdown inside the stock dialog on a disposable lab."""
from isolated_browser_client import button, expect, launch, session


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    try:
        page=visit("email","stock")
        print("UI",page.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        button(page,"Добавить материал").click()
        dialog=page.get_by_role("dialog")
        field=dialog.get_by_label("Единица учёта",exact=True)
        menu=page.get_by_role("listbox")
        for width in (1366,390,320):
            page.set_viewport_size(dict(width=width,height=768))
            field.click(position=dict(x=10,y=16))
            expect(menu).to_be_visible()
            expect(field).to_be_focused()
            expect(menu.get_by_role("textbox")).to_have_count(0)
            expect(menu.get_by_role("option").first).to_be_in_viewport()
            last=menu.get_by_role("option",name="Условная единица (усл. ед.)",exact=True)
            page_top=page.evaluate("window.scrollY")
            expect(last).not_to_be_in_viewport()
            if width==390:
                # Emulate a finger swiping up in a portalled list.
                cdp=page.context.new_cdp_session(page)
                cdp.send("Emulation.setTouchEmulationEnabled",dict(enabled=True))
                box=menu.bounding_box()
                for swipe in range(3):
                    for step in range(13):
                        point=dict(x=box["x"]+50,y=box["y"]+box["height"]-16-18*step)
                        cdp.send("Input.dispatchTouchEvent",dict(type="touchMove" if step else "touchStart",touchPoints=[point]))
                    cdp.send("Input.dispatchTouchEvent",dict(type="touchEnd",touchPoints=[]))
                    print("swipe",swipe,menu.evaluate("e=>e.scrollTop"),flush=True)
                expect(last).to_be_in_viewport(ratio=.95)
                cdp.send("Emulation.setTouchEmulationEnabled",dict(enabled=False))
                cdp.detach()
            else:
                menu.hover()
                page.mouse.wheel(0,820)
            expect(last).to_be_in_viewport(ratio=.95)
            assert page.evaluate("window.scrollY")==page_top
            last.click()
            expect(field).to_have_value("Условная единица (усл. ед.)")
            expect(field).to_be_focused()
            page.keyboard.insert_text("кило")
            expect(field).to_have_value("кило")
            expect(menu.get_by_role("option",name="Килограмм (кг)",exact=True)).to_be_in_viewport()
            field.press("Enter")
            assert field.evaluate("e=>new FormData(e.form).get('unit')")=="кг"
            page.keyboard.insert_text("условная")
            expect(field).to_have_value("условная")
            last.click()
            print("PASS",width,"replace selected unit after click and Enter without refocusing",flush=True)
            field.click(position=dict(x=10,y=16))
            expect(last).to_be_in_viewport(ratio=.95,timeout=2500)
            field.press_sequentially("кило",delay=40)
            menu.get_by_role("option",name="Килограмм (кг)",exact=True).click()
            expect(field).to_have_value("Килограмм (кг)")
            field.click(position=dict(x=10,y=16))
            field.press_sequentially("грам",delay=40)
            expect(menu.get_by_role("option")).to_have_count(2)
            grams=menu.get_by_role("option",name="Грамм (г)",exact=True)
            expect(grams).to_be_in_viewport(ratio=.99)
            expect(grams.locator("strong")).to_have_text("Грам")
            expect(field).to_be_focused()
            page.screenshot(path=folder/f"Dental-unit-{width}.png",animations="disabled")
            field.press("Enter")
            expect(field).to_have_value("Грамм (г)")
            assert field.evaluate("e=>new FormData(e.form).get('unit')")=="г"
            field.fill("ничего")
            expect(menu).to_contain_text("Нет совпадений")
            field.press("Escape")
            expect(dialog).to_be_visible()
            expect(field).to_have_value("Грамм (г)")
            field.click()
            field.fill("")
            field.press("ArrowDown")
            field.press("Enter")
            expect(field).to_have_value("Штука (шт.)")
            print("PASS",width,"swipe" if width==390 else "wheel",
                  "last unit, reopen, replace kilograms with grams, Enter, Escape, first option",flush=True)
        assert not errors and not saved
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
