"""Monthly selection and issue on the real isolated API. Use --month-selection only."""
import re
import zipfile
from isolated_browser_client import session,button,expect,choose,launch


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    path="documents/preparation?mode=month&clinic="+f["clinic"]+"&period="+f["period"]
    add="Добавить детализации к новым счетам"
    credit="Зачесть свободный аванс клиники"
    try:
        p=visit("email","journal")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        p.set_viewport_size(dict(width=1440,height=950))
        p.get_by_role("tab",name="Нужно действие").click()
        month_links=p.get_by_role("link",name=re.compile("^В счёт за "))
        expect(month_links).to_have_count(3)
        expect(p.get_by_role("link",name="Нужен акт",exact=True)).to_have_count(3)
        expect(month_links.first).to_have_attribute("href","#/"+path+"&from=%23%2Fjournal")
        month_links.first.click()
        expect(p.get_by_role("heading",name="Документы за месяц")).to_be_visible()
        expect(p.get_by_role("link",name="Назад",exact=True)).to_have_attribute("href","#/journal")
        rows=p.get_by_role("region",name="Наряды за месяц")
        preview=p.get_by_role("region",name="Предпросмотр комплекта")
        totals=p.get_by_role("region",name="Состав комплекта")
        issue=button(p,"Выпустить комплект")
        checkbox=lambda n:rows.get_by_role("checkbox",name="Включить наряд № "+str(n),exact=True)
        def ready(text):
            expect(issue).to_be_enabled()
            expect(totals).to_contain_text(re.compile(text))
        def capture(name):
            p.evaluate("window.scrollTo(0,0)")
            p.screenshot(path=folder/("Dental-month-selection-"+name+".png"),animations="disabled",full_page=True)

        ready(r"15\s*999,75")
        month=p.get_by_label("Месяц",exact=True)
        expect(month).to_have_value(".".join(reversed(f["period"].split("-"))))
        month.click()
        cal=p.get_by_role("dialog",name="Календарь")
        expect(button(cal,"Сентябрь")).to_be_visible()
        cal.screenshot(path=folder/"Dental-months.png")
        button(cal,"Следующий год").click()
        button(cal,"Предыдущий год").click()
        month.press("Escape")
        expect(cal).to_have_count(0)
        expect(rows.get_by_role("checkbox")).to_have_count(3)
        p.get_by_role("checkbox",name=add).click()
        ready("Детализации · 3")
        p.get_by_label("Оплатить до").fill(f["day"])
        with p.expect_response(lambda r:"action=journal-month-documents" in r.url and r.request.method=="POST") as response:
            checkbox(2).click()
        plan=response.value.json()
        assert response.value.ok and plan["invoices"]==1 and plan["details"]==2 and plan["acts"]==2
        assert (plan["total"],plan["advance"],plan["balance"])==(1800000,1100025,699975)
        ready(r"6\s*999,75")
        expect(checkbox(2)).not_to_be_checked()
        expect(p.get_by_label("Оплатить до")).to_have_value(".".join(reversed(f["day"].split("-"))))
        expect(preview).to_contain_text("Оплатить до")
        capture("preview")
        button(rows,"Детализация наряда № 3").click()
        expect(preview).to_be_focused()
        expect(preview).to_contain_text("Заказ № 3")
        p.get_by_role("button",name=re.compile("Акт по наряду № 3")).click()
        expect(preview).to_contain_text("Тестовый получатель")
        button(rows,"Счёт по наряду № 1").click()
        expect(preview).to_contain_text("Оплатить до")
        expect(button(rows,"Детализация наряда № 2")).to_have_count(0)
        p.get_by_role("combobox",name="Документ",exact=True).click()
        option=p.get_by_role("option",name=re.compile("Детализация · наряд № 1"))
        expect(p.get_by_role("option")).to_have_count(5)
        option.click()
        expect(preview).to_contain_text("Изготовить коронку")
        expect(preview).to_contain_text("Включено")
        expect(preview).to_contain_text("Смирнова")
        expect(preview).not_to_contain_text("Ким")
        for w,h in [(1440,950),(1366,768),(1024,810),(768,1024),(390,844),(320,700)]:
            p.set_viewport_size(dict(width=w,height=h))
            p.evaluate("()=>document.fonts.ready")
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            assert rows.evaluate("el=>Array.from(el.querySelectorAll('div[data-slot=table-container]')).every(node=>node.scrollWidth<=node.clientWidth+1)"),w
            if w in (1440,390):
                capture("detail-"+str(w))
        button(rows,"Детализация наряда № 3").click()
        expect(preview).to_contain_text("Заказ № 3")
        expect(preview).to_be_in_viewport()
        p.set_viewport_size(dict(width=1440,height=950))
        checkbox(3).click()
        ready(r"9\s*000,00")
        checkbox(1).click()
        expect(p.get_by_text("В подборке нет документов.",exact=False)).to_be_visible()
        expect(issue).to_have_count(0)
        button(p,"Вернуть все").click()
        ready(r"15\s*999,75")
        checkbox(2).click()
        ready("Детализации · 2")
        choose(p,"Врач","Смирнова")
        expect(rows.get_by_role("checkbox")).to_have_count(2)
        expect(checkbox(2)).to_have_count(0)
        expect(p.get_by_role("checkbox",name=credit)).to_have_count(0)
        expect(button(p,"Вернуть все")).to_have_count(0)
        ready(r"18\s*000,00")
        choose(p,"Врач","Все врачи")
        ready(r"15\s*999,75")
        expect(checkbox(2)).to_be_checked()
        expect(p.get_by_role("checkbox",name=add)).not_to_be_checked()
        p.get_by_role("checkbox",name=add).click()
        ready("Детализации · 3")
        checkbox(2).click()
        ready(r"6\s*999,75")
        with p.expect_response(lambda r:"action=journal-month-issue" in r.url) as reply:
            issue.click()
        assert reply.value.ok and len(reply.value.json()["files"])==5
        assert reply.value.request.post_data_json["exclude"]==f["orders"][1:2]
        expect(p.get_by_role("link",name="Скачать ZIP")).to_be_visible()
        expect(p.get_by_role("link",name=re.compile("Детализация №"))).to_have_count(2)
        capture("issued")
        button(p,"Вернуться к подборке").click()
        ready(r"9\s*000,00")
        expect(rows.get_by_role("checkbox")).to_have_count(1)
        expect(checkbox(2)).to_be_checked()
        expect(rows.get_by_role("link",name=re.compile("Детализация №"))).to_have_count(2)
        p.goto(p.url.split("#")[0]+"#/journal")
        p.get_by_role("tab",name="Все",exact=True).click()
        document=p.get_by_role("link",name=re.compile("^Счёт № "))
        for w,h in [(1440,950),(1024,810),(390,844),(320,780)]:
            p.set_viewport_size(dict(width=w,height=h))
            expect(document).to_have_count(2)
            assert document.first.get_attribute("href")==document.last.get_attribute("href")
            expect(month_links).to_have_count(1)
            expect(p.get_by_role("link",name="Акт готов",exact=True)).to_have_count(2)
            expect(p.get_by_role("link",name="Нужен акт",exact=True)).to_have_count(1)
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            tabs=p.get_by_role("tablist",name="Фильтр нарядов")
            assert tabs.evaluate("el=>el.scrollWidth<=el.clientWidth+1 && el.parentNode.scrollWidth<=el.parentNode.clientWidth+1"),w
            if w<1024:
                for item in (month_links.first,document.first,p.get_by_role("link",name="Нужен акт")):
                    assert item.bounding_box()["height"]>=44
            if w in (1440,390):
                p.get_by_role("region",name="Журнал нарядов").screenshot(path=folder/("Dental-journal-month-"+str(w)+".png"),animations="disabled")
        document.last.click()
        expect(p.get_by_role("heading",level=1,name=re.compile("Счёт №"))).to_be_visible()
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(p.get_by_role("tab",name="Все",exact=True)).to_have_attribute("aria-selected","true")
        expect(document).to_have_count(2)
        print("PASS journal opens the correct clinic and month, issued orders link to one invoice, deferred one remains selectable",flush=True)
        print("PASS 3 selected, 1 held. Repriced credit, 18000 - 11000.25 = 6999.75. 5 files, only #2 remains; filter reset and six sizes.",flush=True)
        admin=visit("administrator",path)
        expect(admin.get_by_role("checkbox",name=add)).to_be_visible()
        expect(admin.get_by_role("checkbox",name=credit)).to_have_count(0)
        admin.get_by_role("checkbox",name="Включить наряд № 2").click()
        expect(admin.get_by_text("В подборке нет документов.",exact=False)).to_be_visible()
        book=visit("accountant",path)
        expect(book.get_by_role("heading",name="Подготовка счёта")).to_be_visible()
        expect(book.get_by_role("checkbox",name=add)).to_have_count(0)
        expect(book.get_by_role("checkbox",name=credit)).to_have_count(0)
        expect(button(book,"Выпустить комплект")).to_have_count(0)
        history=admin.get_by_role("group",name="Выпущенный комплект")
        original=history.get_by_role("link",name="Скачать ZIP",exact=True)
        expect(original).to_be_visible()
        def download(page,link):
            with page.expect_download(timeout=20000) as event:
                link.click()
            with zipfile.ZipFile(event.value.path()) as z:
                assert len(z.namelist())==5 and not z.testzip()
                return {name:z.read(name) for name in z.namelist()}
        before=download(admin,original)
        assert all(name.endswith("-v1.pdf") for name in before)
        p.set_viewport_size(dict(width=1440,height=950))
        p.goto(p.url.split("#")[0]+"#/"+path)
        batch=p.get_by_role("group",name="Выпущенный комплект")
        batch.get_by_role("link",name=re.compile("^Счёт № ")).click()
        p.get_by_role("link",name="Изменить",exact=True).click()
        p.get_by_label("Юридический адрес",exact=True).first.fill("Учебный переулок, 12")
        button(p,"Сохранить изменения").click()
        expect(p.locator(".print-document")).to_contain_text("Учебный переулок, 12")
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(batch).to_be_focused()
        expect(batch).to_contain_text("редакция 2")
        assert "batch=" in p.url and f["clinic"] in p.url and f["period"] in p.url
        updated="Скачать обновлённый ZIP"
        def review(page,section):
            latest=section.get_by_role("link",name=updated,exact=True)
            expect(latest).to_have_attribute("href",re.compile(r"&edition=[a-f0-9]{64}$"))
            after=download(page,latest)
            assert list(after)==[s.replace("-v1.pdf","-v2.pdf") if s.startswith("invoice-") else s for s in before]
            assert [a==b for a,b in zip(before.values(),after.values())]==[False,True,True,True,True]
        review(p,batch)
        original.click()
        expect(history).to_contain_text("Комплект изменился")
        button(history,"Обновить список").click()
        expect(history).to_contain_text("редакция 2")
        expect(admin.get_by_role("checkbox",name="Включить наряд № 2")).not_to_be_checked()
        admin.route("**/api.php?action=journal-month-zip*",lambda route:route.abort("connectionreset"),times=1)
        history.get_by_role("link",name=updated,exact=True).click()
        expect(history.get_by_role("alert")).to_contain_text("Проверьте соединение")
        with admin.expect_response(lambda r:"action=journal-month-documents" in r.url) as retried:
            button(history,"Обновить список").click()
        assert retried.value.ok
        expect(history.get_by_role("link",name=updated,exact=True)).to_be_visible()
        expect(admin.get_by_role("checkbox",name="Включить наряд № 2")).not_to_be_checked()
        for w in (1440,768,390,320):
            admin.set_viewport_size(dict(width=w,height=850))
            assert history.evaluate("el=>el.scrollWidth<=el.clientWidth+1 && document.documentElement.scrollWidth<=innerWidth+1"),w
            if w in (1440,390):
                history.screenshot(path=folder/("Dental-month-updated-"+str(w)+".png"),animations="disabled")
        review(admin,history)
        print("PASS connection loss and retry with same document revisions and deferred order",flush=True)
        print("PASS revised ZIP in browser: return to same set, owner + administrator downloads, stale view refresh preserves exclusions, 4 unchanged PDFs and invoice v2",flush=True)
        assert not errors,errors
        print("PASS administrator without advance, accountant invoice only, no duplicate acts or details after return",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
