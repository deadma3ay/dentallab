"""Ordinary (journal disabled) lab. All requests use the disposable CGI peer."""
from isolated_browser_client import button, expect, launch, session


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    assert f["standard"]
    p=None
    def menu():
        return p.get_by_role("navigation",name="Разделы",exact=True)
    def links():
        return menu().locator("a:visible")
    def link(label):
        return p.get_by_role("link",name=label,exact=True)
    def show(label):
        expect(p.get_by_role("heading",name=label,exact=True).first).to_be_visible()
    def go(label):
        menu().get_by_role("link",name=label,exact=True).click()
        show(label)
    def check_position(action):
        expect(action).to_be_visible()
        expect(action.locator("xpath=preceding-sibling::span[1]").locator("button.column-trigger")).to_be_visible()
        assert action.evaluate("""el=>{
          const columns=el.previousElementSibling.querySelector('.column-trigger').getBoundingClientRect()
          const button=el.getBoundingClientRect()
          return Math.abs(columns.top-button.top)<1 && Math.abs(columns.height-button.height)<1 &&
            button.left>=columns.right && button.left-columns.right<20
        }""")
    def shot(name):
        p.evaluate("()=>document.fonts.ready")
        assert p.evaluate("document.documentElement.scrollWidth <= innerWidth+1")
        p.screenshot(path=folder/("Dental-standard-office-"+name+".png"),animations="disabled")
    try:
        for role in ["email","administrator"]:
            first=["Наряды","Клиники","Прайс","Расчёты"]+(["Аналитика"] if role=="email" else [])
            p=visit(role,"")
            p.set_viewport_size(dict(width=1366,height=768))
            print("UI",role,p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
            show("Наряды")
            expect(links()).to_have_text(first)
            expect(p.get_by_role("table",name="Заказы").locator("tbody tr")).to_have_count(2)
            expect(p.get_by_role("link",name="№ 1 · Коронки для теста")).to_be_visible()
            expect(link("Новый наряд")).to_have_attribute("href","#/orders/new")
            expect(p.get_by_role("search").get_by_role("link",name="Новый наряд")).to_be_visible()
            expect(button(menu(),"Лаборатория")).to_have_attribute("aria-expanded","false")
            expect(link("Сообщения")).to_be_visible()
            shot("owner" if role=="email" else "administrator")
            button(p,"Управление").click()
            expect(p.get_by_role("menuitem")).to_have_text(["Сотрудники","Настройки","Подписка","Поддержка"] if role=="email" else ["Поддержка"])
            if role=="email":
                shot("tools")
            p.keyboard.press("Escape")
            expect(link("Сводка")).to_have_count(0)
            expect(link("Аналитика")).to_have_count(int(role=="email"))
            expect(p.get_by_role("region",name="Сводка по нарядам").get_by_role("link")).to_have_count(4)
            check_position(link("Новый наряд"))
            go("Клиники")
            expect(p.get_by_role("table",name="Клиники")).to_be_visible()
            check_position(button(p,"Добавить клинику"))
            if role=="email":
                button(p,"Добавить клинику").click()
                toggle=button(p,"Дополнительные реквизиты")
                toggle.click()
                panel=toggle.locator("xpath=..")
                expect(panel.locator("fieldset").first).to_be_visible()
                for width in (1366,390,320):
                    p.set_viewport_size(dict(width=width,height=780))
                    assert panel.evaluate("""e=>{
                        const b=e.getBoundingClientRect(), f=e.querySelector('fieldset').getBoundingClientRect()
                        return getComputedStyle(e).borderLeftWidth==='1px' && f.left>b.left && f.right<b.right &&
                          f.bottom<b.bottom && e.scrollWidth<=e.clientWidth+1 && b.right<=innerWidth
                    }"""),width
                p.set_viewport_size(dict(width=1366,height=768))
                toggle.click()
                expect(panel.locator("fieldset").first).to_be_hidden()
                p.keyboard.press("Escape")
                expect(toggle).to_be_hidden()
            go("Прайс")
            expect(p.get_by_role("table",name="Позиции каталога")).to_be_visible()
            expect(link("Новый наряд")).to_have_count(0)
            expect(link("Добавить позицию")).to_have_count(int(role=="email"))
            expect(p.locator('a[href^="#/journal/"]')).to_have_count(0)
            if role=="email":
                check_position(link("Добавить позицию"))
                shot("price")
                for width in (320,390,768,1024):
                    p.set_viewport_size(dict(width=width,height=820))
                    shot("price-"+str(width))
                p.set_viewport_size(dict(width=1366,height=768))
            go("Расчёты")
            link("Документы").click()
            show("Документы")
            expect(p.locator(".doc-register .register-create")).to_have_text("Создать документ")
            if role=="email":
                shot("docs")
                for width in (320,390,768,1024):
                    p.set_viewport_size(dict(width=width,height=820))
                    shot("docs-"+str(width))
                p.set_viewport_size(dict(width=1366,height=768))
            expect(menu().locator("[aria-current=page]")).to_have_text("Расчёты")
            button(menu(),"Лаборатория").click()
            expect(links()).to_have_count(8 if role=="email" else 6)
            if role=="email":
                go("Склад")
                switch=p.get_by_role("navigation",name="Разделы склада")
                expect(switch.get_by_role("link")).to_have_text(["Склад","Поставщики","Закупки"])
                expect(button(p,"Добавить материал")).to_be_visible()
                switch.get_by_role("link",name="Закупки").click()
                expect(switch.locator("[aria-current=page]")).to_have_text("Закупки")
                expect(menu().locator("[aria-current=page]")).to_have_text("Склад")
            else:
                expect(link("Производство")).to_be_visible()
                expect(link("Склад")).to_have_count(0)
            go("Наряды")
            p.reload()
            expect(links()).to_have_count(8 if role=="email" else 6)
            button(menu(),"Лаборатория").click()
            link("Новый наряд").click()
            show("Новый наряд")
            p.set_viewport_size(dict(width=390,height=844))
            button(p,"Открыть меню").click()
            expect(links()).to_have_text(first)
            if role=="email":
                shot("phone")
            go("Клиники")
            expect(menu()).to_have_count(0)
            print("PASS",role,"journal off, preserved orders, widgets, management, prices, documents, stock permissions and mobile",flush=True)
            p.context.close()
        p=visit("technician","")
        expect(link("Производство")).to_be_visible()
        expect(menu()).to_have_count(0)
        expect(button(p,"Управление")).to_have_count(0)
        assert not errors and not saved,(errors,saved)
        print("PASS technician kept scoped navigation, no business writes",flush=True)
    except Exception:
        if p and not p.is_closed():
            print("Failed",p.url,errors,p.locator("body").inner_text()[:750])
            p.screenshot(path=folder/"Dental-standard-office-failure.png")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
