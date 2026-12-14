"""Check suggestions with a delayed catalogue inside an ordinary work order."""
from isolated_browser_client import button, choose, expect, launch, session


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    try:
        page=visit("email","orders/new")
        print("UI",page.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        choose(page,"Клиника","Клиника «Орион»")
        button(page,"Добавить работу вне прайса").click()
        row=page.get_by_role("region",name="Работа 1",exact=True)
        material=row.get_by_label("Материал",exact=True)
        shade=row.get_by_label("Оттенок",exact=True)
        menu=page.get_by_role("listbox",name="Варианты · Материал",exact=True)
        options=menu.get_by_role("option")
        base="Диоксид циркония"
        variants=[base+" "+str(i) for i in range(1,9)]
        held=[]
        page.route("**/api.php?action=catalog&materials=1",lambda route:route.fulfill(json=dict(materials=variants)))
        page.route("**/api.php?action=catalog&materials=1",lambda route:held.append(route),times=1)
        page.set_viewport_size(dict(width=1366,height=768))
        material.click(position=dict(x=16,y=16))
        expect(menu).to_be_visible()
        material.press_sequentially("диокс",delay=40)
        expect(options).to_have_count(1)
        first=menu.element_handle()
        assert held
        held.pop().fulfill(json=dict(materials=variants))
        expect(options).to_have_count(9)
        assert menu.evaluate("(el,before)=>el===before",first),"List replaced while typing"
        expect(options.first).to_have_accessible_name(base)
        for width,height in [(1366,768),(390,380),(320,530)]:
            page.set_viewport_size(dict(width=width,height=height))
            material.evaluate("e=>e.scrollIntoView({block:'center'})")
            material.fill("д")
            expect(material).to_be_focused()
            expect(row.get_by_role("listbox")).to_be_visible()
            after=menu.element_handle()
            for char in "иокс":
                page.keyboard.insert_text(char)
                assert menu.evaluate("(el,before)=>el===before",after)
            expect(material).to_have_value("диокс")
            expect(page.get_by_role("listbox")).to_have_count(1)
            expect(menu.get_by_role("textbox")).to_have_count(0)
            expect(options.first).to_be_in_viewport(ratio=.98)
            box=menu.bounding_box()
            field=material.bounding_box()
            assert abs(box['width']-field['width'])<2 and 0<=box['y']-field['y']-field['height']<16
            assert menu.evaluate("e=>e.scrollWidth<=e.clientWidth+1&&e.scrollHeight>e.clientHeight")
            menu.screenshot(path=folder/f"Dental-price-results-{width}.png",animations="disabled")
            material.press("ArrowUp")
            expect(options.last).to_be_in_viewport(ratio=.98)
            material.press("ArrowDown")
            expect(options.first).to_be_in_viewport(ratio=.98)
            material.press_sequentially("ид циркония 8")
            expect(options).to_have_count(1)
            assert menu.evaluate("(el,before)=>el===before",after)
            options.first.click()
            expect(material).to_have_value(variants[-1])
            page.keyboard.insert_text("диокс")
            expect(options).to_have_count(9)
            options.first.click()
            expect(material).to_have_value(base)
            shade.click()
            shade.fill("а")
            colors=row.get_by_role("listbox",name="Варианты · Оттенок",exact=True)
            expect(colors.get_by_role("option")).to_have_count(5)
            page.keyboard.insert_text("2")
            colors.get_by_role("option",name="A2",exact=True).click()
            expect(shade).to_have_value("A2")
            material.fill("Свой сплав")
            expect(menu).to_contain_text("Нет совпадений")
            shade.click(position=dict(x=16,y=16))
            expect(shade).to_be_focused()
            expect(material).to_have_value("Свой сплав")
            shade.press("Escape")
            print("PASS",width,"first letter, 9 to 1 materials, same list, keyboard wrap, click, Cyrillic shade",flush=True)
        assert not errors and not saved
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
