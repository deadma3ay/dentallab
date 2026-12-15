"""Disposable --stock-search peer. No message is sent or queued."""
import re
from isolated_browser_client import button,expect,launch,session

def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("email","stock")
        start=p.url
        def step(i):
            stages=p.get_by_role("list",name="Этапы закупки")
            expect(stages.locator("li")).to_have_count(5)
            expect(stages.locator("li").nth(i)).to_have_attribute("aria-current","step")
        cart=p.get_by_role("region",name="Корзина закупки")
        def add(sku,supplier,qty,cost=None):
            row=p.locator("table.stock-register tbody tr").filter(has_text=sku)
            row.get_by_role("button",name=re.compile("Действия")).click()
            p.get_by_role("menuitem",name="Добавить в закупку").click()
            dlg=p.get_by_role("dialog",name="Добавить в закупку")
            combo=dlg.get_by_role("combobox",name="Поставщик")
            expect(combo).to_be_visible()
            assert combo.evaluate("e=>getComputedStyle(e).backgroundColor")=="rgb(255, 255, 255)"
            combo.click()
            p.get_by_role("option",name=supplier,exact=True).click()
            if supplier=="Добавить поставщика":
                dlg.get_by_label("Название поставщика").fill("Керамика QA")
                dlg.get_by_label("Электронная почта").fill("ceramic@example.test")
            dlg.get_by_label(re.compile("Количество,")).fill(qty)
            if cost: dlg.get_by_label(re.compile("Цена за")).fill(cost)
            button(dlg,"Добавить в закупку").click()
            expect(dlg).to_be_hidden()
            expect(cart).to_be_visible()
        add("SYN-ZR","Добавить поставщика","2,5","20")
        add("SYN-G","Керамика QA","1","50")
        add("ZZ-PMM","Склад материалов","2")
        expect(cart).to_contain_text("Запросов счёта — 2")
        p.reload()
        expect(cart).to_be_visible()
        button(cart,"Корзина · 3").click()
        expect(cart).to_contain_text("Керамика QA")
        for width in (320,390,1440):
            p.set_viewport_size(dict(width=width,height=870))
            p.screenshot(path=folder/f"Dental-cart-{width}.png",animations="disabled")
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
        with p.expect_response(lambda r:"action=purchase-prepare" in r.url) as reply:
            button(cart,"Создать закупку").click()
        assert reply.value.ok,reply.value.json()
        first,second=reply.value.json()["requests"]
        step(0)
        expect(p.get_by_role("table",name="Позиции закупочного листа").locator("tbody tr")).to_have_count(2)
        group=p.get_by_role("region",name="Запросы из корзины")
        expect(group.get_by_role("link")).to_have_count(2)
        mail=p.locator('[aria-label="Запрос счёта"]')
        expect(mail).not_to_contain_text("[DL-")
        expect(mail).not_to_contain_text("Заготовка ПММА")
        expect(mail).to_contain_text("Гипс")
        expect(mail.get_by_role('link',name="Открыть в почте")).to_have_attribute("href",re.compile(r"^mailto:ceramic@example\.test\?"))
        for width in (320,390,1440):
            p.set_viewport_size(dict(width=width,height=900))
            p.screenshot(path=folder/f"Dental-request-{width}.png",animations="disabled")
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
        group.get_by_role("link").nth(1).click()
        expect(mail).to_contain_text("Заготовка ПММА")
        expect(mail).not_to_contain_text("Гипс")
        expect(p.get_by_role("table",name="Позиции закупочного листа").locator("tbody tr")).to_have_count(1)
        group.get_by_role("link").first.click()
        expect(mail).to_contain_text("Гипс")
        button(mail,"Отметить отправку").click()
        step(1)
        p.get_by_label("Номер входящего счёта").fill("TEST-17")
        p.get_by_label("Дата счёта").fill("10.12.2026")
        p.get_by_label("Дата счёта").press("Tab")
        p.locator('input[name="invoice_pdf"]').set_input_files(dict(name="demo.pdf",mimeType="application/pdf",buffer=b"%PDF-1.4\n%%EOF"))
        button(p,"Сохранить входящий счёт").click()
        step(2)
        expect(p.get_by_role("link",name="Скачать оригинал PDF")).to_be_visible()
        p.get_by_label("Платёжное поручение").fill("TEST-18")
        button(p,"Отметить оплату").click()
        step(3)
        expect(p.get_by_role("region",name="Проверка поставки")).to_be_visible()
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(p.get_by_role("region",name="Закупочные листы").locator("tbody tr")).to_have_count(2)
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(p.locator("table.stock-register")).to_be_visible()
        expect(cart).to_have_count(0)
        p.goto(start.replace("#/stock","#/production"))
        reload=button(p,"Обновить задания")
        columns=button(p,"Столбцы")
        expect(columns).to_be_visible()
        assert abs(columns.bounding_box()["y"]-reload.bounding_box()["y"])<1
        assert reload.evaluate("el=>!!el.parentElement.querySelector('[data-production-columns]')")
        assert not errors,errors
        print("PASS purchase cart, 3 items, two suppliers, clean subject, manual PDF, payment, stock return, production controls",flush=True)
    finally:
        browser.close()

if __name__=="__main__":
    launch(run)
