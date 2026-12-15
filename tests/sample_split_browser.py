"""One pickup, mixed case, stale screen and independent confirmation of custody."""
import re
from isolated_browser_client import button, check, expect, launch, session


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    def open_form(who):
        p=visit(who,"logistics/"+f["pickup"])
        button(p,"Связать с нарядом").click()
        dialog=p.get_by_role("dialog",name="Распределить места")
        expect(dialog.get_by_text("Место 1 · Слепок для 11")).to_be_visible()
        return p,dialog
    def select(dialog,place,order):
        field=dialog.get_by_role("combobox",name="Наряд для места "+str(place))
        field.click()
        label=re.compile("^№ "+str(order)+" ·")
        option=dialog.page.get_by_role("option",name=label)
        expect(option).to_be_visible()
        field.fill("№ "+str(order))
        option.click()
        expect(field).to_have_value(label)
    def mark(dialog,place,tooth):
        dialog.get_by_role("checkbox",name=re.compile("^Место "+str(place)+" · "+str(tooth)+" ·")).click()
    def confirm(panel):
        return button(panel,"Подтвердить привязку")
    p=None
    try:
        other,stale=open_form("owner")
        print("UI",other.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        select(stale,2,2)
        expect(confirm(stale)).to_be_enabled()
        p,dialog=open_form("admin")
        expect(confirm(dialog)).to_be_disabled()
        select(dialog,1,1)
        expect(dialog.get_by_role("checkbox")).to_have_count(2)
        mark(dialog,1,11)
        expect(confirm(dialog)).to_be_disabled()
        expect(dialog.get_by_text(re.compile("Нужны образцы.*12"))).to_be_visible()
        search=dialog.get_by_label("Найти наряд",exact=True)
        search.fill("№ 2")
        select(dialog,2,2)
        expect(dialog.get_by_text(re.compile("21 · Коронка"))).to_be_visible()
        search.fill("")
        select(dialog,3,1)
        mark(dialog,3,12)
        expect(dialog.get_by_text("Выбрано мест 3 из 3 · нарядов 2")).to_be_visible()
        expect(confirm(dialog)).to_be_enabled()
        dialog.locator("[data-sample-places]").evaluate("el=>el.scrollTop=0")
        for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(320,640),(360,800),(390,844)]:
            p.set_viewport_size(dict(width=w,height=h))
            dialog.evaluate("""async el => {
                await document.fonts.ready
                await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)))
                await Promise.allSettled(el.getAnimations({subtree:true})
                    .filter(a=>a.effect.getTiming().iterations!==Infinity).map(a=>a.finished))
            }""")
            expect(confirm(dialog)).to_be_in_viewport(ratio=0.99)
            assert abs(confirm(dialog).bounding_box()["x"]-dialog.locator('[data-slot="dialog-title"]').bounding_box()["x"])<1,w
            assert dialog.locator("[data-sample-places]").evaluate("el=>el.clientHeight>80 && el.scrollWidth<=el.clientWidth+1"),w
            assert dialog.get_by_role("combobox").evaluate_all("""buttons=>buttons.length===3&&buttons.every(b=>
                b.getBoundingClientRect().right<=b.closest("section").getBoundingClientRect().right)"""),w
            if w==360:
                dialog.screenshot(path=str(folder/"Dental-sample-split-narrow.png"))
        check(p,dialog,folder,"mapping","sample-split")
        confirm(dialog).click()
        expect(dialog).to_have_count(0)
        expect(button(p,"Связать с нарядом")).to_have_count(0)
        p.reload()
        links=p.get_by_role("link",name=re.compile("Место [123] .*Наряд №"))
        expect(links).to_have_count(3)
        for n,(number,tooth) in enumerate([(1,11),(2,21),(1,12)]):
            expect(links.nth(n)).to_contain_text("Наряд № "+str(number))
            expect(links.nth(n)).to_contain_text(str(tooth))
        check(p,links.first.locator(".."),folder,"linked","sample-split")
        confirm(stale).click()
        expect(button(stale,"Обновить список мест")).to_be_visible()
        button(stale,"Обновить список мест").click()
        expect(stale.get_by_text(re.compile("Свободных мест нет"))).to_be_visible()
        expect(confirm(stale)).to_be_disabled()
        assert len(saved)==1 and saved[0][0:2]==("admin","journal-sample-distribute") and saved[0][2]["remaining"]==0,saved
        assert not errors,errors
        print("PASS split UI: 3 boxes, 2 orders, physical items only, incomplete blocked, search, one submit, durable links, stale owner reload, seven widths for the dialog")
    except Exception:
        if p:
            print("Browser failure",p.url,errors,p.locator("body").inner_text()[-1050:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
