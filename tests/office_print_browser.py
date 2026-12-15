"""Print the working copy from the standard list. Disposable --office-print peer only."""
import re


def run(pw,peer,folder):
    from isolated_browser_client import session,button,expect
    f,visit,_,errors,browser=session(pw,peer)
    try:
        assert f["standard"]
        from base64 import b64decode
        pdf=b64decode(f["pdf"],validate=True)
        assert pdf.startswith(b"%PDF-") and re.fullmatch(r"DL-[A-F0-9]{12}",f["code"])
        (folder/"Dental-issued-office.pdf").write_bytes(pdf)
        for role in ("administrator","email"):
            p=visit(role,"")
            print("UI",role,p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
            rows=p.get_by_role("table",name="Заказы")
            expect(rows.get_by_role("link",name=re.compile("Коронки для теста"))).to_be_visible()
            expect(rows.get_by_role("button",name=re.compile("Напечатать наряд"))).to_have_count(0)
            expect(rows.get_by_role("button",name=re.compile("^Действия заказа № "))).to_have_count(2)
            menu=p.get_by_role("menu")
            print_action=menu.get_by_role("menuitem",name="Напечатать наряд",exact=True)
            pending=rows.get_by_role("row").filter(has=p.get_by_role("link",name=re.compile("Заказ другой клиники")))
            button(pending,"Действия заказа № 2").click()
            expect(menu).to_be_visible()
            expect(menu.get_by_role("menuitem",name=re.compile("Напечатать наряд"))).to_have_count(0)
            p.keyboard.press("Escape")
            expect(menu).to_have_count(0)
            target=rows.get_by_role("row").filter(has=p.get_by_role("link",name=re.compile("Коронки для теста")))
            stage=target.locator(".office-status")
            expect(stage.get_by_text("Принят",exact=True)).to_be_visible()
            stage.locator("[data-order-progress]").click()
            expect(p.get_by_role("dialog").locator('[aria-current="step"]')).to_contain_text("Нужен план")
            expect(p.get_by_role("dialog").get_by_text("Ждём скан",exact=True)).to_be_visible()
            p.keyboard.press("Escape")
            expect(p.get_by_role("dialog")).to_have_count(0)
            trigger=button(target,"Действия заказа № 1")
            expect(trigger).to_be_visible()
            p.evaluate("()=>{window.calls=0;window.print=()=>{window.calls+=1}}")
            writes=[]
            p.on("request",lambda r:writes.append(r.url) if r.method=="POST" else None)
            for index in (1,2):
                trigger.click()
                expect(print_action).to_be_visible()
                with p.expect_response(lambda r:"action=document-preview" in r.url) as reply:
                    print_action.click()
                assert reply.value.ok and "copy=1" in reply.value.url and reply.value.json()["issued"]["revision"]==1
                assert not any(key in reply.value.text() for key in ["unit_price","payment","balance","billing_rate"])
                p.wait_for_function("n=>window.calls===n",arg=index)
                printed=p.locator("body > .single-paper")
                p.emulate_media(media="print")
                expect(printed).to_be_visible()
                for text in ("Проверить контактные точки","Схема FDI","Цирконий","SYN-001","A2","Номер работы в клинике","Код наряда",f["code"]):
                    expect(printed).to_contain_text(text)
                assert sorted(printed.locator("td.font-bold").all_text_contents())==["11","12"]
                expect(printed.locator("svg title")).to_have_text("Бирка "+f["code"])
                assert "₽" not in p.locator("body").inner_text()
                if index==1 and role=="administrator":
                    p.pdf(prefer_css_page_size=True,print_background=True,path=folder/"Dental-row-office.pdf")
                p.emulate_media(media="screen")
                p.evaluate("window.dispatchEvent(new Event('afterprint'))")
                expect(printed).to_have_count(0)
                expect(trigger).to_be_focused()
            assert not writes,writes
            trigger.click()
            p.get_by_role("menuitem",name="Документы заказа").click()
            expect(p.get_by_role("tab",name="Документы")).to_have_attribute("aria-selected","true")
            paper=p.get_by_role("region",name="Реестр документов").get_by_role("button",name=re.compile("^Заказ-наряд №"))
            expect(paper).to_be_visible()
            paper.click()
            expect(p.get_by_role("dialog",name=re.compile("^Заказ-наряд №"))).to_be_visible()
            p.keyboard.press("Escape")
            print("PASS",role,"accepted only, twice read-only, QR, FDI 11+12, note, document link, revision 1",flush=True)
        assert not errors,errors
        print("PASS no copy before acceptance, technician forbidden, immutable preview",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
