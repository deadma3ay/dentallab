"""Worker shortcuts and history on --worker-lookup or --worker-history peers."""
import re
from isolated_browser_client import button, expect, launch, session


def history(p,folder,mode,search,f):
    def job(key):
        attr="data-journal-id" if mode=="journal" else "data-order-link"
        link=p.locator(f'a[{attr}="{f[key]}"]:visible')
        return link if mode=="journal" and p.viewport_size["width"]<1024 else link.locator("xpath=ancestor::tr[1]")
    expect(job("previous")).to_contain_text("Техник смены")
    expect(job("previous")).not_to_contain_text("Фёдоров Пётр")
    search.fill("петр ФЕД")
    group=p.get_by_role("group",name="Исполнители с открытыми нарядами")
    pick=button(group,"Фёдоров Пётр · 1")
    expect(pick).to_be_visible()
    for width in (1366,390,320):
        p.set_viewport_size(dict(width=width,height=864))
        expect(job("previous")).to_contain_text("Выполнено · Моделирование")
        expect(job("previous")).to_contain_text("Фёдоров Пётр")
        expect(job("previous")).to_contain_text("Техник смены")
        expect(job("current")).to_contain_text("Назначено · Моделирование")
        expect(job("void")).to_have_count(0)
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        if width>320:
            p.screenshot(path=folder/f"Dental-history-{mode}-{width}.png",animations="disabled")
    if mode=="journal":
        p.set_viewport_size(dict(width=1366,height=768))
        button(p,"Столбцы").click()
        p.get_by_role("button",name="Компактная").click()
        prev=job("previous").locator("td:nth-child(2) a").first
        expect(prev).to_contain_text("Выполнено · Фёдоров Пётр")
        expect(prev).to_have_attribute("title",re.compile("Техник смены"))
        expect(job("current")).to_contain_text("Фёдоров Пётр")
        expect(job("current")).not_to_contain_text("Выполнено · Фёдоров Пётр")
        print("PASS compact previous and current workers",flush=True)
    pick.click()
    expect(search).to_have_value("")
    expect(job("previous")).to_have_count(0)
    expect(job("current")).to_contain_text("Фёдоров Пётр")
    expect(button(p,"Исполнители")).to_have_count(0)
    p.goto(p.url.split("#")[0]+"#/production")
    sheet=p.get_by_role("region",name="Загрузка техников")
    if mode=="orders": button(p,"Загрузка техников").click()
    expect(sheet.get_by_text("Фёдоров Пётр",exact=True)).to_be_visible()
    if mode=="journal":
        sheet.get_by_role("searchbox",name="Найти исполнителя").fill("Петр фед")
        expect(sheet.get_by_text("Техник смены",exact=True)).to_have_count(0)
    print("PASS",mode,"reverse parts, е/ё, completed and current, only one open, production overview",flush=True)


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        for mode,role in (("journal","administrator"),("orders","email")):
            p=visit(role,mode)
            print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
            search=p.get_by_role("searchbox",name="Найти наряд" if mode=="journal" else "Поиск заказов")
            if "previous" in f:
                history(p,folder,mode,search,f)
                p.close()
                continue
            group=p.get_by_role("group",name="Исполнители с открытыми нарядами")
            requests=[]
            p.on("request",lambda req: requests.append(req.url) if "worker_options=" in req.url else None)
            search.fill("11")
            expect(group).to_have_count(0)
            assert not requests
            search.fill("ТЕХ")
            pick=button(group,"Техник смены · 2")
            expect(pick).to_be_visible()
            search.press_sequentially("ник сме",delay=90)
            expect(pick).to_be_visible()
            assert len(requests)==1
            for width in (1366,390,320):
                p.set_viewport_size(dict(width=width,height=844))
                expect(pick).to_be_in_viewport()
                assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
                if width!=320:
                    p.screenshot(path=folder/f"Dental-worker-{mode}-{width}.png",animations="disabled")
            pick.click()
            expect(search).to_have_value("")
            expect(group).to_have_count(0)
            summary="Техник смены · Найдено 2" if mode=="orders" else "Техник смены"
            expect(p.get_by_text(summary,exact=True).first).to_be_visible()
            print("PASS",mode,"one worker search, case, 2 orders, applied without stale term",flush=True)
            for key,number in (("current",1),("nearest",2)):
                expect(button(p,"Исполнители")).to_have_count(0)
                p.goto(p.url.split("#")[0]+"#/production")
                sheet=p.get_by_role("region",name="Загрузка техников")
                if mode=="orders": button(p,"Загрузка техников").click()
                dest=sheet.locator('a[href*="'+f[key]+'"]')
                expect(dest).to_have_count(1)
                expect(dest).to_contain_text("№ "+str(number))
                if key=="current":
                    expect(dest).to_contain_text("Моделирование")
                assert sheet.evaluate("s=>s.scrollWidth<=s.clientWidth+1")
                p.set_viewport_size(dict(width=390,height=844))
                sheet.screenshot(path=folder/f"Dental-worker-{mode}-jobs.png",animations="disabled")
                dest.click()
                expect(sheet).to_have_count(0)
                expect(p).to_have_url(re.compile("#/orders/"+f[key]))
                p.go_back()
                expect(sheet).to_be_visible()
                p.go_back()
                expect(search).to_be_visible()
                expect(p.get_by_text(summary,exact=True).first).to_be_visible()
            print("PASS",mode,"current and nearest open different orders, back retains worker",flush=True)
            p.close()
        assert not errors and not saved,(errors,saved)
    except Exception:
        if not p.is_closed():
            p.screenshot(path=folder/"Dental-worker-check.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
