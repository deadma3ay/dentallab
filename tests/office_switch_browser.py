"""Use the --office-input disposable peer. No calls to real clinics."""
import json
import re
from urllib.parse import quote


def run(pw,peer,folder):
    from isolated_browser_client import button,check,choose,expect,session
    from scan_replacement_browser import mesh
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","orders/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    def field(name):
        return p.get_by_label(name,exact=True)
    def ready():
        expect(button(p,"Отложить")).to_be_enabled()
    def draft():
        ready()
        token=re.search(r"draft=([0-9a-f-]{36})",p.url).group(1)
        return p.evaluate("""async id => {
            const r=await fetch('/api.php?action=office-draft&draft='+id)
            if(!r.ok) throw Error(r.status)
            return await r.json()
        }""",token)
    dialog=p.get_by_role("dialog")
    keep=button(dialog,"Оставить работы и зубы")
    clinic=field("Клиника")
    total=p.get_by_role("region",name="Приёмка наряда")
    try:
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Ким")
        button(p,"Вставить задание врача").click()
        field("Текст задания врача").fill(f["assignment"]+"\nСсылка на сканы: https://scans.example.test/private-marker")
        button(p,"Заполнить наряд").click()
        expect(total).to_contain_text(re.compile(r"9\s*000,00"))
        p.get_by_text("Дополнительно",exact=True).click()
        field("Название заказа").fill("Только для первой клиники")
        field("Номер работы в клинике").fill("К-991")
        choose(p,"Приоритет","Срочный")
        p.locator("input[type=file]").set_input_files(dict(name="scan.stl",mimeType="application/octet-stream",buffer=mesh))
        expect(p.locator("body")).to_contain_text("Сканов в черновике · 1 из 1")
        button(p,"Добавить работу вне прайса").click()
        field("Конструкция").last.fill("Текст вне прайса")
        field("Цена за ед., ₽").last.fill("500")
        choose(p,"Единица расчёта","Услуга")
        original=draft()
        old=original["body"]
        assert old["reference"]=="К-991" and old["assignment"] and old["doctor_id"] and old["branch"]
        assert original["scans"] and old["source_url"].endswith("private-marker") and len(old["rows"])==2
        url=p.url+"&from="+quote("#/clinics/"+old["clinic"]+"?mode=orders",safe="")
        p.goto(url)
        p.reload()
        expect(clinic).to_have_value("Белая линия")
        expect(button(p,"Убрать scan.stl")).to_be_visible()
        choose(p,"Клиника","Апрель")
        expect(dialog).to_contain_text("Работы вне прайса не перенесутся")
        expect(keep).to_be_enabled()
        expect(dialog).to_contain_text("Коронка из циркония × 2 · зубы 11, 12")
        expect(dialog).not_to_contain_text("Текст вне прайса")
        expect(dialog).to_contain_text(re.compile(r"Было 9\s*000,00.*Станет 8\s*600,00"))
        check(p,dialog,folder,"choice","switch")
        button(dialog,"Отмена").click()
        assert draft()["body"]==old
        expect(clinic).to_have_value("Белая линия")
        expect(field("Оттенок").first).to_have_value("A2")
        print("PASS 9000 to 8600 preview excludes manual text, six sizes, cancel leaves draft and scan intact",flush=True)
        field("Зубы FDI").first.fill("11, 1")
        choose(p,"Клиника","Апрель")
        expect(dialog).to_contain_text("проверьте номера зубов")
        expect(keep).to_have_count(0)
        button(dialog,"Отмена").click()
        field("Зубы FDI").first.fill("11, 12")
        p.route("**/*reprice=*",lambda route:route.fulfill(json={"rows":[],"count":0}),times=1)
        choose(p,"Клиника","Апрель")
        expect(dialog).to_contain_text("изменилась или недоступна")
        expect(keep).to_have_count(0)
        button(dialog,"Отмена").click()
        expect(field("Зубы FDI").first).to_have_value("11, 12")
        p.route("**/*reprice=*",lambda route:route.fulfill(status=503,json={"error":"Цена временно недоступна"}),times=1)
        choose(p,"Клиника","Апрель")
        expect(dialog).to_contain_text("Цена временно недоступна")
        expect(keep).to_have_count(0)
        button(dialog,"Проверить цены ещё раз").click()
        keep.click()
        expect(clinic).to_have_value("Апрель")
        expect(field("Врач")).to_have_value("Не указан")
        expect(field("Филиал")).to_have_value("Основной · Переулок, 2")
        expect(total).to_contain_text(re.compile(r"8\s*600,00"))
        expect(field("Оттенок")).to_have_value("")
        expect(field("Срок")).to_have_value("")
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(field("Количество")).to_have_value("2")
        new=draft()
        body=new["body"]
        assert "from=" not in p.url and not saved
        assert original["draft_id"]==new["draft_id"] and not new["scans"]
        assert body["clinic"]!=old["clinic"] and body["branch"]!=old["branch"] and body["priority"]=="normal"
        assert body["samples"]=={"mode":"pending"} and not body.get("scan_keys")
        for key in ["doctor","doctor_id","assignment","title","reference","due","source_url","file_count","selection","pickup"]:
            assert not body.get(key),key
        row,=body["rows"]
        assert row["key"]!=old["rows"][0]["key"] and row["shown_price"]==430000
        assert row["shown_revision"]!=old["rows"][0]["shown_revision"]
        assert row["catalog_id"]==old["rows"][0]["catalog_id"] and row["teeth"]=="11 12"
        for key in ["material","shade","work_content","implant_system","price"]:
            assert not row.get(key),key
        for marker in ["Текст вне прайса","К-991","Только для первой","private-marker",old["doctor_id"],old["branch"],old["clinic"]]:
            assert marker not in json.dumps(new,ensure_ascii=False)
        p.reload()
        expect(total).to_contain_text(re.compile(r"8\s*600,00"))
        expect(field("Оттенок")).to_have_value("")
        expect(button(p,"Убрать scan.stl")).to_have_count(0)
        check(p,p.get_by_role("region",name="Работа 1",exact=True),folder,"result","switch")
        print("PASS partial FDI and unavailable work held, retry after failed quote, new price and keys only, no old route, manual work, scan, link or doctor after reload",flush=True)
        clinic.fill("ким")
        p.get_by_role("option",name="Ким · Белая линия").click()
        expect(dialog).to_contain_text("Белая линия · Ким")
        expect(dialog).to_contain_text(re.compile(r"Станет 9\s*000,00"))
        keep.click()
        expect(field("Врач")).to_have_value("Ким")
        expect(field("Филиал")).to_have_value("")
        choose(p,"Филиал","Западный · Тестовая, 2")
        field("Срок").fill("05022031")
        choose(p,"Оттенок","A2")
        expect(button(p,"Принять наряд")).to_be_enabled()
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}$"))
        assert len(saved)==1 and saved[0][2]["total"]==900000 and not errors,(saved,errors)
        print("PASS new doctor selected explicitly, new branch, 2 crowns, one accepted order at 9000",flush=True)
    except Exception:
        print("page errors",errors,flush=True)
        p.screenshot(path=folder/"Dental-switch-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
