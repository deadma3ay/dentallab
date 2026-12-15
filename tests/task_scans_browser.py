"""Notification to the correct pinned source, through the real isolated API."""
import re
from isolated_browser_client import button,expect,launch,session


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    page=visit("technician","notifications")
    order=f["order"]
    table=page.get_by_role("table",name="Производственные задания")
    stages=[]

    def job(tooth):
        tooth_cell=page.locator('td[data-label="Зубы"]').filter(has_text=re.compile("^"+re.escape(tooth)+"$"))
        return table.locator("tbody tr").filter(has=tooth_cell)

    def snapshot(name,part=None):
        page.evaluate("()=>document.fonts.ready")
        assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),name
        if part:
            assert part.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),name
        (part or page).screenshot(path=folder/("Dental-task-"+name+".png"),animations="disabled")

    def received(response):
        if response.url.endswith("action=production-start"):
            stages.append(response.request.post_data_json)

    def files(tooth,version):
        job(tooth).get_by_role("button",name=re.compile("Открыть сканы")).click()
        panel=page.get_by_role("dialog").filter(has_text="Наряд №")
        expect(panel).to_be_visible()
        expect(panel).to_contain_text("· "+tooth+" ·")
        expect(panel).to_contain_text("Версия "+str(version))
        expect(panel.locator("li")).to_have_count(1)
        link=panel.get_by_role("link",name="Скачать upper.stl")
        ident=f["first" if version==1 else "second"]
        expect(link).to_have_attribute("href",re.compile("id="+ident+r"&task=[0-9a-f-]{36}$"))
        assert "₽" not in panel.inner_text()
        return panel

    try:
        print("UI",page.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        page.on("response",received)
        alert=page.get_by_role("link",name="Скан для вашего задания проверен",exact=True)
        expect(alert).to_have_count(1)
        alert.click()
        page.wait_for_url("**/#/production?order="+order)
        expect(table.get_by_text("Можно начать",exact=False)).to_have_count(2)
        assert "₽" not in table.inner_text()
        snapshot("queue",table)
        for width,tooth,version in [(1366,"11",1),(320,"12",2),(390,"11",1)]:
            page.set_viewport_size(dict(width=width,height=820))
            panel=files(tooth,version)
            snapshot("scans-"+str(width),panel)
            if width<1024:
                assert panel.evaluate("e=>[...e.querySelectorAll('button[data-slot=button],a')].every(b=>b.offsetHeight>=44)")
            if width==320:
                download=panel.get_by_role("link",name="Скачать upper.stl").get_attribute("href")
                button(panel,"Открыть 3D · upper.stl").click()
                viewer=page.get_by_role("dialog").filter(has_text="upper.stl · версия 2")
                expect(viewer.locator("canvas")).to_be_visible()
                expect(viewer.get_by_role("link",name="Скачать оригинал")).to_have_attribute("href",download)
                expect(viewer.get_by_text("Вторая модель",exact=True)).to_have_count(0)
                page.keyboard.press("Escape")
                expect(viewer).to_have_count(0)
                expect(panel).to_be_visible()
            page.keyboard.press("Escape")
            expect(panel).to_have_count(0)
        assert not stages
        print("PASS one notice, 11 v1 and 12 v2, task-bound 3D and download, 320/390/1366, no automatic start",flush=True)
        lookup=page.get_by_role("searchbox",name="Код бирки или номер наряда")
        expect(lookup).to_be_visible()
        code=job("11").get_by_text(re.compile("^DL-")).inner_text()
        lookup.fill(code)
        expect(table.locator("tbody tr")).to_have_count(1)
        panel=files("11",1)
        href=panel.get_by_role("link",name="Скачать upper.stl").get_attribute("href")
        button(panel,"Взять в работу").click()
        expect(panel).to_have_count(0)
        expect(table).to_contain_text("Время по таймеру")
        assert len(stages)==1 and stages[0]["id"]==href.split("&task=")[1] and stages[0]["tag"]==code
        expect(lookup).to_have_value(code)
        expect(table.locator("tbody tr")).to_have_count(1)
        pinned=files("11",1)
        expect(pinned).to_contain_text("на момент старта")
        expect(button(pinned,"Взять в работу")).to_have_count(0)
        snapshot("pinned",pinned)
        page.keyboard.press("Escape")
        button(table,"Готово").click()
        expect(table).to_have_count(0)
        lookup.fill("")
        expect(job("12")).to_contain_text("Можно начать")
        expect(job("11")).to_have_count(0)
        files("12",2)
        assert len(stages)==1 and not errors,errors
        print("PASS tag still selected, explicit start from files, pinned source, finish 11, 12 untouched",flush=True)
    except Exception:
        page.screenshot(path=folder/"Dental-task-debug.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
