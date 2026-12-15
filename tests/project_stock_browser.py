"""Use the assigned technician and the office in a throwaway lab."""
import os
from playwright.sync_api import expect
from isolated_browser_client import button, check, choose, launch, session


def run(pw, peer, folder):
    f, visit, saved, errors, browser = session(pw, peer)
    prefix = os.getenv("DENTAL_REVIEW","project")
    page = visit("technician","production?project="+f["id"])
    panel = page.get_by_role("region",name="Сверка DentalCAD")
    expect(panel).to_be_visible()
    print("UI",page.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    verify = button(panel,"Подтвердить сверку")
    consent = panel.get_by_role("checkbox")
    plan = panel.locator("details").filter(has_text="Материалы со склада")
    def select(label,value):
        panel.get_by_role("combobox",name=label,exact=True).click()
        page.get_by_role("option",name=value).click()
    def inspect(section,stem):
        check(page,section,folder,stem,prefix)
        for w in (320,390,768,1440):
            page.set_viewport_size(dict(width=w,height=820))
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            small = section.evaluate("""panel=>[...panel.querySelectorAll('summary, button:not([role=checkbox]),label:has([role=checkbox]),input:not([aria-hidden=true])')].filter(e=>{
                const r=e.getBoundingClientRect()
                return r.height && r.width && r.height < (innerWidth<768?44:32)-0.25
            }).map(e=>[e.textContent,e.getBoundingClientRect().height])""")
            assert not small,(w,small)
    number = panel.locator("details").filter(has_text="Номер проекта")
    expect(number.locator("p")).not_to_be_visible()
    number.locator("summary").click()
    expect(number.locator("p")).to_be_visible()
    number.locator("summary").click()
    for tooth in ("11","12","21"):
        select("Зуб "+tooth,"Ручная работа")
    expect(panel).to_contain_text("не указаны нормы расхода")
    select("Зуб 21","Коронка Zr")
    expect(panel.get_by_role("combobox",name="Конструкция · 12")).not_to_be_visible()
    button(panel,"Объединить в мост").click()
    choose(page,"Конструкция · 12","В мост с 11")
    button(panel,"Скрыть настройку моста").click()
    expect(button(panel,"Изменить мост")).to_be_visible()
    select("Мост · 11, 12","Другая подготовка")
    expect(panel).to_contain_text("разные правила общей подготовки")
    consent.check()
    expect(verify).to_be_disabled()
    select("Мост · 11, 12","Коронка Zr")
    expect(consent).not_to_be_checked()
    expect(plan).to_be_visible()
    expect(plan.get_by_text("Артикул ZR-02")).not_to_be_visible()
    expect(verify).to_be_disabled()
    panel.locator("h2").click()
    inspect(panel,"review")
    for role,block in [("tech",panel),("office",None)]:
        if role=="office":
            page = visit("administrator","journal/dental?project="+f["id"])
            block = page.get_by_role("region",name="Сверка проекта")
            expect(button(block,"Перенести в черновик")).to_be_enabled()
            plan = block.locator("details").filter(has_text="Материалы со склада")
        plan.locator("summary").click()
        for label in ("Артикул ZR-02","Артикул A2-15","1,125 г","0,7 мл","11, 12 · Zr","21 · Zr","0,75 г","0,375 г"):
            expect(plan).to_contain_text(label)
        expect(plan.get_by_text("Подготовка на весь наряд")).to_have_count(1)
        inspect(block,role)
        if role=="tech":
            consent.check()
            verify.click()
            expect(page.get_by_text("Результат отправлен",exact=False)).to_be_visible()
    assert not errors and not saved,(errors,saved)
    browser.close()
    print("PASS stock preview for technician and reception, bridge and shared supply, 3 views at 7 widths")


if __name__=="__main__":
    launch(run)
