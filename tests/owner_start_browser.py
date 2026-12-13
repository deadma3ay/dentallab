"""Create setup records from an empty lab. Exercise practice without a live write."""
import re
from urllib.parse import parse_qs,urlsplit
from isolated_browser_client import button, check, choose, expect, launch, session


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    def fill(p,name,value):
        p.get_by_label(name,exact=True).fill(value)
    def practice(p,minutes):
        actions=[]
        def record(req):
            if req.method=="POST":
                actions.append(parse_qs(urlsplit(req.url).query)["action"][0])
        p.on("request",record)
        fill(p,"Оттенок","A2")
        fill(p,"Зубы FDI","11 12")
        btn=button(p,"Рассчитать пробный наряд")
        btn.click()
        result=p.locator('[aria-label="Результат расчёта"]')
        expect(result).to_contain_text("Операции · "+str(minutes)+" мин по нормативу")
        assert "9000,00" in "".join(result.inner_text().split())
        expect(button(p,"Принять наряд")).to_have_count(0)
        return actions,result
    try:
        p=visit("fresh","journal")
        p.get_by_role("link",name="Настроить лабораторию").click()
        fill(p,"Название лаборатории","Лаборатория Урал · Екатеринбург")
        button(p,"Сохранить название").click()
        expect(button(p,"Сохранить название")).to_have_count(0)
        fill(p,"Название клиники","Клиника Улыбка")
        p.locator("form").filter(has=p.locator('input[name=name]')).filter(has_text="Название клиники").get_by_role("button",name="Сохранить",exact=True).click()
        fill(p,"Филиал","Центральный")
        fill(p,"Адрес филиала","Тестовая, 7")
        fill(p,"Врач","Смирнова")
        button(p,"Добавить филиал").click()
        expect(p.get_by_role("combobox",name="Филиал")).to_have_value(re.compile(re.escape("Центральный")))
        expect(p.get_by_label("Врач",exact=True)).to_have_value("Смирнова")
        button(p,"Добавить врача").click()
        expect(p.get_by_role("combobox",name="Врач")).to_have_value(re.compile(re.escape("Смирнова")))
        fill(p,"Наименование","Коронка ZrO₂")
        fill(p,"Артикул","ZR-CROWN")
        fill(p,"Цена, ₽","4500")
        button(p,"Сохранить").click()
        button(p,"Операция").click()
        fill(p,"Название","Изготовить коронку")
        fill(p,"Норматив, мин.","12")
        button(p,"Сохранить шаблон").click()
        actions,result=practice(p,24)
        card=result.locator('xpath=ancestor::*[@data-slot="card"][1]')
        check(p,card,folder,"practice","owner-start")
        check(p,card.locator(".."),folder,"setup","owner-start")
        fill(p,"Зубы FDI","11")
        expect(result).to_have_count(0)
        button(p,"Рассчитать пробный наряд").click()
        expect(result).to_contain_text("Операции · 12 мин по нормативу")
        assert "4500,00" in "".join(result.inner_text().split())
        assert actions==["journal-practice"]*2,actions
        p.get_by_role("link",name="Вернуться в журнал").click()
        expect(p.get_by_role("link",name="Настроить лабораторию")).to_be_visible()
        p=visit("email","settings")
        p.get_by_role("link",name="Первый запуск").click()
        choose(p,"Врач","Смирнова")
        actions,result=practice(p,20)
        choose(p,"Врач","Ким")
        expect(result).to_have_count(0)
        expect(p.get_by_label("Оттенок",exact=True)).to_have_value("A2")
        button(p,"Рассчитать пробный наряд").click()
        expect(result).to_contain_text("Операции · 20 мин по нормативу")
        expect(result).to_contain_text("Тариф врача")
        assert "8400,00" in "".join(result.inner_text().split())
        assert actions==["journal-practice"]*2,actions
        staff=visit("administrator","journal")
        expect(staff.get_by_role("link",name="Новый наряд")).to_be_visible()
        expect(staff.get_by_role("link",name="Настроить лабораторию")).to_have_count(0)
        assert not errors and not saved,(errors,saved)
        print("PASS first launch: empty lab, clinic, branch, doctor, catalog, template, existing lab, FDI 9000 -> 4500, doctor 9000 -> 8400, four practice POST only, admin hidden, six viewports")
    except Exception:
        print("Browser failure",p.url,errors,p.locator("body").inner_text()[-800:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
