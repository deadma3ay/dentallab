"""Run with the --office-intake disposable peer. No real uploads or invoices."""
import re
import os
from isolated_browser_client import session, launch, expect, button, choose
from scan_replacement_browser import mesh

def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    before=bool(os.getenv("DENTAL_BEFORE"))
    try:
        p=visit("email","catalog")
        choose(p,"Цены для","Белая линия")
        row=p.get_by_role("row").filter(has_text="TWO")
        name=row.get_by_text("Коронка из циркония",exact=True)
        name.click()
        if before:
            expect(p.get_by_label("Цена, ₽",exact=True)).to_be_visible()
            print("BEFORE UX-45",p.url,flush=True)
        else:
            d=p.get_by_role("dialog")
            expect(d).to_contain_text("Белая линия")
            expect(d).to_contain_text("Общий прайс")
            for width in (1366,390):
                p.set_viewport_size(dict(width=width,height=820))
                assert d.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
                d.screenshot(path=folder/f"Dental-price-audit-{width}.png")
            price=d.get_by_label("Цена за единицу, ₽",exact=True)
            price.fill("2700")
            button(d,"Сохранить").click()
            expect(row).to_contain_text(re.compile(r"2\s*700,00"))
            name.click()
            price.fill("2800")
            button(d,"Сохранить").click()
            expect(row).to_contain_text(re.compile(r"2\s*800,00"))
            choose(p,"Цены для","Базовый прайс")
            expect(row).to_contain_text(re.compile(r"4\s*500,00"))
            p.set_viewport_size(dict(width=1366,height=850))
            name.click()
            expect(p.get_by_label("Цена, ₽",exact=True)).to_be_visible()
            print("PASS UX-45 clinic only, filter retained and base unchanged",flush=True)
        writes=[]
        reads=[]
        def fail_staff(route):
            reads.append(route.request.url)
            route.fulfill(status=503,json={"error":"Ошибка списка техников"})
        def block_write(route):
            writes.append(route.request.url)
            route.fulfill(status=409,json={"error":"Запись заблокирована тестом"})
        p.route("**/api.php?action=technicians*",fail_staff)
        p.route("**/api.php?action=production-template*",block_write)
        p.reload()
        retry=button(p,"Повторить").first
        expect(retry).to_be_visible()
        for key in ("click","Enter","Space"):
            q=len(reads)
            with p.expect_response(lambda r:"action=technicians" in r.url):
                if key=="click": retry.click()
                else: retry.press(key)
            expect(retry).to_be_visible()
            if before:
                print("BEFORE UX-30",len(reads)-q,"read",len(writes),"writes",flush=True)
                break
            assert len(reads)==q+1 and not writes,(reads,writes)
        if not before: print("PASS UX-30 retry mouse/Enter/Space, no production-template write",flush=True)
        p.context.close()
        p=visit("administrator","orders/new")
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Смирнова")
        p.get_by_label("Срок",exact=True).fill("03022031")
        p.get_by_label("Работа из прайса",exact=True).fill("TWO")
        p.get_by_role("option",name=re.compile("TWO")).click()
        button(p,"11").click()
        choose(p,"Оттенок","A2")
        picker=p.locator('input[type=file]')
        start=button(p,"Принять наряд")
        def file(name,buf):
            return dict(name=name,mimeType="application/octet-stream",buffer=buf)
        valid=file("upper.stl",mesh)
        bad=file("lower.stl",bytes(101*1024*1024))
        picker.set_input_files(valid)
        expect(button(p,"Открыть 3D · upper.stl")).to_be_visible()
        expect(start).to_be_enabled()
        picker.set_input_files(bad)
        expect(p.get_by_text(re.compile("lower.stl.*100 МБ")).first).to_be_visible()
        if before:
            print("BEFORE UX-18 start enabled with omitted scan:",start.is_enabled(),flush=True)
            return
        expect(start).to_have_count(0)
        expect(button(p,"Сохранить заявку")).to_be_enabled()
        expect(p.get_by_text("Принято 1 из 2",exact=False)).to_be_visible()
        for width in (1366,390):
            p.set_viewport_size(dict(width=width,height=820))
            expect(p.get_by_text("Принято 1 из 2",exact=False)).to_be_visible()
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        picker.set_input_files(file("lower.stl",mesh.replace(b"vertex 1",b"vertex 3")))
        expect(start).to_be_enabled()
        button(p,"Убрать lower.stl").click()
        button(p,"Убрать upper.stl").click()
        picker.set_input_files([valid,bad])
        expect(p.get_by_text("Принято 1 из 2",exact=False)).to_be_visible()
        expect(button(p,"Открыть 3D · upper.stl")).to_be_visible()
        expect(start).to_have_count(0)
        expect(button(p,"Сохранить заявку")).to_be_enabled()
        assert not errors and not saved,(errors,saved)
        print("PASS UX-18 separate, retry, remove and mixed selection",flush=True)
    finally:
        browser.close()

if __name__=="__main__":
    launch(run)
