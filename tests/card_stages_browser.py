"""Ordinary order, assigned technician and a missing scan. Disposable --card-stages peer only."""


def fixture(f):
    from journal_shift import toggle
    from office_attention import create
    from smoke import ORIGIN
    from supply_roles import sign_in
    assert ORIGIN=="https://dental.invalid"
    toggle(f["lab"],False)
    owner=sign_in(f["email"],f["password"])
    assert not owner.session().get("journal")
    # setup() has one crown template with one operation assigned to Техник смены.
    order=create(owner,f,"Коронка из диоксида циркония","2031-02-01")
    owner.request("status",dict(id=order,status="accepted"))
    card=owner.request("order",id=order)
    assert card["status"]=="accepted" and card["planned_production"]
    assert card["source"]=="digital" and card["scan_state"]=="missing" and not card["has_cad_files"]
    task,=card["tasks"]
    assert task["technician_id"] and not task["scan_ready"] and not task["started_at"]
    return {"email":owner},dict(order=order,number=card["number"])


def run(pw,peer,folder):
    from isolated_browser_client import button,expect,session
    f,visit,_,errors,browser=session(pw,peer)
    try:
        page=visit("email","orders/"+f["order"])
        stages=page.locator('ol[aria-label="Этапы наряда"]')
        items=stages.locator(":scope > li")
        team=page.get_by_role("region",name="Исполнители",exact=True)
        scan=page.get_by_role("region",name="Скан наряда",exact=True)
        waiting=button(page,"Ожидает скан")
        change=button(team,"Сменить")
        reference=button(scan,"Указать номер файла")

        def current(index,label):
            expect(items).to_have_count(5)
            expect(items.nth(index)).to_have_attribute("aria-current","step")
            expect(items.nth(index)).to_contain_text(label)
            expect(stages.locator(':scope > li[aria-current="step"]')).to_have_count(1)

        def close(dialog):
            expect(dialog).to_be_visible()
            page.keyboard.press("Escape")
            expect(dialog).to_be_hidden()

        current(1,"Получение скана")
        expect(team).to_contain_text("Техник смены")
        expect(button(scan,"Загрузить скан")).to_be_visible()
        expect(reference).to_be_visible()
        expect(change).to_be_visible()
        waiting.click()
        close(page.get_by_role("dialog",name="Этапы наряда № "+str(f["number"]),exact=True))
        expect(scan.locator("img")).to_have_count(0)
        expect(scan.locator("h2 svg.lucide-scan-line")).to_be_visible()
        expect(waiting.locator("svg:visible")).to_have_count(2)
        assert waiting.evaluate("e=>getComputedStyle(e).borderTopStyle==='solid'")
        expect(items.nth(1).locator("svg.lucide-scan-line")).to_be_visible()
        expect(items.nth(0)).to_have_attribute("data-state","done")
        expect(items.nth(2)).to_have_attribute("data-state","next")
        facts=page.locator("dl.order-facts")
        expect(facts.locator("dt")).to_have_count(6)
        expect(facts.locator('dt svg[aria-hidden="true"]')).to_have_count(6)
        positions=page.locator("table.order-lines")
        page.get_by_role("heading",name="Позиции",exact=True).click()
        for width,height in ((1920,970),(1440,950),(390,844),(320,760),(1024,810)):
            page.set_viewport_size(dict(width=width,height=height))
            page.evaluate("()=>document.fonts.ready")
            expect(waiting).to_be_visible()
            expect(change).to_be_visible()
            expect(reference).to_be_visible()
            current(1,"Получение скана")
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            if width==1920:
                assert facts.bounding_box()["height"]<=51, facts.bounding_box()
            if width==1440:
                assert facts.bounding_box()["height"]<=95, facts.bounding_box()
            assert stages.evaluate("""ol=>{
                const list=[...ol.children], style=i=>getComputedStyle(list[i])
                return list.every((li,i)=>style(i).clipPath.startsWith('polygon(') &&
                    li.scrollWidth<=li.clientWidth+1 && li.offsetTop===list[0].offsetTop) &&
                    new Set([0,1,2].map(i=>style(i).backgroundColor)).size===3
            }"""),width
            expect(scan.locator("h2 svg.lucide-scan-line")).to_be_visible()
            if width<=390:
                expect(page.locator(".flow-caption")).to_have_text("Получение скана · 2 из 5")
            else:
                expect(page.locator(".flow-caption")).to_be_hidden()
                assert items.evaluate_all("""lis=>lis.every(li=>
                    li.querySelector('.flow-label').getBoundingClientRect().width>30 &&
                    li.getBoundingClientRect().height<=62)"""),width
            assert positions.evaluate("el=>el.parentElement.scrollWidth<=el.parentElement.clientWidth+1"),width
            for block in (stages,team,scan,facts):
                expect(block).to_be_visible()
                assert block.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),(width,block)
            page.screenshot(path=folder/f"Dental-stages-{width}.png",full_page=True,animations="disabled")

        change.click()
        dialog=page.get_by_role("dialog")
        close(dialog)
        expect(team).to_contain_text("Техник смены")
        current(1,"Получение скана")
        reference.click()
        expect(dialog).to_be_visible()
        dialog.get_by_role("textbox").fill("SCAN-STD-21")
        button(dialog,"Подтвердить получение файла").click()
        expect(dialog).to_be_hidden()
        current(2,"Изготовление")
        expect(items.nth(1)).to_have_attribute("data-state","done")
        expect(items.nth(2).locator("svg.lucide-wrench")).to_be_visible()
        expect(waiting).to_have_count(0)
        expect(team).to_contain_text("Техник смены")
        assert not errors,errors
        print("PASS order stages: chevrons, scan icon, facts, technician unchanged, file confirmed, manufacturing, 1920/1440/390/320/1024",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
