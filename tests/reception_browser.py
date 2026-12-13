"""UX 3.2 at normal zoom with genuine permission checks in a disposable lab."""
import re
from isolated_browser_client import button, choose, expect, launch, session


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=None
    def desktop(who):
        page=visit(who,"")
        page.set_viewport_size(dict(width=1366,height=768))
        expect(page.get_by_role("table",name="Наряды").locator("tbody tr")).to_have_count(16)
        page.evaluate("document.fonts.ready")
        return page
    def shot(stem):
        p.screenshot(path=folder/("Dental-reception-"+stem+".png"),animations="disabled")
    def menu():
        return p.get_by_role("navigation",name="Разделы",exact=True)
    def links():
        return menu().locator("a:visible")
    def go(name):
        menu().get_by_role("link",name=name,exact=True).click()
    def heading(name):
        expect(p.get_by_role("heading",name=name,exact=True).first).to_be_visible()
    def check_size():
        assert p.evaluate("document.documentElement.scrollWidth <= innerWidth+1")
    try:
        p=desktop("email")
        first=["Наряды","Клиники","Прайс","Расчёты"]
        expect(links()).to_have_text(first)
        rows=p.get_by_role("table",name="Наряды").locator("tbody tr")
        def verify_grid():
            assert rows.first.evaluate("""row=>{
                const table=row.closest('table'), scroller=table.parentElement
                const end=row.cells[row.cells.length-1], button=end.querySelector('a')
                return scroller.scrollWidth<=scroller.clientWidth+1 &&
                    button.getBoundingClientRect().right<=scroller.getBoundingClientRect().right &&
                    button.scrollWidth<=button.clientWidth+1
            }""")
        for width in (1024,1148,1224,1366,1920):
            p.set_viewport_size(dict(width=width,height=768))
            verify_grid()
            height=rows.first.evaluate("row=>row.getBoundingClientRect().height")
            print("Normal",width,height,flush=True)
            assert height>=72
            if width in (1148,1224,1366):
                shot("normal-"+str(width))
        p.set_viewport_size(dict(width=1366,height=768))
        button(p,"Вид").click()
        p.get_by_role("menuitemradio",name="Компактная").click()
        expect(p.locator("table.journal-compact")).to_be_visible()
        expect(p.get_by_role("menu")).to_have_count(0)
        p.evaluate("()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))")
        verify_grid()
        count=rows.evaluate_all("a=>a.filter(r=>r.getBoundingClientRect().top>=0&&r.getBoundingClientRect().bottom<=innerHeight).length")
        print("Full rows",count,flush=True)
        shot("journal")
        assert count>=12
        check_size()
        button(menu(),"Лаборатория").click()
        expect(links()).to_have_text(first[:2]+["Производство","Склад","Логистика"]+first[2:])
        assert links().evaluate_all("""a=>a.every(x=>x.getBoundingClientRect().bottom<innerHeight &&
            x.querySelector('span').scrollWidth<=x.querySelector('span').clientWidth &&
            x.closest('[data-slot=sidebar-content]').scrollHeight<=x.closest('[data-slot=sidebar-content]').clientHeight+1)""")
        button(p,"Управление").click()
        expect(p.get_by_role("menuitem")).to_have_text(["Сотрудники","Настройки","Подписка","Поддержка"])
        shot("navigation")
        p.keyboard.press("Escape")
        button(menu(),"Финансы").click()
        p.reload()
        expect(links()).to_have_count(5)
        expect(p.locator("table.journal-compact")).to_be_visible()
        button(p,"Вид").click()
        p.get_by_role("menuitemradio",name="Обычная").click()
        expect(p.locator("table.journal-normal")).to_be_visible()
        p.evaluate("location.hash='#/catalog'")
        heading("Прайс")
        expect(menu().locator('[aria-current=page]')).to_have_text("Прайс")
        button(menu(),"Финансы").click()
        expect(links()).to_have_count(5)
        heading("Прайс")
        go("Наряды")
        p.get_by_role("link",name="Сводка",exact=True).click()
        heading("Сводка")
        expect(p.get_by_role("link",name="Выручка и затраты")).to_be_visible()
        go("Склад")
        heading("Склад")
        expect(p.get_by_role("link",name="Поставщики",exact=True)).to_be_visible()
        expect(p.get_by_role("link",name="Закупки",exact=True)).to_be_visible()
        go("Производство")
        heading("Производство")
        expect(p.get_by_role("link",name="Выработка",exact=True)).to_be_visible()
        button(menu(),"Финансы").click()
        go("Расчёты")
        heading("Расчёты")
        expect(p.get_by_role("link",name="Документы",exact=True)).to_be_visible()
        go("Наряды")
        expect(rows).to_have_count(16)
        rows.first.locator('a[href*="focus=amount"]').click()
        expect(p.locator('[data-part="amount"]')).to_be_focused()
        p.keyboard.press("Escape")
        rows.first.locator('a[href*="focus=action"]').click()
        expect(p.locator('[data-part="action"]')).to_be_focused()
        p.keyboard.press("Escape")
        p.set_viewport_size(dict(width=390,height=844))
        button(p,"Открыть меню").click()
        expect(links()).to_have_count(7)
        shot("phone")
        go("Клиники")
        heading("Клиники")
        expect(menu()).to_have_count(0)
        check_size()
        p.context.close()
        p=desktop("administrator")
        expect(links()).to_have_text(first)
        expect(p.get_by_role("link",name="Сводка")).to_have_count(0)
        expect(p.get_by_role("tab",name="С долгом")).to_have_count(0)
        p.get_by_role("tab",name="Нужно действие").click()
        expect(p.get_by_text("Нарядов по этим условиям нет")).to_be_visible()
        p.get_by_role("tab",name="В работе").click()
        expect(p.get_by_role("table",name="Наряды").locator("tbody tr")).to_have_count(16)
        p.set_viewport_size(dict(width=1148,height=768))
        shot("administrator")
        p.set_viewport_size(dict(width=1366,height=768))
        go("Расчёты")
        heading("Расчёты")
        expect(p.get_by_text("Документов пока нет")).to_be_visible()
        button(p,"Фильтры").click()
        expect(p.get_by_role("dialog")).to_be_visible()
        expect(p.get_by_text("Статус счёта",exact=True)).to_have_count(0)
        p.keyboard.press("Escape")
        button(p,"Управление").click()
        expect(p.get_by_role("menuitem")).to_have_text(["Поддержка"])
        p.keyboard.press("Escape")
        go("Прайс")
        heading("Прайс")
        expect(p.get_by_role("link",name="Добавить позицию")).to_have_count(0)
        price=p.get_by_role("table").locator("tbody tr").first
        choose(p,"Цены для","Апрель")
        expect(price).to_contain_text(re.compile(r"4\s*500,00"))
        choose(p,"Цены для","Дентал Парк")
        expect(price).to_contain_text(re.compile(r"4\s*300,00"))
        shot("price")
        price.get_by_role("link",name="В наряд").click()
        heading("Новый наряд")
        expect(p.get_by_role("combobox",name="Клиника",exact=True)).to_have_value(re.compile(re.escape("Дентал Парк")))
        choose(p,"Врач","Иванова")
        p.get_by_label("Зубы FDI",exact=True).fill("11 12")
        total=p.locator('[aria-live="polite"] strong.text-xl')
        expect(total).to_have_text(re.compile(r"8\s*600,00"))
        expect(p.get_by_text(re.compile("Черновик сохранён"))).to_be_visible()
        shot("draft")
        choose(p,"Клиника","Апрель")
        button(p,"Оставить состав без описаний").click()
        expect(p.get_by_role("combobox",name="Врач",exact=True)).not_to_have_value(re.compile(re.escape("Иванова")))
        choose(p,"Врач","Иванова")
        expect(total).to_have_text(re.compile(r"9\s*000,00"))
        expect(p.get_by_text(re.compile("Черновик сохранён"))).to_be_visible()
        go("Прайс")
        price.get_by_role("link",name="В наряд").click()
        heading("Новый наряд")
        expect(p.get_by_text("Из прайса",exact=False)).to_be_visible()
        choose(p,"Клиника","Дентал Парк")
        choose(p,"Врач","Иванова")
        expect(p.get_by_label("Зубы FDI",exact=True)).to_have_value("")
        expect(button(p,"Удалить черновик")).to_be_enabled()
        expect(button(p,"Мои черновики")).to_be_enabled()
        button(p,"Мои черновики").click()
        panel=p.get_by_role("dialog",name="Мои черновики")
        panel.get_by_role("link",name="Продолжить",exact=True).click()
        expect(total).to_have_text(re.compile(r"9\s*000,00"))
        assert not errors and not saved,(errors,saved)
        print("PASS reception: 4/7 links, independent groups, persistence, direct links, 390px overlay, scoped actions, administrator, 4300/4500, 8600/9000 and draft recovery")
    except Exception:
        if p and not p.is_closed():
            shot("failure")
            print("Failure",p.url,errors,p.locator("body").inner_text()[-750:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
