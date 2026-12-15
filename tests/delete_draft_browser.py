"""Use only the --office-draft and --journal-multi-draft disposable peers."""
import re
from isolated_browser_client import button, check_dialog_actions, expect, launch, session


def run(pw, peer, folder):
    f, visit, saved, errors, browser = session(pw, peer)
    office = "change" in f
    mode = "office" if office else "journal"
    try:
        p = visit("administrator", "orders/new?draft="+f["change"] if office else "journal/new?fresh=1")
        print("UI", p.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
        if office:
            button(p,"Применить изменения").click()
            expect(button(p,"Отложить")).to_be_enabled()
        else:
            clinic=p.get_by_label("Клиника",exact=True)
            clinic.fill("Смирнова")
            expect(p.get_by_role("option")).to_have_count(1)
            clinic.press("Enter")
            p.get_by_label("Срок",exact=True).fill(f["due"])
            p.wait_for_url(re.compile(r"#/journal/new\?draft=[0-9a-f-]{36}$"))
        remove=button(p,"Удалить черновик")
        expect(remove).to_be_enabled()
        expect(remove.locator(".lucide-trash-2")).to_be_visible()
        expect(remove).to_have_css("color","rgb(186, 39, 45)")
        expect(remove).to_have_css("background-color","rgb(255, 245, 245)")
        expect(button(p,"Помощь")).to_have_count(0)
        dialog=p.get_by_role("dialog",name="Удалить черновик?")
        url=p.url
        requests=[]
        p.on("request",lambda req:requests.append(req.url) if "draft-clear" in req.url else None)
        for width in (1366,390,320):
            p.set_viewport_size(dict(width=width,height=820))
            remove.scroll_into_view_if_needed()
            assert remove.evaluate("el=>el.scrollWidth<=el.clientWidth+1 && el.offsetHeight>=(innerWidth<768?44:32)")
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
            remove.locator("..").screenshot(path=folder/f"Dental-{mode}-delete-{width}.png",animations="disabled")
            remove.click()
            back=button(dialog,"Вернуться")
            expect(back).to_be_focused()
            confirm=button(dialog,"Удалить")
            expect(confirm.locator(".lucide-trash-2")).to_be_visible()
            expect(confirm).to_have_css("background-color","rgb(186, 39, 45)")
            dialog.screenshot(path=folder/f"Dental-{mode}-confirm-{width}.png",animations="disabled")
            check_dialog_actions(dialog)
            back.press("Enter")
            expect(dialog).to_have_count(0)
            expect(remove).to_be_focused()
            assert p.url==url and not requests
        p.reload()
        expect(remove).to_be_enabled()
        remove.click()
        button(dialog,"Удалить").click()
        expect(dialog).to_have_count(0)
        expect(remove).to_have_count(0)
        assert len(requests)==1 and not errors and not saved, (requests,errors,saved)
        print("PASS",mode,"delete visual, cancel, reload, single confirmed request at 1366/390/320")
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
