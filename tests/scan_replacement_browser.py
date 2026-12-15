"""Temporary CGI peer only. The clinic uploads two synthetic meshes to its own job."""
import re

mesh=b"solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid fixture\n"


def fixture():
    from datetime import date
    from incoming_scans import fixture as isolated_scanner
    from smoke import Client, mesh_upload
    users,f=isolated_scanner()
    owner=users["email"]
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=f["clinic"],clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    users["doctor"]=doctor
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    price=owner.request("journal-quote",**scope)
    order=owner.request("journal-create",dict(scope,version=price["version"],kind="single",branch=f["branch"],
        shade="A2",teeth=["11","12"],due_on=date.today().isoformat(),source="digital",handover_mode="self"))["id"]
    version=mesh_upload(doctor,order,"upper.stl",mesh)
    owner.request("cad-decision",dict(id=version["id"],decision="rejected",note="Нужен повторный скан верхней челюсти"))
    assert not any(n["type"]=="scan_verified" for n in users["technician"].request("notifications")["rows"])
    return users,dict(order=order)


def run(pw,peer,folder):
    from isolated_browser_client import button, check, choose, expect, session
    f,visit,_,errors,browser=session(pw,peer)
    try:
        job="orders/"+f["order"]
        admin=visit("administrator","journal")
        print("UI",admin.locator('script[src*="assets/index-"]').get_attribute("src"))
        button(admin,"Фильтры").click()
        drawer=admin.get_by_role("dialog")
        choose(admin,"Исполнитель","Техник смены (1)")
        drawer.get_by_text("Нужна замена",exact=True).click()
        button(drawer,"Применить").click()
        row=admin.get_by_role("table",name="Наряды").locator("tbody tr")
        expect(row).to_have_count(1)
        expect(row).to_contain_text("Нужна замена скана")
        expect(row.get_by_role("link",name="Заменить скан")).to_be_visible()
        admin.reload()
        expect(admin.get_by_text("Техник смены · Скан · Нужна замена",exact=True)).to_be_visible()
        expect(button(admin,"Исполнители")).to_have_count(0)
        admin.goto(admin.url.split("#")[0]+"#/production")
        sheet=admin.get_by_role("region",name="Загрузка техников")
        tech_link=button(sheet,"Открыть наряды · Техник смены")
        workload_row=tech_link.locator("xpath=ancestor::tr")
        expect(workload_row.locator('[data-label="Нарядов"]')).to_have_text("1")
        expect(workload_row.locator('[data-label="Заданий"]')).to_have_text("2")
        expect(sheet).to_contain_text("Осталось по плану")
        check(admin,sheet,folder,"workload","team")
        tech_link.click()
        expect(admin.get_by_role("table",name="Заказы").locator("tbody tr")).to_have_count(1)
        admin.goto(admin.url.split("#")[0]+"#/journal")
        expect(admin.get_by_text("Техник смены · Скан · Нужна замена",exact=True)).to_be_visible()
        staff=visit("email","technicians")
        button(staff,"Открыть наряды · Техник смены").click()
        expect(staff.get_by_text("Техник смены · Найдено 1",exact=True)).to_be_visible()
        expect(staff.get_by_role("table",name="Заказы").locator("tbody tr")).to_have_count(1)
        print("PASS 2 steps, 1 order, linked owner roster, journal administrator, planned minutes")
        tech=visit("technician","production?order="+f["order"])
        expect(tech.get_by_role("table",name="Производственные задания")).to_contain_text("Нужна замена скана")
        p=visit("doctor",job)
        summary=p.get_by_role("region",name="Скан наряда")
        button(summary,"Заменить скан").click()
        section=p.get_by_role("region",name="Замена upper.stl")
        expect(section).to_contain_text("повторный скан верхней челюсти")
        check(p,section,folder,"replace","scan")
        assert not button(p,"Согласовать").count()
        stale=visit("administrator",job+"?tab=files")
        expect(stale.get_by_role("region",name="Замена upper.stl")).to_be_visible()
        def send(page,content):
            form=page.get_by_role("region",name="Замена upper.stl")
            form.locator("input[type=file]").set_input_files(dict(name="renamed.stl",mimeType="application/octet-stream",buffer=content))
            button(form,"Загрузить замену").click()
        send(p,mesh)
        expect(p.get_by_text("Этот файл уже отклонён. Выберите исправленный скан.")).to_be_visible()
        send(p,mesh.replace(b"vertex 1",b"vertex 2"))
        expect(p.get_by_text("Версия 2 загружена для согласования",exact=True)).to_be_visible()
        expect(section).to_have_count(0)
        expect(p.get_by_text("upper.stl",exact=True)).to_be_visible()
        expect(p.get_by_text("Версия 2",exact=True)).to_be_visible()
        send(stale,mesh.replace(b"vertex 1",b"vertex 3"))
        expect(stale.get_by_text("Другой сотрудник уже загрузил замену.",exact=False)).to_be_visible()
        button(stale,"Обновить файлы").click()
        expect(stale.get_by_text("Версия 2",exact=True)).to_be_visible()
        expect(stale.get_by_role("region",name="Замена upper.stl")).to_have_count(0)
        admin.reload()
        expect(admin.get_by_text("Нарядов по этим условиям нет")).to_be_visible()
        detail=visit("administrator","journal/"+f["order"])
        expect(detail.get_by_role("dialog")).to_contain_text("Ждём владельца · согласовать скан")
        expect(detail.locator("[data-item-state]")).to_have_count(2)
        expect(detail.locator("[data-item-state]").first).to_contain_text("Ждём согласования CAD")
        tech.reload()
        expect(tech.get_by_role("table",name="Производственные задания")).to_contain_text("Ждём согласования CAD")
        owner=visit("email",job)
        button(owner.get_by_role("region",name="Скан наряда"),"Проверить скан").click()
        button(owner,"Согласовать").click()
        expect(owner.get_by_text("Согласован",exact=True)).to_be_visible()
        expect(owner.get_by_text("Версия 3",exact=True)).to_have_count(0)
        detail.reload()
        for i in range(2):
            part=detail.locator("[data-item-state]").nth(i)
            expect(part).to_contain_text("Назначено · Техник смены")
            expect(part).to_contain_text("Можно начать")
            expect(part).not_to_contain_text("В работе")
        print("PASS waiting for owner, two assigned parts after approval, no premature start")
        inbox=visit("technician","notifications")
        notice=inbox.get_by_role("link",name="Скан для вашего задания проверен",exact=True)
        expect(notice).to_have_count(1)
        notice.click()
        inbox.wait_for_url(re.compile(".*#/production\\?order="+f["order"]))
        table=inbox.get_by_role("table",name="Производственные задания")
        expect(table.get_by_text("Можно начать",exact=False)).to_have_count(2)
        table.screenshot(path=folder/"Dental-scan-ready.png",animations="disabled")
        assert not errors,errors
        print("PASS first rejection, scoped worker filter, clinic mobile replacement, renamed file, stale upload, owner approval, single alert, two ready steps")
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
