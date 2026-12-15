"""Interrupt an order, accept a rush job, then resume in two real browser tabs."""


def fixture():
    from datetime import datetime,timedelta
    from zoneinfo import ZoneInfo
    from journal_shift import setup
    from supply_roles import sign_in
    f=setup()
    due=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()+timedelta(days=3)).isoformat()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
    pickup=users["administrator"].request("logistics-new",dict(clinic=f["clinic"],branch=f["branch"],kind="pickup",
        visit_date=due,window_from="14:00",window_to="15:00",contact="Стойка"))["id"]
    return users,dict(due=due,pickup=pickup,clinic=f["clinic"],branch=f["branch"],doctor=f["doctors"][0])


def run(pw,peer,folder):
    import re
    from draft_tabs_browser import open_drafts,resume_back
    from isolated_browser_client import session,button,add,expect,ORIGIN,choose
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","journal")
    p.set_viewport_size(dict(width=1366,height=768))
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    pattern=re.compile(r"#/journal/new\?draft=[0-9a-f-]{36}$")
    def field(name):
        return p.get_by_label(name,exact=True)
    def enter(name,teeth,shade):
        field("Клиника").fill(name)
        expect(p.get_by_role("option")).to_have_count(1)
        field("Клиника").press("Enter")
        expect(p.get_by_role("combobox",name="Врач",exact=True)).to_have_value(re.compile(re.escape(name)))
        field("Срок").fill(f["due"])
        if name=="Смирнова":
            expect(field("Зубы FDI")).to_have_count(0)
            work=field("Работа из прайса")
            work.click()
            work.press_sequentially("корон",delay=85)
            result=p.get_by_role("listbox",name="Варианты · Работа из прайса")
            expect(result).to_contain_text("Коронка ZrO₂")
            if result.get_by_role("option").count()==1:
                work.press("Enter")
            else:
                result.get_by_role("option",name=re.compile("Коронка ZrO₂")).first.click()
            expect(result).to_have_count(0)
            expect(field("Зубы FDI")).to_be_visible()
        else:
            add(p,"Коронка ZrO₂","Выбрать")
        field("Оттенок").fill(shade)
        field("Зубы FDI").fill(teeth)
        expect(button(p,"Принять наряд")).to_be_enabled()
        expect(button(p,"Отложить и начать новый")).to_be_enabled()
        p.wait_for_url(pattern)
        return p.url
    def capture(name,width=1366):
        p.set_viewport_size(dict(width=width,height=768 if width>400 else 844))
        p.evaluate("()=>document.fonts.ready")
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),(name,width)
        if panel.count():
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),(name,width)
        p.screenshot(path=folder/("Dental-journal-multi-draft-"+name+".png"),animations="disabled")
    def drafts():
        button(p,"Мои черновики").click()
        expect(panel).to_be_visible()
    panel=p.get_by_role("dialog",name="Мои черновики")
    try:
        p.get_by_role("link",name="Новый наряд",exact=True).click()
        first=enter("Смирнова","11 12","A2")
        expect(p.get_by_role("link",name="Полная форма заказа")).to_have_count(0)
        button(p,"Дополнительно").click()
        field("Название заказа").fill("Две коронки A2")
        choose(p,"Приоритет","Срочный")
        button(p,"Дополнительно").click()
        assert p.url==first
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(button(p,"Принять наряд")).to_be_enabled()
        p.evaluate("window.scrollTo(0,0)")
        capture("first")
        button(p,"Отложить и начать новый").click()
        urgent=enter("Ким","21","B1")
        assert urgent!=first
        drafts()
        expect(panel).to_contain_text("Смирнова")
        expect(panel).to_contain_text("Ким")
        expect(panel).to_contain_text("11, 12")
        expect(panel).to_contain_text("Центральный")
        expect(panel.get_by_role("link",name="Продолжить")).to_have_count(1)
        capture("list")
        capture("narrow",320)
        capture("mobile",390)
        p.keyboard.press("Escape")
        expect(field("Зубы FDI")).to_have_value("21")
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/journal/[0-9a-f-]{36}$"))
        expect(p.get_by_role("dialog")).to_contain_text("Ким")
        assert len(saved)==1
        p.goto(ORIGIN+"/#/journal")
        table=open_drafts(p,1)
        expect(table).to_contain_text("Смирнова")
        expect(table).not_to_contain_text("Ким")
        table.get_by_role("link",name="Продолжить",exact=True).click()
        p.wait_for_url(first)
        expect(field("Название заказа")).to_have_value("Две коронки A2")
        resume_back(p)
        expect(field("Приоритет")).to_have_value("Срочный")
        print("PASS inline details, same draft, restored title, priority, FDI, date, doctor and shade")
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(field("Срок")).to_have_value(".".join(reversed(f["due"].split("-"))))
        expect(field("Оттенок")).to_have_value("A2")
        expect(button(p,"Принять наряд")).to_be_enabled()
        print("PASS urgent order accepted once, first resumed with doctor, date, FDI and shade, 1366/390/320",flush=True)
        other=visit("administrator",first.split("#/")[1])
        expect(button(other,"Принять наряд")).to_be_enabled()
        field("Оттенок").fill("A3")
        expect(p.get_by_text(re.compile("Черновик сохранён"))).to_be_visible()
        other.get_by_label("Оттенок",exact=True).fill("C1")
        expect(other.get_by_text("Черновик изменён",exact=False)).to_be_visible()
        expect(other.get_by_label("Оттенок",exact=True)).to_have_value("C1")
        expect(button(other,"Принять наряд")).to_be_disabled()
        button(other,"Отбросить мой ввод и загрузить сохранённое").click()
        expect(other.get_by_label("Оттенок",exact=True)).to_have_value("A3")
        other.context.close()
        p.goto(urgent)
        expect(p.get_by_text("Черновик недоступен",exact=False)).to_be_visible()
        pickup=ORIGIN+"/#/journal/new?pickup="+f["pickup"]+"&clinic="+f["clinic"]+"&branch="+f["branch"]+"&doctor="+f["doctor"]
        p.goto(pickup)
        field("Срок").fill(f["due"])
        expect(button(p,"Удалить черновик")).to_be_enabled()
        p.wait_for_url(pattern)
        linked=p.url
        assert linked not in [first,urgent]
        p.goto(ORIGIN+"/#/journal")
        table=open_drafts(p,2)
        expect(table.get_by_role("link",name="Заявка на забор")).to_have_attribute("href","#/logistics/"+f["pickup"])
        capture("pickup")
        p.goto(pickup)
        p.wait_for_url(linked)
        expect(field("Срок")).to_have_value(".".join(reversed(f["due"].split("-"))))
        button(p,"Удалить черновик").click()
        button(p.get_by_role("dialog"),"Удалить").click()
        expect(field("Клиника")).to_be_visible()
        drafts()
        expect(panel.get_by_role("link",name="Продолжить")).to_have_count(1)
        panel.get_by_role("link",name="Продолжить").click()
        expect(field("Оттенок")).to_have_value("A3")
        expect(field("Зубы FDI")).to_have_value("11 12")
        assert len(saved)==1 and not errors,(saved,errors)
        print("PASS concurrent edit refused, original restored, consumed id closed, pickup shortcut reused, selective discard")
    except Exception:
        capture("failure")
        print(p.url,errors,p.locator("body").inner_text()[-600:],flush=True)
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
