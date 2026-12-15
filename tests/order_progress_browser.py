"""Owner's order register and widgets, using the disposable --office-print peer."""
from datetime import datetime
import re
from isolated_browser_client import button,expect,launch,session


STAGES=("Новый","Ожидает исходных данных","Принят","Моделирование","В производстве",
        "Контроль качества","Готов","Передан","Доставлен","Завершён")


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        assert f["standard"] and f["code"]
        p=visit("email","orders")
        table=p.locator('table.office-orders[aria-label="Заказы"]')
        row=table.locator("tbody tr").filter(has=p.get_by_role("link",name=re.compile(r"^№ 1 · Коронки для теста")))
        created=row.locator("td.office-created time[datetime]")
        status=row.locator("td.office-status")
        badge=status.locator("button[data-order-progress]")
        dialog=p.get_by_role("dialog",name="Этапы наряда № 1",exact=True)

        def link(label):
            return p.get_by_role("link",name=label,exact=True)

        def one_icon(control):
            expect(control).to_be_visible()
            expect(control.locator("svg")).to_have_count(1)
            expect(control.locator("svg")).to_be_visible()

        def shot(name):
            p.evaluate("()=>document.fonts.ready")
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),name
            p.screenshot(path=folder/f"Dental-order-{name}.png",animations="disabled")

        def check_row(width):
            p.set_viewport_size(dict(width=width,height=844 if width==390 else 950))
            p.evaluate("()=>document.fonts.ready")
            expect(table.locator("tbody tr")).to_have_count(2)
            expect(created).to_be_visible()
            expect(created).to_have_text(re.compile(r"^\d{2}\.\d{2}\.\d{4}$"))
            stamp=datetime.fromisoformat(created.get_attribute("datetime").replace("Z","+00:00"))
            shown=datetime.strptime(created.inner_text(),"%d.%m.%Y").date()
            # The lab's day can differ from the storage timestamp around midnight.
            assert abs((stamp.date()-shown).days)<=1,(stamp,shown)
            expect(badge).to_be_visible()
            expect(badge).to_have_text("Принят")
            expect(status.get_by_text("Принят",exact=True)).to_have_count(1)
            expect(status.locator("[data-step]")).to_have_count(0)
            expect(badge.locator("svg:visible")).to_have_count(2)
            assert badge.evaluate("""b=>{
                const s=getComputedStyle(b)
                return s.borderRadius==='6px' && s.borderTopStyle==='solid' && parseFloat(s.borderTopWidth)>=1 &&
                    s.borderTopColor!==s.backgroundColor && b.scrollWidth<=b.clientWidth+1 &&
                    b.querySelector('span').getBoundingClientRect().height<=21
            }"""),width
            one_icon(button(row,"Действия заказа № 1"))
            row.scroll_into_view_if_needed()
            shot(f"progress-{width}")
            assert table.evaluate("t=>t.parentElement.scrollWidth<=t.parentElement.clientWidth+1"),width
            for label in (created,badge):
                assert label.evaluate("""el=>{
                    const r=el.getBoundingClientRect(), cell=el.closest('td').getBoundingClientRect()
                    const range=document.createRange()
                    range.selectNodeContents(el)
                    const text=range.getBoundingClientRect()
                    return parseFloat(getComputedStyle(el).fontSize)>=12 && text.width>0 &&
                        r.left>=cell.left-1 && r.right<=cell.right+1 && text.left>=r.left-1 &&
                        text.right<=r.right+1 && r.left>=-1 && r.right<=innerWidth+1
                }"""),(width,label.inner_text(),label.evaluate("""el=>{
                    const box=n=>n.getBoundingClientRect().toJSON()
                    const range=document.createRange()
                    range.selectNodeContents(el)
                    return [getComputedStyle(el).fontSize, box(el.closest('td')),box(el),box(range)]
                }"""))
            assert row.evaluate("""row=>{
                const date=row.querySelector('td.office-created time').getBoundingClientRect()
                const stage=row.querySelector('button[data-order-progress]').getBoundingClientRect()
                return date.right<=stage.left || stage.right<=date.left ||
                    date.bottom<=stage.top || stage.bottom<=date.top
            }"""),width
        def check_dialog(width):
            expect(dialog).to_be_visible()
            current=dialog.locator('[aria-current="step"]')
            expect(current).to_have_count(1)
            expect(current).to_contain_text("Принят")
            expect(dialog).to_contain_text(re.compile(".*?".join(map(re.escape,STAGES)),re.S))
            assert dialog.evaluate("d=>d.scrollWidth<=d.clientWidth+1"),width
            shot(f"progress-dialog-{width}")
            expect(current).to_contain_text("Нужен план")
            expect(dialog).to_contain_text("Ждём скан")
            p.keyboard.press("Escape")
            expect(dialog).to_have_count(0)

        expect(table.locator("thead th").filter(has_text=re.compile("^Создан$"))).to_be_visible()
        expect(button(p,"Исполнители")).to_have_count(0)
        expect(link("Сводка")).to_have_count(0)
        for action in (link("Аналитика"),link("Новый наряд")):
            one_icon(action)
        check_row(1440)
        badge.focus()
        expect(badge).to_be_focused()
        expect(dialog).to_have_count(0)
        p.keyboard.press("Enter")
        check_dialog(1440)
        check_row(390)
        badge.locator("svg").last.click()
        check_dialog(390)

        p.set_viewport_size(dict(width=1440,height=950))
        p.goto(p.url.split("#")[0]+"#/dashboard")
        expect(p).to_have_url(p.url.split("#")[0]+"#/")
        expect(p.get_by_role("heading",name="Наряды",exact=True)).to_be_visible()
        expect(link("Аналитика")).to_have_attribute("href","#/analytics")
        widgets=p.get_by_role("region",name="Сводка по нарядам").get_by_role("link")
        expect(widgets).to_have_count(4)
        for i in range(4):
            one_icon(widgets.nth(i))
        expect(table.locator("tbody tr")).to_have_count(2)
        shot("progress-widgets")
        assert not errors and not saved,(errors,saved)
        print("PASS creation date, one status button, keyboard and click, ten stages, scan reason, legacy redirect and four widget icons",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
