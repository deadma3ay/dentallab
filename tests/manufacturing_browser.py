"""Two physical allocations in a disposable lab, with a synthetic one-triangle file."""
import re
from isolated_browser_client import button, expect, launch, session


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=None
    def shot(name,element):
        element.screenshot(path=folder/("Dental-manufacturing-"+name+".png"),animations="disabled")
    def fit(panel):
        for w,h in [(1440,940),(1024,768),(390,844),(320,620)]:
            p.set_viewport_size(dict(width=w,height=h))
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("overflow",w)
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
    try:
        p=visit("technician","production?order="+f["order"])
        print("UI",p.evaluate("document.querySelector('script[type=module]').getAttribute('src')"),flush=True)
        dialog=p.get_by_role("dialog")
        table=p.locator(".tech-queue")
        model=dict(name="model.stl",mimeType="model/stl",buffer=b"solid model\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid model")
        for tooth in (11,12):
            p.set_viewport_size(dict(width=1366,height=850))
            expect(button(p,"Взять")).to_have_count(13-tooth)
            button(p,"Взять").first.click()
            def export(action):
                button(p,action).click()
                dialog.get_by_label("Результат моделирования",exact=True).set_input_files(model)
                dialog.get_by_label("Оценка расхода, г").fill("0,85")
                button(dialog,"Сохранить версию").click()
                expect(dialog).to_be_hidden()
            export("Модель из CAD")
            expect(button(p,"Готово")).to_be_disabled()
            if tooth==11:
                export("Добавить версию")
                expect(p.get_by_text("Файл уже зарегистрирован",exact=False)).to_be_visible()
            button(p,"Учесть запуск").click()
            def fill(name,value):
                dialog.get_by_label(name,exact=True).fill(value)
            fill("Задание участка","CAM-42")
            fill("Номер запуска","01")
            dialog.get_by_role("combobox",name="Фактическая партия").click()
            p.get_by_role("option",name=re.compile("Z-A")).click()
            fill("Код заготовки","D-05")
            fill("Номер отчёта","42")
            fill("Всего израсходовано, г","1")
            expect(button(dialog,"Подтвердить списание")).to_be_disabled()
            dialog.get_by_role("checkbox").click()
            expect(button(dialog,"Подтвердить списание")).to_be_enabled()
            if tooth==11:
                fill("Номер отчёта","42-A")
                expect(button(dialog,"Подтвердить списание")).to_be_disabled()
                dialog.get_by_role("checkbox").click()
                fit(dialog)
                p.set_viewport_size(dict(width=390,height=844))
                dialog.evaluate("el=>el.scrollTop=0")
                shot("run-mobile",dialog)
            else:
                p.set_viewport_size(dict(width=1366,height=1100))
                dialog.evaluate("el=>el.scrollTop=0")
                shot("run",dialog)
            button(dialog,"Подтвердить списание").click()
            expect(dialog).to_be_hidden()
            expect(button(p,"Готово")).to_be_enabled()
            expect(table.get_by_text("Дефицит",exact=False)).to_have_count(0)
            if tooth==11:
                p.get_by_text("Версии модели",exact=False).click()
                expect(table.get_by_text("Расчёт стоимости",exact=False)).to_have_count(0)
                fit(table)
                p.set_viewport_size(dict(width=1366,height=850))
                shot("queue",table)
            button(p,"Готово").click()
            expect(button(p,"Учесть запуск")).to_have_count(0)
        expect(p.get_by_text("Нет подходящих открытых заданий")).to_be_visible()
        p.context.close()
        p=visit("email","orders/"+f["order"]+"?tab=work")
        history=p.locator("details").filter(has_text="Версии модели")
        expect(history).to_have_count(2)
        history.first.locator("summary").click()
        expect(history.first).to_contain_text(re.compile(r"Расчёт стоимости\s*·\s*650,00"))
        expect(history.first).to_contain_text(re.compile(r"Остаток заготовки сейчас\s*·\s*2 г\s*·\s*1\s*300,00"))
        shot("history",history.first)
        p.evaluate("location.hash=location.hash.replace('tab=work','tab=costs')")
        costs=p.get_by_role("table",name="Себестоимость по видам расходов").locator("..").locator("../..")
        expect(costs).to_contain_text(re.compile(r"1\s*200,00"))
        expect(costs).to_contain_text(re.compile(r"1\s*300,00"))
        expect(costs).to_contain_text(re.compile(r"\+100,00"))
        expect(costs).to_contain_text(re.compile(r"9\s*000,00"))
        shot("costs",costs)
        p.evaluate("id=>location.hash='#/stock/'+id",f["material"])
        lots=p.get_by_role("table",name="Партии материала")
        expect(lots).to_contain_text("Заготовка D-05")
        expect(lots).to_contain_text(re.compile(r"1\s*300,00"))
        moves=p.get_by_role("table",name="Журнал движений")
        expect(moves.get_by_text("Модель v1 · по отчёту · заготовка D-05",exact=True)).to_have_count(2)
        expect(moves).to_contain_text("Заказ № 1")
        shot("stock",moves)
        assert not errors,errors
        print("PASS manufacturing UI: local file re-export, two allocations, desktop and mobile, owner costs 1200 / 1300 / +100, total 9000")
    except Exception:
        if p and not p.is_closed():
            p.screenshot(path=folder/"Dental-manufacturing-failure.png",animations="disabled")
            print("Failure",p.url,errors,p.locator("body").inner_text()[-950:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
