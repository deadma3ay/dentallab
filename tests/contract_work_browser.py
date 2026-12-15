"""External service on one of two units, desktop and mobile, isolated lab only."""
from datetime import datetime, timedelta, timezone
import re
from isolated_browser_client import button, expect, launch, session


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=None
    def shot(name,element):
        element.screenshot(path=folder/("Dental-contract_work-"+name+".png"),animations="disabled")
    def fit(panel):
        for w,h in [(1366,920),(1024,768),(320,620),(390,844)]:
            p.set_viewport_size(dict(width=w,height=h))
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("overflow",w)
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
    try:
        p=visit("email","orders/"+f["order"]+"?tab=work")
        print("UI",p.evaluate("document.querySelector('script[type=module]').getAttribute('src')"),flush=True)
        dialog=p.get_by_role("dialog")
        def fill(label,value):
            dialog.get_by_label(label,exact=True).fill(value)
        def confirm(label):
            expect(button(dialog,label)).to_be_disabled()
            dialog.get_by_role("checkbox").click()
            expect(button(dialog,label)).to_be_enabled()
        label="Передать подрядчику"
        expect(button(p,label)).to_have_count(2)
        button(p,label).first.click()
        dialog.get_by_role("combobox",name="Подрядчик").click()
        p.get_by_role("option",name="Центр фрезеровки").click()
        fill("Номер заказа подрядчика","CAM-123")
        fill("Код модели или комплекта","Модель 1")
        fill("Срок получения",(datetime.now(timezone(timedelta(hours=5))).date()+timedelta(days=1)).isoformat())
        fill("Плановая стоимость, ₽","850")
        expect(dialog).to_contain_text("позже срока")
        confirm(label)
        fit(dialog)
        p.set_viewport_size(dict(width=1366,height=920))
        shot("place",dialog)
        button(dialog,label).click()
        expect(dialog).to_be_hidden()
        expect(button(p,"Принять работу")).to_be_visible()
        p.reload()
        article=p.locator("article").filter(has_text="CAM-123")
        expect(article).to_contain_text("Центр фрезеровки")
        expect(article).not_to_contain_text("Назначить материал")
        expect(article).not_to_contain_text("Исполнитель не назначен")
        shot("order",article)
        p.evaluate("id=>location.hash='#/production?order='+id",f["order"])
        queue=p.get_by_role("table",name="Производственные задания")
        expect(queue).to_contain_text("Ожидает приёмки")
        expect(queue).to_contain_text("CAM-123")
        expect(queue).to_contain_text("позже срока")
        shot("queue",queue)
        queue.get_by_role("link",name="Открыть наряд").click()
        expect(article).to_be_visible()
        fit(article)
        label="Принять работу"
        button(article,label).click()
        fill("Основание приёмки","Акт 1")
        fill("Фактическая стоимость, ₽","800")
        confirm(label)
        fit(dialog)
        shot("receive-mobile",dialog)
        button(dialog,label).click()
        expect(dialog).to_be_hidden()
        expect(article).to_contain_text("Акт 1")
        expect(article).not_to_contain_text("Исправить время")
        fit(article)
        p.set_viewport_size(dict(width=1366,height=920))
        shot("received",article)
        p.evaluate("location.hash=location.hash.replace('tab=work','tab=costs')")
        costs=p.get_by_role("table",name="Себестоимость по видам расходов").locator("..").locator("../..")
        expect(costs).to_contain_text("850,00")
        expect(costs).to_contain_text("800,00")
        expect(costs).to_contain_text(re.compile(r"9\s*000,00"))
        expect(p.get_by_text("Принято у подрядчика",exact=True)).to_be_visible()
        contractor=p.get_by_role("row").filter(has_text="Принято у подрядчика")
        expect(contractor.get_by_role("button")).to_have_count(0)
        shot("costs",costs)
        assert not errors,errors
        print("PASS contractor UI: order, queue, receipt at 390px, contractor 850 / 800, order unchanged 9000")
    except Exception:
        if p and not p.is_closed():
            p.screenshot(path=folder/"Dental-contract_work-failure.png",animations="disabled")
            print("Failure",p.url,errors,p.locator("body").inner_text()[-950:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
