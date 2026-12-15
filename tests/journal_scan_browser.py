"""First scan directly on the journal sheet. Real isolated CGI, test scanner."""


def fixture():
    from datetime import date
    from incoming_scans import fixture as with_scanner
    users,f=with_scanner()
    owner=users["email"]
    def create(teeth):
        scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
        price=owner.request("journal-quote",**scope)
        return owner.request("journal-create",dict(scope,version=price["version"],kind="single",branch=f["branch"],
            shade="A2",teeth=teeth,due_on=date.today().isoformat(),source="digital",handover_mode="self"))["id"]
    from smoke import mesh_upload
    from scan_replacement_browser import mesh
    one,two,pair=create(["11","12"]),create(["31"]),create(["21","22"])
    for name,file in (("upper.stl",mesh),("lower.stl",mesh.replace(b"vertex 1",b"vertex 2"))):
        mesh_upload(users["administrator"],pair,name,file)
    return users,dict(one=one,two=two,pair=pair)


def run(pw,peer,folder):
    from isolated_browser_client import session,button,expect
    from scan_replacement_browser import mesh
    f,visit,_,errors,browser=session(pw,peer)
    try:
        p=visit("administrator","journal")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        p.set_viewport_size(dict(width=390,height=680))
        row=p.locator('li:visible').filter(has=p.locator('a[href*="'+f["one"]+'"]'))
        row.get_by_role("button",name="Действия наряда №").click()
        p.get_by_role("menuitem",name="Добавить скан",exact=True).click()
        sheet=p.get_by_role("dialog")
        part=sheet.get_by_role("region",name="Скан из клиники")
        expect(part).to_be_visible()
        expect(sheet.locator('[data-part="action"]')).to_be_focused()
        expect(button(part,"Загрузить скан")).to_be_in_viewport()
        assert f["one"] in p.url
        expect(part.get_by_text("Скан уже проверен в другой программе")).to_have_count(0)
        expect(button(part,"Согласовать")).to_have_count(0)
        part.locator("input[type=file]").set_input_files(dict(name="upper.stl",mimeType="application/octet-stream",buffer=mesh))
        for w in (1366,390,320):
            p.set_viewport_size(dict(width=w,height=864))
            expect(part).to_contain_text("upper.stl")
            assert sheet.evaluate("node=>node.scrollWidth<=node.clientWidth+1")
            if w!=320:
                sheet.screenshot(path=folder/f"Dental-first-scan-{w}.png",animations="disabled")
        button(part,"Загрузить скан").click()
        expect(sheet).to_contain_text("Ждём владельца")
        expect(sheet.locator("[data-item-state]").first).to_contain_text("Ждём согласования CAD")
        expect(button(sheet,"Согласовать")).to_have_count(0)
        print("PASS administrator uploads from journal, 320 to 1366, two items waiting for approval",flush=True)
        owner=visit("email","journal/"+f["one"]+"?focus=action")
        approval=owner.get_by_role("dialog").get_by_role("region",name="Скан из клиники")
        expect(approval).to_contain_text("upper.stl")
        expect(approval).to_contain_text("На согласовании")
        expect(approval.get_by_role("link",name="Все файлы наряда")).to_have_attribute("href","#/orders/"+f["one"]+"?tab=files")
        expect(approval.get_by_role("textbox",name="Ссылка на скан или его номер в программе")).to_have_count(0)
        expect(button(approval,"Согласовать")).to_be_visible()
        owner.set_viewport_size(dict(width=390,height=844))
        assert approval.evaluate("node=>node.scrollWidth<=node.clientWidth+1")
        approval.screenshot(path=folder/"Dental-first-review-390.png",animations="disabled")
        button(approval,"Согласовать").click()
        for i in range(2):
            expect(owner.locator("[data-item-state]").nth(i)).to_contain_text("Можно начать")
        assert "/journal/"+f["one"] in owner.url
        print("PASS owner approves in same sheet, technician can start both items",flush=True)
        external=visit("email","journal/"+f["two"]+"?focus=action")
        panel=external.get_by_role("dialog").get_by_role("region",name="Скан из клиники")
        label="Ссылка на скан или его номер в программе"
        ref=panel.get_by_role("textbox",name=label)
        expect(panel.locator("input[type=file]")).to_be_attached()
        expect(ref).not_to_be_visible()
        panel.get_by_text("Скан уже проверен в другой программе").click()
        ref.fill("TEST-210")
        panel.get_by_role("checkbox").click()
        submit=button(panel,"Подтвердить проверку")
        expect(submit).to_be_enabled()
        ref.fill("TEST-211")
        expect(submit).to_be_disabled()
        panel.get_by_role("checkbox").click()
        submit.click()
        expect(external.locator("[data-item-state]")).to_contain_text("Можно начать")
        print("PASS external reference only after reconfirmation on change",flush=True)
        pair=visit("email","journal/"+f["pair"]+"?focus=action")
        pair.set_viewport_size(dict(width=390,height=844))
        review=pair.get_by_role("region",name="Проверка комплекта")
        expect(review).to_be_visible()
        assert review.evaluate("node=>node.scrollWidth<=node.clientWidth+1")
        review.screenshot(path=folder/"Dental-clinic-journal-390.png",animations="disabled")
        button(review,"Согласовать 2 скана").click()
        for i in range(2):
            expect(pair.locator("[data-item-state]").nth(i)).to_contain_text("Можно начать")
        assert "/journal/"+f["pair"] in pair.url
        tech=visit("technician","production/files?order="+f["pair"])
        expect(tech.get_by_text("Версия задания",exact=True)).to_have_count(2)
        expect(button(tech,"Согласовать 2 скана")).to_have_count(0)
        print("PASS owner approves both in journal, two items available, technician sees both source files",flush=True)
        assert not errors,errors
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
