"""Owner and accountant, same isolated workspace. No requests to the public API."""
import re
from isolated_browser_client import button,check,expect,launch,session


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    try:
        owner=visit("email","staff")
        page=visit("accountant","finance")
        prepare=page.get_by_role("link",name="Подготовить счёт",exact=True)
        expect(page.get_by_role("heading",level=1)).to_contain_text("Финансы")
        expect(prepare).to_have_count(0)
        menu=owner.get_by_role("button",name=re.compile("Действия · .* · Бухгалтер$"))
        def edit():
            menu.click()
            owner.get_by_role("menuitem",name="Права бухгалтера",exact=True).click()
        rights=owner.get_by_role("dialog")
        issue=rights.get_by_role("checkbox",name="Выпуск счетов")
        save=button(rights,"Сохранить права")
        def apply():
            save.click()
            expect(rights).to_have_count(0)
            expect(menu).to_be_visible()
        edit()
        expect(save).to_be_disabled()
        expect(rights.get_by_role("checkbox")).to_have_count(4)
        issue.check()
        check(owner,rights,folder,"settings","finance-rights")
        apply()
        page.reload()
        prepare.click()
        expect(page.get_by_role("heading",level=1)).to_have_text("Подготовка счёта")
        expect(page.get_by_role("combobox",name="Врач")).to_have_count(0)
        expect(page.get_by_role("checkbox")).to_have_count(3)
        page.get_by_role("checkbox").first.check()
        page.get_by_role("checkbox").nth(1).check()
        button(page,"Предпросмотр общего счёта").click()
        confirm=page.get_by_role("dialog")
        expect(button(confirm,"Выпустить счёт")).to_be_enabled()
        check(page,confirm,folder,"group","finance-rights")
        single=visit("accountant","documents/new?order="+f["orders"][0]+"&prepared=1&kind=work_order")
        expect(button(single,"Выпустить документ")).to_be_enabled()
        expect(single.get_by_role("combobox",name="Тип документа")).to_have_count(0)
        expect(single.get_by_role("checkbox",name="Выпустить акт")).to_have_count(0)
        edit()
        issue.uncheck()
        apply()
        button(single,"Выпустить документ").click()
        expect(single.get_by_text("Для этого действия нужно отдельное разрешение владельца.")).to_be_visible()
        edit()
        issue.check()
        rights.get_by_role("checkbox",name="Корректировка начислений").check()
        apply()
        button(confirm,"Выпустить счёт").click()
        expect(confirm.get_by_text("Права бухгалтера изменились.",exact=False)).to_be_visible()
        button(confirm,"Обновить предпросмотр").click()
        expect(confirm.get_by_text("Права бухгалтера изменились.",exact=False)).to_have_count(0)
        button(confirm,"Выпустить счёт").click()
        page.wait_for_url(re.compile(r"#/documents/[0-9a-f-]{36}"))
        expect(page.get_by_role("heading",level=1)).to_contain_text("Счёт № 1")
        expect(button(page,"Оформить корректировку")).to_be_visible()
        expect(button(page,"Отменить счёт")).to_have_count(0)
        single.reload()
        button(single,"Выпустить документ").click()
        single.wait_for_url(re.compile(r"#/documents/[0-9a-f-]{36}"))
        expect(single.get_by_role("heading",level=1)).to_contain_text("Счёт № 2")
        assert not errors,errors
        print("PASS finance UI. Four toggles, no initial rights, six viewports, revoked single, stale group, renewed preview, invoices #1 and #2.")
    except Exception:
        print("Page errors",errors)
        for ctx in browser.contexts:
            for tab in ctx.pages:
                print(tab.url,tab.locator("body").inner_text()[-280:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
