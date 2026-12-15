"""Use the disposable --row-actions peer. One page, no business writes."""
from isolated_browser_client import button, expect, launch, session


def run(pw, peer, folder):
    f, visit, saved, errors, browser = session(pw, peer)
    try:
        page = visit("email", "journal")
        print("UI", page.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
        menu = button(page, "Действия наряда № " + str(f["number"]))
        for width in (1440, 320):
            page.set_viewport_size(dict(width=width, height=800))
            menu.click()
            popup = page.get_by_role("menu")
            expect(popup).to_be_visible()
            assert popup.evaluate("""el => {
                const r=el.getBoundingClientRect()
                const items=[...el.querySelectorAll('[role=menuitem]')]
                return r.left>=0 && r.right<=innerWidth+1 && items.length>0 &&
                  items.every(i=>i.offsetHeight >= (innerWidth<768?44:36))
            }""")
            popup.screenshot(path=folder/f"Dental-menu-{width}.png", animations="disabled")
            page.keyboard.press("Escape")
            expect(popup).to_be_hidden()
            expect(menu).to_be_focused()
        page.goto(page.url.split("#")[0]+"#/journal/"+f["order"])
        panel = page.locator('[aria-label="Состав и стоимость"]')
        history = panel.locator("summary").filter(has_text="История контроля")
        expect(history).to_have_count(2)
        header = history.first
        expect(header.locator(".history-count")).to_have_text("1")
        block = header.locator("..")
        for width in (1440, 1024, 768, 390, 320):
            page.set_viewport_size(dict(width=width, height=850))
            expect(header).to_be_visible()
            assert header.evaluate("""el=>{
                const arrow=getComputedStyle(el,"::after")
                return getComputedStyle(el).listStyleType==="none" && arrow.maskImage!=="none" &&
                  el.offsetHeight>=(innerWidth<768?44:40) && el.scrollWidth<=el.clientWidth+1 &&
                  Math.abs(el.clientWidth-el.parentElement.clientWidth)<=2
            }"""), width
            header.press("Enter")
            expect(block).to_have_attribute("open","")
            expect(block.get_by_text("Контроль пройден",exact=True)).to_be_visible()
            expect(history.last.locator("..")).not_to_have_attribute("open","")
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"), width
            if width in (1440,390):
                panel.screenshot(path=folder/f"Dental-history-{width}.png", animations="disabled")
            header.press("Space")
            expect(block).not_to_have_attribute("open","")
            header.click(position=dict(x=header.bounding_box()["width"]-12,y=18))
            expect(block).to_have_attribute("open","")
            header.click()
            expect(block).not_to_have_attribute("open","")
        assert not errors and not saved, (errors,saved)
        print("PASS history and action menus, click, Enter, Space, Escape at 320–1440")
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
