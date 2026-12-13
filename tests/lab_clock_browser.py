"""Run with isolated_browser_api.py --lab-clock. No live mutations."""
from isolated_browser_client import button, check, choose, expect, launch, session


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    def clock(p):
        return p.get_by_role("combobox",name="Часовой пояс",exact=True)
    def block(p):
        return p.locator("form").filter(has=clock(p))
    try:
        p=visit("fresh","settings/start")
        expect(clock(p)).to_contain_text("Екатеринбург (UTC+5)")
        old=visit("fresh","settings/start")
        expect(clock(old)).to_be_enabled()
        p.get_by_label("Название лаборатории",exact=True).fill("Лаборатория Балтики")
        choose(p,"Часовой пояс","Калининград (UTC+2)")
        check(p,block(p),folder,"settings","lab-clock")
        button(p,"Сохранить настройки").click()
        expect(button(p,"Сохранить настройки")).to_have_count(0)
        expect(clock(p)).to_contain_text("Калининград (UTC+2)")
        choose(old,"Часовой пояс","Москва (UTC+3)")
        button(old,"Сохранить настройки").click()
        expect(old.get_by_role("alert").filter(has_text="Часовой пояс лаборатории изменился")).to_be_visible()
        p.reload()
        expect(clock(p)).to_contain_text("Калининград (UTC+2)")
        expect(p.get_by_label("Название лаборатории",exact=True)).to_have_value("Лаборатория Балтики")
        p.goto(p.url.replace("/settings/start","/settings/calendar"))
        expect(p.get_by_text("Калининград · время лаборатории",exact=True)).to_be_visible()
        p=visit("owner","settings/start")
        expect(clock(p)).to_be_disabled()
        expect(clock(p)).to_contain_text("Камчатка (UTC+12)")
        reason=p.get_by_text("Часовой пояс закреплён",exact=False)
        expect(reason).to_be_visible()
        check(p,block(p).locator(".."),folder,"locked","lab-clock")
        p.get_by_label("Название лаборатории",exact=True).fill("Камчатка")
        button(p,"Сохранить название").click()
        expect(button(p,"Сохранить название")).to_have_count(0)
        p.reload()
        expect(p.get_by_label("Название лаборатории",exact=True)).to_have_value("Камчатка")
        expect(clock(p)).to_be_disabled()
        assert not errors and not saved,(errors,saved)
        print("PASS first launch, UTC+2, reload, stale tab refused, calendar, locked UTC+12, rename, two laboratories, six viewports")
    except Exception:
        print("Browser failure",p.url,errors,p.locator("body").inner_text()[:620])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
