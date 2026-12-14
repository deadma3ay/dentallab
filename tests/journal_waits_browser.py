"""Filter pending issues in the real journal. All API traffic goes to the test peer."""
import json
import re
from isolated_browser_client import button, check, expect, launch, read_peer, session


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    def menu(p):
        return p.get_by_role("button",name=re.compile("^Ожидания · "))
    def choose(p,label):
        menu(p).click()
        p.get_by_role("menuitemradio",name=label,exact=True).click()
        expect(menu(p)).to_have_accessible_name("Ожидания · "+label)
    def registry(p):
        return p.locator("section.journal-list")
    def open_order(p,key):
        p.locator('a[data-journal-id="'+f[key]+'"]:visible').click()
        d=p.get_by_role("dialog")
        expect(d.get_by_text("История ожидания",exact=False)).to_be_visible()
        return d
    try:
        p=visit("email","journal")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        expect(p.get_by_role("row")).to_have_count(3)
        expect(p.get_by_role("row").nth(1)).to_contain_text("Нехватка материала")
        expect(p.get_by_role("row").nth(1)).to_contain_text("Олег · замещает Елена")
        expect(p.get_by_role("row").nth(2)).to_contain_text("Анна")
        check(p,registry(p),folder,"queue","journal-waits")
        choose(p,"Срок истёк")
        expect(p.get_by_role("row")).to_have_count(2)
        choose(p,"Моя ответственность")
        expect(p.get_by_role("row").nth(1)).to_contain_text("Нехватка материала")
        p.reload()
        expect(menu(p)).to_have_accessible_name("Ожидания · Моя ответственность")
        card=open_order(p,"stock")
        expect(card.get_by_text("Цирконий · не хватает 1,5 г",exact=True)).to_be_visible()
        card.locator("summary").filter(has_text="История ожидания").click()
        expect(card.get_by_text("При открытии · Цирконий · не хватает 2,5 г",exact=False)).to_be_visible()
        check(p,card,folder,"history","journal-waits")
        card.locator("summary").filter(has_text="Резерв и замены по заданиям").click()
        expect(card.get_by_text("резерв 1 из 2,5 г",exact=False)).to_be_visible()
        expect(button(card,"Изменить материал")).to_be_visible()
        staff=visit("administrator","journal")
        choose(staff,"Моя ответственность")
        expect(staff.get_by_role("row")).to_have_count(2)
        expect(staff.get_by_role("row").nth(1)).to_contain_text("Ждём ответ врача")
        choose(staff,"Нехватка материала")
        sheet=open_order(staff,"stock")
        expect(sheet.get_by_text("Проверить поставку и резерв",exact=True)).to_be_visible()
        expect(sheet.get_by_text("не хватает 1,5 г",exact=False)).to_have_count(0)
        expect(sheet.locator('a[href^="#/stock/"]')).to_have_count(0)
        staff.keyboard.press("Escape")
        expect(sheet).to_have_count(0)
        staff.set_viewport_size(dict(width=360,height=800))
        choose(staff,"Ответ врача")
        expect(registry(staff).get_by_text("Ждём ответ врача",exact=True).last).to_be_visible()
        print(json.dumps({"simulation":"receive"}),file=peer.stdin,flush=True)
        assert read_peer(peer)["ready"]
        p.reload()
        history=p.get_by_role("dialog")
        history.locator("summary").filter(has_text="История ожидания").click()
        expect(history.get_by_text("Ожидание завершено",exact=False)).to_be_visible()
        p.keyboard.press("Escape")
        expect(p.get_by_text("Нарядов по этим условиям нет")).to_be_visible()
        button(p,"Сбросить").click()
        expect(p.get_by_role("row")).to_have_count(3)
        expect(p.get_by_text("Нехватка материала",exact=True)).to_have_count(0)
        assert not errors,errors
        print("PASS journal waits, lead/backup scopes, overdue first, saved filter, phone, current and historic stock, no admin leak, receipt closes wait")
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
