"""Refresh invoice previews after bank setup. No requests to the public API."""
import re
from urllib.parse import parse_qs,urlsplit
from isolated_browser_client import button, check, expect, launch, session


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    order="documents/new?order="+f["order"]
    try:
        admin=visit("administrator",order)
        warning=lambda p:p.locator('section[aria-label="Реквизиты для счёта"]')
        expect(warning(admin)).to_contain_text("владелец лаборатории")
        expect(button(admin,"Заполнить реквизиты")).to_have_count(0)
        expect(button(admin,"Выпустить документ")).to_be_disabled()
        page=visit("email",order)
        expect(warning(page)).to_contain_text("Корреспондентский счёт")
        page.get_by_label("Оплатить до",exact=True).fill(f["day"])
        expect(button(page,"Выпустить документ")).to_be_disabled()
        preview=page.locator('aside[aria-label="Предпросмотр"]')
        preview.screenshot(path=str(folder/"Dental-invoice-bank-preview.png"))
        month=visit("email","documents/preparation?mode=month&clinic="+f["clinic"]+"&period="+f["period"])
        section=month.locator('[aria-label="Состав комплекта"]')
        expect(button(section,"Выпустить комплект")).to_be_disabled()
        expect(button(section,"Заполнить реквизиты")).to_be_visible()
        check(month,section,folder,"month","invoice-bank")
        group=visit("email","documents/preparation")
        group.get_by_role("checkbox",name="Включить заказ № 1",exact=True).click()
        button(group,"Предпросмотр общего счёта").click()
        expect(button(group,"Выпустить счёт")).to_be_disabled()
        expect(warning(group)).to_be_visible()
        group.set_viewport_size(dict(width=390,height=844))
        actions=[]
        def record(req):
            if req.method=="POST":
                actions.append(parse_qs(urlsplit(req.url).query)["action"][0])
        group.on("request",record)
        group.get_by_label("Оплатить до",exact=True).fill(f["day"])
        button(group,"Заполнить реквизиты").click()
        editor=group.get_by_role("dialog",name="Банковские реквизиты")
        expect(editor.get_by_label("Наименование банка")).to_have_value("Учебный банк")
        editor.get_by_label("БИК",exact=True).fill("000000001")
        editor.get_by_label("Расчётный счёт",exact=True).fill("0"*19+"1")
        button(editor,"Сохранить реквизиты").click()
        expect(editor.get_by_label("Корреспондентский счёт")).to_be_focused()
        assert not actions
        editor.get_by_label("Корреспондентский счёт",exact=True).fill("0"*19+"2")
        check(group,editor,folder,"form","invoice-bank")
        group.set_viewport_size(dict(width=390,height=844))
        button(editor,"Сохранить реквизиты").click()
        expect(button(group,"Выпустить счёт")).to_be_enabled()
        expect(group.get_by_label("Оплатить до",exact=True)).to_have_value(".".join(reversed(f["day"].split("-"))))
        expect(group.get_by_role("dialog")).to_contain_text("000000001")
        assert actions==["settings-bank"],actions
        for p in (page,admin):
            button(p,"Обновить предпросмотр").click()
            expect(warning(p)).to_have_count(0)
            expect(button(p,"Выпустить документ")).to_be_enabled()
        expect(page.get_by_label("Оплатить до",exact=True)).to_have_value(".".join(reversed(f["day"].split("-"))))
        button(month,"Обновить подборку").click()
        expect(button(section,"Выпустить комплект")).to_be_enabled()
        button(page,"Выпустить документ").click()
        page.wait_for_url(re.compile(r"#/documents/[0-9a-f-]{36}"))
        expect(page.get_by_role("heading",level=1)).to_contain_text("Счёт № 1")
        assert not errors,errors
        print("PASS bank UI: single, group, month, role, inline dialog, required fields, preserved date, save without issue, six viewports, refresh, issue #1")
    except Exception:
        print("Page errors",errors)
        for p in browser.contexts:
            for tab in p.pages:
                print(tab.url,tab.locator("body").inner_text()[-210:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
