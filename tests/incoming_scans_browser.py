"""Synthetic files only. Every API call goes to the isolated CGI peer."""
import re
from isolated_browser_client import add,button,choose,expect,launch,session


def run(pw,peer,folder):
    _,visit,saved,errors,browser=session(pw,peer)
    p=None
    def shot(name):
        p.screenshot(path=folder/("Dental-incoming-scans-"+name+".png"),animations="disabled",full_page=True)
    def link(name):
        return p.get_by_role("link",name=name,exact=True)
    def field(name):
        return p.get_by_label(name,exact=True)
    def enter():
        link("Добавить вручную").click()
        field("Отправитель").fill("Врач клиники")
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный")
        choose(p,"Врач","Смирнова")
        field("Идентификатор сообщения").fill("demo-17")
        field("Ссылка на комплект").fill("https://example.test/initial")
        button(p,"Зарегистрировать комплект").click()
    def size(width):
        p.set_viewport_size(dict(width=width,height=890))
        p.evaluate("document.fonts.ready")
        assert p.evaluate("document.documentElement.scrollWidth <= innerWidth+1")
    try:
        p=visit("administrator","messages")
        link("Входящие сканы").click()
        enter()
        expect(p.get_by_text("Нет задания врача",exact=True)).to_be_visible()
        expect(link("Оформить наряд")).to_have_count(0)
        button(p,"Ссылка истекла").click()
        expect(p.get_by_text("Нужна новая ссылка",exact=True)).to_be_visible()
        field("Новая ссылка").fill("https://example.test/renewed")
        button(p,"Сохранить изменения").click()
        expect(link("Открыть ссылку отправителя")).to_have_attribute("href","https://example.test/renewed")
        assert not p.url.endswith("scan=new")
        size(390)
        shot("request")
        size(1366)
        field("Задание врача").fill("Коронки 11, 12. Цирконий, оттенок А2.")
        stl=b"solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid fixture\n"
        field("Файлы сканов").set_input_files([
            dict(name="upper.stl",mimeType="application/octet-stream",buffer=stl),
            dict(name="lower.stl",mimeType="application/octet-stream",buffer=stl.replace(b"1 0 0",b"2 0 0"))])
        button(p,"Сохранить изменения").click()
        expect(link("Оформить наряд")).to_be_visible(timeout=30000)
        expect(link("Скачать")).to_have_count(2)
        expect(button(p,"Открыть 3D")).to_have_count(2)
        shot("files")
        button(p,"Открыть 3D").first.click()
        expect(p.get_by_role("combobox",name="Вторая модель")).to_be_visible()
        expect(link("Скачать оригинал")).to_have_attribute("href",re.compile("journal-scan-download"))
        expect(p.get_by_role("dialog").locator("canvas")).to_have_count(1)
        p.keyboard.press("Escape")
        link("Оформить наряд").click()
        expect(p.get_by_role("combobox",name="Клиника",exact=True)).to_be_disabled()
        expect(p.get_by_role("combobox",name="Врач",exact=True)).to_contain_text("Смирнова")
        expect(p.get_by_role("combobox",name="Филиал",exact=True)).to_be_disabled()
        add(p,"Коронка ZrO₂","Выбрать")
        field("Зубы FDI").fill("11 12")
        field("Оттенок").fill("A2")
        field("Срок").fill("2031-02-01")
        total=p.locator('[aria-live="polite"] strong.text-xl')
        expect(total).to_have_text(re.compile(r"9\s*000,00"))
        expect(p.get_by_text(re.compile("Черновик сохранён"))).to_be_visible()
        expect(button(p,"Принять наряд")).to_be_disabled()
        p.reload()
        expect(total).to_have_text(re.compile(r"9\s*000,00"))
        check=p.get_by_role("checkbox",name="Скан получен и проверен")
        check.check()
        expect(button(p,"Принять наряд")).to_be_enabled()
        size(390)
        shot("mobile")
        size(1366)
        shot("order")
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/journal/[0-9a-f-]{36}$"))
        assert len(saved)==1 and saved[0][1]=="journal-create"
        link("Исходные сканы и задание врача").click()
        expect(link("Открыть наряд № 1")).to_be_visible()
        link("К списку").click()
        enter()
        expect(link("Открыть наряд № 1")).to_be_visible()
        expect(p.get_by_role("status").filter(has_text="уже зарегистрирован")).to_be_visible()
        assert len(saved)==1 and not errors,(saved,errors)
        print("PASS incoming scans: administrator, expired link, missing assignment, two STL, protected patient-free draft, reload, price 9000, explicit confirmation, duplicate to original, 390/1366 px")
    except Exception:
        if p and not p.is_closed():
            shot("failure")
            print("Failure",p.url,errors,p.locator("body").inner_text()[-950:])
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
