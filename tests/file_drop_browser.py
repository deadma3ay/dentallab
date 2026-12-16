"""Drop real browser File objects into the office UI on isolated --order-entry and --scan-replacement labs."""
from isolated_browser_client import button,expect,launch,session


def drop_files(control,files,preview=None,disabled=False):
    zone=control.locator("xpath=ancestor::div[contains(@class,'file-zone')][1]")
    expect(zone).to_be_visible()
    transfer=control.page.evaluate_handle("""files=>{
        const dt=new DataTransfer()
        for (const [name,type,bytes] of files)
            dt.items.add(new File([new Uint8Array(bytes)],name,{type}))
        return dt
    }""",[(file["name"],file["mimeType"],list(file["buffer"])) for file in files])
    try:
        # File drag events must reach the native input without also triggering
        # any parent form drop handler. A text drag stays with the browser.
        for event in ("dragenter","dragover"):
            control.dispatch_event(event,{"dataTransfer":transfer})
        if disabled:
            expect(zone).not_to_have_attribute("data-dragging","true")
        else:
            expect(zone).to_have_attribute("data-dragging","true")
            if preview:
                zone.screenshot(path=preview,animations="disabled")
        control.dispatch_event("drop",{"dataTransfer":transfer})
        expect(zone).not_to_have_attribute("data-dragging","true")
    finally:
        transfer.dispose()


def run(pw,peer,folder):
    from scan_replacement_browser import mesh
    context,visit,saved,errors,browser=session(pw,peer)
    try:
        if context.get("order"):
            p=visit("doctor","orders/"+context["order"]+"?tab=files")
            form=p.get_by_role("region",name="Замена upper.stl")
            control=form.locator('input[name="mesh"]')
            expect(control).to_be_visible()
            assert control.evaluate("e=>e.required && !e.checkValidity()")
            item=dict(name="fixed.stl",buffer=mesh.replace(b"vertex 1",b"vertex 2"),mimeType="application/octet-stream")
            drop_files(control,[item])
            assert control.evaluate("""e=>{
                const data=new FormData(e.form)
                return e.checkValidity() && data.get("mesh").name==="fixed.stl" && !!data.get("replaces") && !!data.get("series")
            }""")
            for width in (320,1366):
                p.set_viewport_size(dict(width=width,height=820))
                assert form.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
            button(form,"Загрузить замену").click()
            expect(p.get_by_text("Версия 2 загружена для согласования",exact=True)).to_be_visible()
            expect(form).to_have_count(0)
            assert not errors,errors
            print("PASS required CAD file, native FormData, replaced version and upload",flush=True)
            return
        p=visit("email","orders/new")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        control=p.get_by_label("Прикрепить сканы",exact=True)
        zone=p.locator(".file-zone").filter(has=control)
        expect(control).to_be_visible()
        for width in (1600,1024,390,320):
            p.set_viewport_size(dict(width=width,height=820))
            assert zone.evaluate("e=>e.scrollWidth<=e.clientWidth+1 && e.getBoundingClientRect().right<=innerWidth")
            zone.screenshot(path=folder/f"Dental-file-zone-{width}.png",animations="disabled")
        p.set_viewport_size(dict(width=1366,height=768))
        upper=dict(name="upper.stl",buffer=mesh,mimeType="application/octet-stream")
        lower=dict(name="lower.STL",buffer=mesh.replace(b"vertex 1",b"vertex 2"),mimeType="application/octet-stream")
        invalid=dict(name="other.txt",buffer=b"text",mimeType="text/plain")
        with p.expect_file_chooser() as picker:
            control.click(position=dict(x=16,y=16))
        picker.value.set_files(upper)
        expect(button(p,"Убрать upper.stl")).to_be_visible()
        drop_files(control,[lower,invalid],folder/"Dental-file-zone-over.png")
        expect(p.get_by_role("list",name="Прикреплённые сканы").get_by_role("listitem")).to_have_count(2)
        expect(p.get_by_text("Принято 2 из 3")).to_be_visible()
        button(p,"Оставить только файлы из списка").click()
        drop_files(control,[upper])
        expect(p.get_by_text("В списке уже есть файл",exact=False)).to_be_visible()
        button(p,"Оставить только файлы из списка").click()
        for name in ("upper.stl","lower.STL"):
            button(p,"Убрать "+name).click()
        drop_files(control,[upper,lower])
        expect(p.get_by_role("list",name="Прикреплённые сканы").get_by_role("listitem")).to_have_count(2)
        expect(button(p,"Прислали ссылку")).to_have_count(0)
        expect(p.get_by_label("Ссылка на сканы",exact=True)).to_have_count(0)
        p.set_viewport_size(dict(width=320,height=820))
        assert zone.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
        print("PASS file chooser, drag highlight, batch append, duplicate, invalid format, remove, retry and no link input",flush=True)
        q=visit("email","clinics")
        button(q,"Добавить клинику").click()
        q.get_by_text("Распознать реквизиты",exact=True).click()
        req=q.get_by_label("Выбрать файл с реквизитами",exact=True)
        expect(req).to_be_visible()
        drop_files(req,[upper,lower])
        expect(q.get_by_text("Перетащите только один файл.")).to_be_visible()
        drop_files(req,[upper])
        expect(q.get_by_text("Неподходящий формат.",exact=False)).to_be_visible()
        req.evaluate("e=>e.disabled=true")
        drop_files(req,[invalid],disabled=True)
        expect(q.get_by_text("other.txt",exact=True)).to_have_count(0)
        req.evaluate("e=>e.disabled=false")
        drop_files(req,[invalid])
        expect(q.get_by_text("other.txt",exact=True)).to_be_visible()
        expect(button(q,"Заполнить форму")).to_be_enabled()
        button(q,"Убрать файл").click()
        expect(req).to_be_focused()
        expect(button(q,"Заполнить форму")).to_be_disabled()
        assert not errors and not saved,(errors,saved)
        print("PASS single-file guard, wrong extension, disabled, retry, remove and focus",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
