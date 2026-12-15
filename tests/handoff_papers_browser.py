"""Use the disposable --row-actions peer for both order documents and New document."""
import json
import re


def run(pw,peer,folder):
    from isolated_browser_client import session,button,expect,read_peer
    f,visit,_,errors,browser=session(pw,peer)

    def state(step="read"):
        print(json.dumps({"simulation":step}),file=peer.stdin,flush=True)
        return read_peer(peer)

    def verify(paper,recipient,tooth):
        expect(paper).to_contain_text("Представитель "+recipient)
        expect(paper).to_contain_text("Коронка ZrO₂ · "+tooth)
        expect(paper).to_contain_text(re.compile(r"4\s*500,00"))
        expect(paper.locator(".document-lines tbody tr")).to_have_count(1)

    try:
        path="orders/"+f["order"]+"?tab=docs"
        create="documents/new?order="+f["order"]
        p=visit("administrator","orders?status=attention")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        actions=button(p,"Действия заказа № "+str(f["number"]))
        missing=p.get_by_role("menuitem",name="Оформить акт",exact=True)
        actions.click()
        # The second product is ready, so handoff is the priority. Papers are still available.
        p.get_by_role("menuitem",name="Документы заказа",exact=True).click()
        expect(p.get_by_role("tab",name="Документы",exact=True)).to_have_attribute("aria-selected","true")
        acts=p.get_by_role("region",name="Акты сдачи")
        draft=p.get_by_role("complementary",name="Предпросмотр")
        preview=button(acts,"Предпросмотр акта")
        expect(acts).to_contain_text("Представитель А")
        expect(acts).not_to_contain_text("Коронка ZrO₂ · 12")
        expect(p.get_by_label("Оплатить до")).to_have_count(0)
        verify(draft,"А","11")
        assert state()==dict(balance=450000,issued=1,documents=[])
        p.goto(p.url.split("#")[0]+"#/"+create)
        verify(draft,"А","11")
        for width in (1366,390,1440):
            p.set_viewport_size(dict(width=width,height=900))
            expect(preview).to_be_visible()
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            if width==390:
                preview.click()
                dialog=p.get_by_role("dialog",name="Проверка перед выпуском")
                verify(dialog,"А","11")
                button(dialog,"Вернуться к форме").click()
                expect(dialog).to_have_count(0)
        print("PASS partial receipt on both screens, 390px modal and inline act, no premature invoice",flush=True)
        assert state("finish")==dict(balance=900000,issued=2,documents=[])
        p.reload()
        expect(preview).to_have_count(2)
        expect(draft).to_contain_text(re.compile(r"9\s*000,00"))
        expect(p.get_by_role("checkbox",name="Выпустить акт")).to_have_count(0)
        preview.last.click()
        verify(draft,"Б","12")
        preview.first.click()
        verify(draft,"А","11")
        button(p,"Вернуться к счёту").click()
        expect(draft).to_contain_text(re.compile(r"9\s*000,00"))
        preview.first.click()
        verify(draft,"А","11")
        expect(button(draft,"Выпустить документ")).to_be_in_viewport()
        p.screenshot(path=folder/"Dental-handoff-wide.png",animations="disabled")
        assert state()["documents"]==[]
        button(draft,"Выпустить документ").click()
        verify(p.locator(".print-document"),"А","11")
        assert state()==dict(balance=900000,issued=2,documents=["act"])
        p.goto(p.url.split("#")[0]+"#/orders?status=attention")
        actions.click()
        missing.click()
        expect(acts.get_by_role("link",name="Акт № 1")).to_be_visible()
        expect(preview).to_have_count(1)
        verify(draft,"Б","12")
        p.set_viewport_size(dict(width=390,height=844))
        expect(draft).to_have_count(0)
        preview.click()
        dialog=p.get_by_role("dialog",name="Проверка перед выпуском")
        verify(dialog,"Б","12")
        expect(button(dialog,"Выпустить документ")).to_be_in_viewport()
        expect(dialog.get_by_text("Получатель Представитель Б",exact=False)).to_be_in_viewport()
        p.screenshot(path=folder/"Dental-handoff-mobile.png",animations="disabled")
        button(dialog,"Выпустить документ").click()
        verify(p.locator(".print-document"),"Б","12")
        assert state()==dict(balance=900000,issued=2,documents=["act","act"])
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(acts.get_by_role("link",name=re.compile("Акт №"))).to_have_count(2)
        expect(preview).to_have_count(0)
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(p.get_by_role("tab",name="Нужно действие")).to_have_attribute("aria-selected","true")
        expect(p.get_by_text("Сейчас от вас ничего не требуется",exact=True)).to_be_visible()
        expect(actions).to_have_count(0)
        # A closed menu would hide the action even if the order still offered it.
        p.get_by_role("tab",name="Все",exact=True).click()
        actions.click()
        expect(p.get_by_role("menuitem",name="Документы заказа",exact=True)).to_be_visible()
        expect(missing).to_have_count(0)
        assert not errors,errors
        print("PASS two distinct acts from two screens, 4500 each, 9000 unchanged, issued links only",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
