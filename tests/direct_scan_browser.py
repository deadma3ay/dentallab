"""Exercise drag, picker, inbox and saved drafts with synthetic data only."""
import re
from isolated_browser_client import ORIGIN, add, button, choose, expect, launch, session


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","journal/new?fresh=1")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    dialog=p.get_by_role("dialog")
    message="Артикул: ZR-CROWN\nЗубы FDI: 11, 12\nОттенок: А2\nСрок: 01.02.2031"
    stl="solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid fixture\n"
    draft=re.compile(r"#/journal/new\?draft=[0-9a-f-]{36}$")
    def field(name):
        return p.get_by_label(name,exact=True)
    def capture(name,width=1366):
        p.set_viewport_size(dict(width=width,height=768 if width>400 else 844))
        p.evaluate("()=>document.fonts.ready")
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),(name,width)
        if dialog.count():
            assert dialog.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),(name,width)
        p.screenshot(path=folder/("Dental-direct-scan-"+name+".png"),animations="disabled")
    def stable():
        expect(p.get_by_text(re.compile("Черновик сохранён"))).to_be_visible()
        p.wait_for_url(draft)
        return p.url
    def fresh():
        p.goto(ORIGIN+"/#/journal/new?fresh=1")
        expect(field("Клиника")).to_be_visible()
    def pick(text,num):
        button(p,"Прикрепить сканы").click()
        dialog.get_by_label("Отправитель",exact=True).fill("Смирнова")
        dialog.get_by_role("button",name=re.compile("Белая линия · Смирнова")).first.click()
        branch=dialog.get_by_role("combobox",name="Филиал",exact=True)
        if "Центральный" not in branch.input_value():
            branch.click()
            p.get_by_role("option",name="Центральный",exact=True).click()
        dialog.get_by_label("Задание врача").fill(text)
        payload=stl.replace("vertex 1 0 0","vertex "+str(num)+" 0 0")
        from file_drop_browser import drop_files
        drop_files(dialog.get_by_label("Файлы сканов"),[dict(
            name="scan.stl",mimeType="application/octet-stream",buffer=payload.encode())])
        expect(dialog.get_by_text("scan.stl",exact=True)).to_have_count(1)
        button(dialog,"Проверить комплект" if text else "Сохранить во входящих").click()
    try:
        field("Клиника").fill("Смирнова")
        expect(p.get_by_role("option")).to_have_count(1)
        field("Клиника").press("Enter")
        choose(p,"Филиал","Центральный")
        field("Срок").fill("2031-02-11")
        p.locator("#clinic-reference").fill("LAB-17")
        add(p,"Коронка ZrO₂","Выбрать")
        field("Оттенок").fill("B3")
        field("Зубы FDI").fill("21")
        button(p,"Дополнительно").click()
        field("Название заказа").fill("Коронка 21")
        choose(p,"Приоритет","Срочный")
        button(p,"Дополнительно").click()
        original=stable()
        expect(button(p,"Прикрепить сканы")).to_be_enabled()
        transfer=p.evaluate_handle("""text=>{
          const files=new DataTransfer()
          files.items.add(new File([text],'scan.stl',{type:'application/octet-stream'}))
          return files
        }""",stl)
        p.locator(".order-entry").dispatch_event("drop",dict(dataTransfer=transfer))
        expect(dialog.get_by_text("scan.stl")).to_be_visible()
        for name,value in [("Клиника","Белая линия"),("Врач","Смирнова"),("Филиал","Центральный")]:
            control=dialog.get_by_role("combobox",name=name,exact=True)
            expect(control).to_be_disabled()
            expect(control).to_have_value(re.compile(re.escape(value)))
        dialog.get_by_label("Отправитель",exact=True).fill("Смирнова")
        dialog.get_by_label("Задание врача").fill(message)
        capture("drop")
        button(dialog,"Проверить комплект").click()
        expect(button(dialog,"Оставить мои работы")).to_be_visible(timeout=30000)
        expect(dialog).to_contain_text("Сроки различаются")
        expect(dialog).to_contain_text("FDI 21")
        expect(dialog).to_contain_text("FDI 11, 12")
        capture("small",320)
        name=dialog.get_by_text("scan.stl",exact=True)
        assert name.evaluate("el=>el.offsetHeight<=parseFloat(getComputedStyle(el).lineHeight)+1")
        assert name.bounding_box()["y"]<button(dialog,"Открыть 3D").bounding_box()["y"]
        print("PASS 320px file name on one line above actions",flush=True)
        capture("mobile",390)
        capture("compare")
        button(dialog,"Оставить мои работы").click()
        expect(dialog).to_have_count(0)
        check=p.get_by_role("checkbox",name="Скан, задание и состав наряда проверены")
        expect(check).not_to_be_checked()
        assert stable()==original
        p.reload()
        expect(button(p,"Открыть 3D")).to_be_visible()
        expect(field("Зубы FDI")).to_have_value("21")
        expect(field("Оттенок")).to_have_value("B3")
        expect(field("Срок")).to_have_value("11.02.2031")
        expect(p.locator("#clinic-reference")).to_have_value("LAB-17")
        expect(field("Название заказа")).to_have_value("Коронка 21")
        expect(field("Приоритет")).to_have_value("Срочный")
        assert stable()==original
        print("PASS drop on saved form, compare 21 vs 11 and 12, same draft, date, reference and shade after reload, 320/390/1366",flush=True)
        button(p,"Отложить и начать новый").click()
        pick("Другое задание",1)
        previous=dialog.get_by_role("link",name="Открыть черновик со сканами")
        expect(previous).to_be_visible(timeout=30000)
        expect(dialog).to_contain_text("уже зарегистрирован")
        expect(dialog).not_to_contain_text("Другое задание")
        previous.click()
        expect(field("Зубы FDI")).to_have_value("21")
        assert stable()==original
        button(p,"Отложить и начать новый").click()
        pick(message,2)
        expect(check).to_be_visible(timeout=30000)
        expect(check).not_to_be_checked()
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(field("Оттенок")).to_have_value("A2")
        expect(field("Срок")).to_have_value("01.02.2031")
        expect(p.locator('[aria-live="polite"] strong.text-xl')).to_have_text(re.compile(r"9\s*000,00"))
        assert stable()!=original
        expect(button(p,"Принять наряд")).to_be_disabled()
        check.check()
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/journal/[0-9a-f-]{36}$"))
        order=p.url
        fresh()
        pick(message,2)
        dialog.get_by_role("link",name="Открыть наряд № 1").click()
        p.wait_for_url(order)
        assert len(saved)==1 and saved[0][1]=="journal-create",saved
        print("PASS duplicate opens saved draft, new picker prefill, 9000, explicit review, duplicate opens single order",flush=True)
        fresh()
        pick("",3)
        expect(dialog.get_by_text("Нет задания врача",exact=True)).to_be_visible(timeout=30000)
        expect(button(dialog,"Оставить мои работы")).to_have_count(0)
        p.keyboard.press("Escape")
        expect(dialog).to_have_count(0)
        field("Клиника").fill("Смирнова")
        expect(p.get_by_role("option")).to_have_count(1)
        field("Клиника").press("Enter")
        choose(p,"Филиал","Центральный")
        add(p,"Коронка ZrO₂","Выбрать")
        field("Зубы FDI").fill("22")
        left=stable()
        button(p,"Прикрепить сканы").click()
        button(dialog,"Выбрать из входящих").click()
        dialog.get_by_role("button",name=re.compile("Нужно задание врача")).click()
        expect(dialog.get_by_text("Нет задания врача",exact=True)).to_be_visible()
        dialog.get_by_label("Задание врача").fill(message)
        button(dialog,"Проверить комплект").click()
        button(dialog,"Заменить работы по заданию").click()
        expect(check).not_to_be_checked()
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(field("Срок")).to_have_value("01.02.2031")
        assert stable()==left and len(saved)==1 and not errors,(saved,errors)
        print("PASS incomplete held for assignment, resume via inbox, explicit replacement, same saved draft, no auto-accept",flush=True)
    except Exception:
        if not p.is_closed():
            p.screenshot(path=folder/"Dental-direct-scan-failure.png",animations="disabled")
            print("Failure",p.url,errors,p.locator("body").inner_text()[-950:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
