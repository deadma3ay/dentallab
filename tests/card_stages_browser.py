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
        page=visit("email","orders")
        status=page.locator("table.office-orders [data-order-progress]").first
        expect(status).to_have_text("Принят")
        background="e=>getComputedStyle(e).backgroundColor"
        assert button(page,"Фильтры").evaluate(background)=="rgb(248, 249, 251)"
        assert page.locator('[aria-controls="group-orders"]').evaluate(background)=="rgba(0, 0, 0, 0)"
        widgets=page.get_by_role("region",name="Сводка по нарядам").get_by_role("link")
        expect(widgets).to_have_count(4)
        assert widgets.evaluate_all("a=>a.map(x=>x.hash)") == ["#/orders?status="+key for key in ("active","overdue","work","ready")]
        page.screenshot(path=folder/"Dental-summary-cards.png",animations="disabled")
        palette="e=>{const s=getComputedStyle(e);return [s.color,s.borderColor,s.borderRadius]}"
        colors=status.evaluate(palette)
        page.goto(page.url.split("#")[0]+"#/orders/"+f["order"])
        stages=page.locator('ol[aria-label="Этапы наряда"]')
        items=stages.locator(":scope > li")
        team=page.get_by_role("region",name="Исполнители",exact=True)
        scan=page.get_by_role("region",name="Скан наряда",exact=True)
        waiting=button(page,"Ожидает скан")
        change=button(team,"Сменить")
        reference=button(scan,"Указать номер файла")

        def current(index,label):
            expect(items).to_have_count(10)
            expect(items.nth(index)).to_have_attribute("aria-current","step")
            expect(items.nth(index)).to_contain_text(label)
            expect(stages.locator(':scope > li[aria-current="step"]')).to_have_count(1)

        def close(dialog):
            expect(dialog).to_be_visible()
            page.keyboard.press("Escape")
            expect(dialog).to_be_hidden()

        current(2,"Принят")
        back=page.get_by_role("link",name="Назад",exact=True)
        expect(back).to_have_attribute("data-variant","outline")
        expect(back.locator("svg")).to_have_count(1)
        title=page.locator("h1").first.bounding_box()
        assert abs(back.bounding_box()["x"]-title["x"])<1 and back.bounding_box()["y"]<title["y"]
        expect(team).to_contain_text("Техник смены")
        expect(team.get_by_text("Задание",exact=True)).to_have_count(0)
        expect(button(scan,"Загрузить скан")).to_be_visible()
        expect(reference).to_be_visible()
        expect(change).to_be_visible()
        waiting.click()
        close(page.get_by_role("dialog",name="Этапы наряда № "+str(f["number"]),exact=True))
        expect(scan.locator("img")).to_have_count(0)
        icon=scan.locator("svg.order-scan-icon")
        expect(icon).to_be_visible()
        expect(waiting.locator("svg:visible")).to_have_count(2)
        assert waiting.evaluate(palette)==colors and colors[2]=="6px",colors
        controls=page.locator(".order-status-actions")
        pause=button(controls,"Пауза")
        menu=button(controls,"Действия с нарядом")
        expect(pause).to_have_attribute("title","Пауза")
        expect(pause).to_have_text("")
        expect(pause.locator("svg")).to_be_visible()
        for control in (pause,menu):
            assert control.evaluate(background)=="rgb(255, 255, 255)"
        expect(items.nth(0)).to_have_attribute("data-state","past")
        expect(items.nth(1)).to_have_attribute("data-state","skipped")
        expect(items.nth(2)).to_have_attribute("data-state","active")
        expect(items.nth(9)).to_contain_text("Завершён")
        facts=page.locator("dl.order-facts")
        expect(facts.locator("dt")).to_have_count(5)
        assert all(t.endswith(":") for t in facts.locator("dt").all_inner_texts())
        expect(facts.locator('dt svg[aria-hidden="true"]')).to_have_count(3)
        expect(page.locator("dl.order-fact-extras")).to_contain_text("Филиал")
        positions=page.locator("table.order-lines")
        page.get_by_role("heading",name="Позиции",exact=True).click()
        for width,height in ((1920,970),(1440,950),(1280,800),(390,844),(320,760),(1024,810)):
            page.set_viewport_size(dict(width=width,height=height))
            page.evaluate("()=>document.fonts.ready")
            expect(waiting).to_be_visible()
            expect(change).to_be_visible()
            expect(reference).to_be_visible()
            current(2,"Принят")
            progress=waiting.bounding_box()
            previous=progress
            for control in (pause,menu):
                box=control.bounding_box()
                assert abs(box["y"]-progress["y"])<1 and abs(box["height"]-progress["height"])<1,(width,progress,box)
                assert box["height"]==box["width"] and 4<=box["x"]-previous["x"]-previous["width"]<=12,(width,previous,box)
                previous=box
            controls.screenshot(path=folder/f"Dental-controls-{width}.png",animations="disabled")
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            page.screenshot(path=folder/f"Dental-stages-{width}.png",full_page=True,animations="disabled")
            page.locator(".order-overview").screenshot(path=folder/f"Dental-overview-{width}.png",animations="disabled")
            upload=button(scan,"Загрузить скан")
            first=upload.bounding_box()
            second=reference.bounding_box()
            assert first["x"]+first["width"]<second["x"],(width,first,second)
            assert first["y"]==second["y"] and first["height"]==second["height"],(width,first,second)
            for control in (upload,reference):
                assert control.evaluate("el=>el.scrollWidth<=el.clientWidth+1 && el.scrollHeight<=el.clientHeight+1"),(width,control)
            for line in (scan.locator("h2"),scan.locator("p")):
                assert line.evaluate("el=>el.getBoundingClientRect().height<=parseFloat(getComputedStyle(el).lineHeight)+1"),width
            if width>=1024:
                assert icon.bounding_box()["x"]<scan.locator("h2").bounding_box()["x"]<first["x"]
                assert scan.bounding_box()["height"]<=106,(width,scan.bounding_box())
            if width>=1280:
                assert team.bounding_box()["height"]==scan.bounding_box()["height"]
            assert team.locator("p").evaluate_all("ps=>Math.abs(ps[0].getBoundingClientRect().top-ps[1].getBoundingClientRect().top)<5"),width
            if width>=1440:
                x=positions.locator('td[data-label="Сумма"]').first.evaluate("e=>e.getBoundingClientRect().right-parseFloat(getComputedStyle(e).paddingRight)")
                edge=page.locator('.order-totals dd').first.evaluate("e=>e.getBoundingClientRect().right")
                assert abs(x-edge)<1,(x,edge)
                assert facts.bounding_box()["height"]<=110, facts.bounding_box()
                assert stages.bounding_box()["height"]<=44, stages.bounding_box()
            assert stages.evaluate("""ol=>{
                const list=[...ol.children], style=i=>getComputedStyle(list[i])
                return list.every((li,i)=>style(i).clipPath.startsWith('polygon(') &&
                    li.scrollWidth<=li.clientWidth+1) &&
                    new Set([0,1,2,3].map(i=>style(i).backgroundColor)).size===4
            }"""),width
            expect(icon).to_be_visible()
            assert 36<=icon.bounding_box()["width"]<=(44 if width<=390 else 56)
            if width<=390:
                expect(page.locator(".flow-caption")).to_have_text("Принят · 3 из 10")
            else:
                expect(page.locator(".flow-caption")).to_be_hidden()
                assert items.evaluate_all("""lis=>lis.every(li=>
                    li.querySelector('.flow-label').getBoundingClientRect().width>30 &&
                    li.getBoundingClientRect().height<=44)"""),width
            assert positions.evaluate("el=>el.parentElement.scrollWidth<=el.parentElement.clientWidth+1"),width
            for block in (stages,team,scan,facts):
                expect(block).to_be_visible()
                assert block.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),(width,block)

        pause.click()
        pause_dialog=page.get_by_role("dialog",name="Пауза производства")
        pause_dialog.get_by_role("textbox").fill("Проверка паузы в карточке")
        button(pause_dialog,"Поставить на паузу").click()
        expect(pause_dialog).to_be_hidden()
        resume=button(controls,"Возобновить")
        expect(resume).to_have_text("")
        expect(resume.locator("svg")).to_be_visible()
        expect(button(controls,"На паузе")).to_be_visible()
        resume.click()
        expect(pause).to_be_visible()
        expect(waiting).to_be_visible()
        page.evaluate("()=>Object.defineProperty(navigator,'clipboard',{value:{writeText:async v=>{window.copied=v}}})")
        copy=facts.locator(".order-reference button")
        assert copy.bounding_box()["height"]==facts.locator(".order-priority").bounding_box()["height"]
        assert facts.locator("dd.text-primary").evaluate("e=>getComputedStyle(e).fontVariantNumeric")=="proportional-nums"
        copy.click()
        expect(facts.get_by_role("status")).to_have_text("Скопировано")
        assert page.evaluate("window.copied")==facts.locator(".order-reference > span").first.inner_text()
        change.click()
        dialog=page.get_by_role("dialog")
        close(dialog)
        expect(team).to_contain_text("Техник смены")
        current(2,"Принят")
        reference.click()
        expect(dialog).to_be_visible()
        dialog.get_by_role("textbox").fill("SCAN-STD-21")
        button(dialog,"Подтвердить получение файла").click()
        expect(dialog).to_be_hidden()
        expect(waiting).to_have_count(0)
        expect(items.nth(1)).to_have_attribute("data-state","skipped")
        expect(stages.locator('[aria-current="step"]')).to_have_count(1)
        expect(team).to_contain_text("Техник смены")
        assert not errors,errors
        print("PASS order stages: chevrons, side-by-side scan actions, technician, facts, file confirmed, manufacturing, 1920/1440/1280/390/320/1024",flush=True)
    except Exception:
        print("UI errors",errors,flush=True)
        page.screenshot(path=folder/"Dental-card-failure.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
