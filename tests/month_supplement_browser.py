"""Use the disposable --month-selection peer with three delivered orders."""
import re
import zipfile
from isolated_browser_client import session,button,expect,choose,launch


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    path="documents/preparation?mode=month&clinic="+f["clinic"]+"&period="+f["period"]
    try:
        p=visit("email",path)
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        rows=p.get_by_role("region",name="Наряды за месяц")
        preview=p.get_by_role("region",name="Предпросмотр комплекта")
        totals=p.get_by_role("region",name="Состав комплекта")
        issue=button(p,"Выпустить комплект")
        prepare=button(p,"Подготовить детализации · 2")
        details=button(p,"Выпустить детализации")
        checkbox=lambda n:rows.get_by_role("checkbox",name="Включить наряд № "+str(n),exact=True)
        expect(prepare).to_have_count(0)
        expect(issue).to_be_enabled()
        checkbox(3).click()
        expect(totals).to_contain_text(re.compile(r"6\s*999,75"))
        with p.expect_response(lambda r:"action=journal-month-issue" in r.url) as reply:
            issue.click()
        issued=reply.value.json()["files"]
        assert [x["kind"] for x in issued]==["invoice","act","act"]
        button(p,"Вернуться к подборке").click()
        expect(prepare).to_be_enabled()
        expect(checkbox(3)).to_be_checked()
        checkbox(3).click()
        expect(issue).to_have_count(0)
        expect(prepare).to_be_enabled()
        p.set_viewport_size(dict(width=320,height=740))
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        prepare.click()
        expect(details).to_be_enabled()
        expect(totals).to_contain_text("Детализации · 2")
        expect(rows.get_by_role("checkbox")).to_have_count(2)
        expect(checkbox(3)).to_have_count(0)
        expect(p.get_by_label("Оплатить до")).to_have_count(0)
        expect(p.get_by_role("checkbox",name="Зачесть свободный аванс клиники")).to_have_count(0)
        button(rows,"Детализация наряда № 2").click()
        expect(preview).to_be_focused()
        expect(preview).to_contain_text("Ким")
        expect(preview).not_to_contain_text("Смирнова")
        expect(preview).to_contain_text("Изготовить коронку")
        expect(preview).to_contain_text("Включено")
        checkbox(2).click()
        expect(totals).to_contain_text("Детализации · 1")
        expect(preview).to_contain_text("Смирнова")
        button(p,"К счетам и актам").click()
        expect(prepare).to_be_enabled()
        expect(checkbox(3)).not_to_be_checked()
        prepare.click()
        expect(details).to_be_enabled()
        expect(checkbox(2)).not_to_be_checked()
        checkbox(1).click()
        expect(p.get_by_text("В подборке нет документов.",exact=False)).to_be_visible()
        expect(details).to_have_count(0)
        button(p,"Вернуть все").click()
        expect(details).to_be_enabled()
        expect(totals).to_contain_text("Детализации · 2")
        for w,h in [(1440,950),(1366,800),(1024,810),(768,1024),(390,844),(320,740)]:
            p.set_viewport_size(dict(width=w,height=h))
            p.evaluate("document.fonts.ready")
            expect(details).to_be_visible()
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            assert rows.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),w
            if w in (1440,390):
                p.evaluate("window.scrollTo(0,0)")
                p.screenshot(path=folder/f"Dental-supplement-{w}.png",animations="disabled",full_page=True)
        print("PASS 2 invoiced, 1 deferred. Independent exclusions, doctor-specific preview, all excluded and restored, six viewports",flush=True)
        p.set_viewport_size(dict(width=1440,height=950))
        choose(p,"Врач","Смирнова")
        button(p,"Подготовить детализации · 1").click()
        expect(details).to_be_enabled()
        expect(rows.get_by_role("checkbox")).to_have_count(1)
        expect(checkbox(1)).to_be_checked()
        choose(p,"Врач","Все врачи")
        expect(prepare).to_be_enabled()
        prepare.click()
        expect(details).to_be_enabled()
        with p.expect_response(lambda r:"action=journal-month-issue" in r.url) as reply:
            details.click()
        cmd=reply.value.request.post_data_json
        assert cmd["details_only"]=="1" and "use_credit" not in cmd and not cmd["pay_due_on"]
        files=reply.value.json()["files"]
        assert len(files)==2 and all(r["kind"]=="detail" and r["source_invoice_id"]==issued[0]["id"] for r in files)
        batch=p.get_by_role("group",name="Выпущенный комплект")
        expect(batch.get_by_role("link",name="№ 1",exact=True)).to_have_attribute("href",re.compile(issued[0]["id"]))
        with p.expect_download(timeout=20000) as event:
            batch.get_by_role("link",name="Скачать ZIP",exact=True).click()
        with zipfile.ZipFile(event.value.path()) as z:
            assert z.namelist()==["detail-1-v1.pdf","detail-2-v1.pdf"] and not z.testzip()
            assert all(z.read(n).startswith(b"%PDF-") for n in z.namelist())
        batch.screenshot(path=folder/"Dental-supplement-ready.png",animations="disabled")
        button(p,"Вернуться к подборке").click()
        expect(issue).to_be_enabled()
        expect(p.get_by_role("button",name=re.compile("^Подготовить детализации"))).to_have_count(0)
        expect(checkbox(3)).to_be_checked()
        expect(rows.get_by_role("link",name=re.compile("^Детализация №"))).to_have_count(2)
        expect(totals).to_contain_text(re.compile(r"9\s*000,00"))
        assert not errors,errors
        print("PASS doctor filter, ZIP with 2 breakdowns and link to original invoice, third order still pending")
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
