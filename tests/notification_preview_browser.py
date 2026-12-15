"""Bell preview from a disposable --stock-count lab, without live notifications."""
import re
from urllib.parse import parse_qs,urlsplit


def run(pw,peer,folder):
    from isolated_browser_client import session,expect,button
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("email","stock")
        start=p.url
        writes=[]
        def record(req):
            action=parse_qs(urlsplit(req.url).query).get("action",[""])[0]
            if action.startswith("notification-") and req.method=="POST":
                writes.append((action,req.post_data_json))
        p.on("request",record)
        bell=p.get_by_role("button",name=re.compile("^Уведомления"))
        popup=p.get_by_role("dialog",name="Последние уведомления")
        def badge(n):
            expect(bell).to_have_accessible_name("Уведомления, непрочитанных "+str(n))
        badge(f["unread"])
        for w,h in ((1440,900),(390,820),(320,620),(680,333)):
            p.set_viewport_size(dict(width=w,height=h))
            bell.click()
            entries=popup.get_by_role("listitem")
            expect(entries).to_have_count(5)
            for i,notice in enumerate(f["notices"]):
                expect(entries.nth(i)).to_contain_text(notice["reference_label"])
            expect(popup.get_by_role("link",name="Все уведомления")).to_be_in_viewport()
            assert popup.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),w
            assert p.url==start and not writes,writes
            popup.screenshot(path=folder/f"Dental-notifications-{w}.png",animations="disabled")
            p.keyboard.press("Escape")
            expect(popup).to_be_hidden()
            expect(bell).to_be_focused()
        p.set_viewport_size(dict(width=1440,height=900))
        bell.press("Enter")
        expect(entries).to_have_count(5)
        p.get_by_role("heading",name="Склад",exact=True).click()
        expect(popup).to_be_hidden()
        assert p.url==start and not writes
        bell.click()
        top=f["notices"][0]
        entries.first.get_by_role("link").click()
        expect(popup).to_be_hidden()
        expect(p).to_have_url(start+"/"+top["reference_id"])
        badge(f["unread"]-1)
        assert writes==[("notification-read",dict(id=top["id"]))],writes
        bell.click()
        expect(entries.first.get_by_text("Не прочитано",exact=True)).to_have_count(0)
        popup.get_by_role("link",name="Все уведомления").click()
        expect(popup).to_be_hidden()
        expect(p).to_have_url(start.split("#")[0]+"#/notifications")
        expect(button(p,"Прочитать все")).to_be_visible()
        back=p.get_by_role("link",name="Назад",exact=True)
        expect(back).to_have_attribute("data-variant","outline")
        expect(back).to_have_attribute("href","#/stock/"+top["reference_id"])
        assert len(writes)==1
        def empty(route):
            route.fulfill(json=dict(rows=[],unread=0,messages=True,total=0))
        p.route("**/api.php?action=notifications&page=1",empty)
        bell.click()
        expect(popup.get_by_text("Уведомлений пока нет")).to_be_visible()
        expect(popup.get_by_role("link",name="Все уведомления")).to_be_visible()
        assert not errors,errors
        print("PASS bell preview, five latest, Escape, outside, read one, full list, empty, phone and landscape",flush=True)
    except Exception:
        print(errors,p.locator("body").inner_text()[-440:],flush=True)
        p.screenshot(path=folder/"Dental-notifications-error.png")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
