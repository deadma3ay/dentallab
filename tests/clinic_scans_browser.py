"""Clinic file chooser and recovery using --clinic-scans and synthetic meshes only."""
import re
from isolated_browser_client import add,button,choose,expect,launch,session
from scan_replacement_browser import mesh


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    def file(name,content=mesh):
        return dict(name=name,mimeType="application/octet-stream",buffer=content)
    upper=file("upper.stl")
    lower=file("lower.stl",mesh.replace(b"vertex 1",b"vertex 3"))

    def form(role):
        p=visit(role,"orders/new")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        if role=="shared":
            choose(p,"Врач","Ким")
        else:
            expect(p.get_by_label("Врач",exact=True)).to_have_count(0)
        p.get_by_label("Срок",exact=True).fill(f["due"])
        expect(p.get_by_label("Название заказа")).to_be_hidden()
        add(p,"Коронка из циркония","Добавить в заказ")
        row=p.get_by_role("region",name="Работа 1",exact=True)
        choose(p,"Оттенок","A2")
        button(row,"11").click()
        button(row,"12").click()
        expect(p.get_by_role("region",name="Расчёт по каталогу")).to_contain_text(re.compile(r"8\s*400,00"))
        expect(button(p,"Создать заказ")).to_be_enabled()
        return p

    def snapshot(p,name):
        p.evaluate("()=>document.fonts.ready")
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),name
        p.screenshot(path=folder/("Dental-clinic-"+name+".png"),animations="disabled")
    def owner_set(order):
        page=visit("email","orders/"+order+"?tab=files")
        group=page.get_by_role("region",name="Проверка комплекта")
        expect(group).to_be_visible()
        return page,group
    try:
        if f["ordinary"]:
            p=visit("doctor","orders/new")
            print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
            choose(p,"Филиал","Центральный · Тестовая, 1")
            p.get_by_label("Срок",exact=True).fill(f["due"])
            p.get_by_label("Конструкция",exact=True).fill("Временная коронка")
            choose(p,"Единица расчёта","Отдельные изделия")
            p.get_by_label("Материал",exact=True).fill("диокс")
            p.get_by_role("option",name="Диоксид циркония",exact=True).click()
            choose(p,"Оттенок","A2")
            button(p,"11").click()
            picker=p.get_by_label("Прикрепить сканы",exact=True)
            picker.set_input_files(file("empty.stl",b""))
            expect(button(p,"Создать заказ")).to_be_disabled()
            button(p,"Продолжить без сканов").click()
            expect(button(p,"Создать заказ")).to_be_enabled()
            from file_drop_browser import drop_files
            drop_files(picker,[upper,lower])
            button(p,"Создать заказ").click()
            p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
            expect(p.get_by_text("Загружено сканов · 2 из 2",exact=False)).to_be_visible()
            assert len(saved)==1 and saved[0][2]["scan_count"]==2
            admin=visit("administrator","orders/"+saved[0][2]["id"]+"?tab=files")
            expect(admin.get_by_text("upper.stl",exact=True)).to_be_visible()
            expect(admin.get_by_text("lower.stl",exact=True)).to_be_visible()
            expect(button(admin,"Согласовать 2 скана")).to_have_count(0)
            oid=saved[0][2]["id"]
            stale,block=owner_set(oid)
            reviewer,individual=owner_set(oid)
            button(individual,"По отдельности").click()
            button(reviewer,"Вернуться к комплекту").click()
            button(individual,"По отдельности").click()
            expect(button(reviewer,"Согласовать")).to_have_count(2)
            button(reviewer,"Согласовать").first.click()
            expect(button(reviewer,"Согласовать")).to_have_count(1)
            button(block,"Согласовать 2 скана").click()
            expect(block).to_contain_text("Файлы или работы изменились")
            button(block,"Обновить список").click()
            expect(button(stale,"Согласовать")).to_have_count(1)
            expect(button(stale,"Согласовать 2 скана")).to_have_count(0)
            print("PASS one individual decision blocks obsolete approval in a second tab. Other scan still pending.",flush=True)
            assert not errors,errors
            print("PASS ordinary doctor, direct material search, empty file blocked, manual work and two attachments",flush=True)
            return
        p=form("doctor")
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        uploads=[]
        def interrupt(route):
            uploads.append("lower" if b"lower.stl" in route.request.post_data_buffer else "upper")
            if uploads==["upper","lower"]:
                return route.fulfill(status=503,json=dict(error="Ошибка связи"))
            route.fallback()
        p.route("**/api.php?action=clinic-scan-upload",interrupt)
        # Lose the first response only after the isolated database committed.
        p.evaluate("""() => {
            const original=window.fetch
            window.attempts=[]
            window.fetch=async (url,options)=>{
                const response=await original(url,options)
                if (url==='/api.php?action=new-order' && response.ok) {
                    window.attempts.push(options.headers['X-Request-Id'])
                    if(window.attempts.length===1) throw new TypeError('Lost response')
                }
                return response
            }
        }""")
        picker=p.get_by_label("Прикрепить сканы",exact=True)
        picker.set_input_files([upper,file("other.txt")])
        expect(button(p,"Создать заказ")).to_be_disabled()
        expect(button(p,"Продолжить без сканов")).to_be_visible()
        picker.set_input_files([upper,lower])
        choose(p,"Что передаёт клиника","Слепок или модель")
        dialog=p.get_by_role("dialog",name="Перейти к слепку или модели?")
        button(dialog,"Отмена").click()
        expect(button(p,"Убрать upper.stl")).to_be_visible()
        choose(p,"Что передаёт клиника","Слепок или модель")
        button(dialog,"Перейти к слепку").click()
        expect(picker).to_have_count(0)
        choose(p,"Что передаёт клиника","Скан или файл")
        expect(button(p,"Убрать upper.stl")).to_have_count(0)
        picker.set_input_files([upper,lower])
        for width in (320,390,1366):
            p.set_viewport_size(dict(width=width,height=844))
            p.evaluate("window.scrollTo(0,0)")
            p.mouse.move(0,0)
            snapshot(p,"scans-"+str(width))
        assert not uploads and not saved
        print("PASS invalid batch blocked, explicit removal, no transfer until submit, 320/390/1366",flush=True)
        button(p,"Создать заказ").click()
        expect(p.get_by_text("Заказ не отправлен.",exact=False)).to_contain_text("lower.stl")
        retry=button(p,"Повторить отправку")
        expect(retry).to_be_enabled()
        retry.scroll_into_view_if_needed()
        snapshot(p,"retry")
        assert not saved and uploads==["upper","lower"]
        retry.click()
        check=button(p,"Проверить отправку")
        expect(check).to_be_enabled()
        expect(picker).to_be_disabled()
        assert len(saved)==1 and uploads==["upper","lower","lower"]
        check.click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        ids=p.evaluate("window.attempts")
        assert len(ids)==2 and ids[0] and ids[0]==ids[1] and len(saved)==2 and saved[0]==saved[1]
        assert saved[0][2]["scan_count"]==2
        expect(p.get_by_text("Загружено сканов · 2 из 2",exact=False)).to_be_visible()
        print("PASS interruption after first file, resume only second, response lost after commit, same key and order returned",flush=True)
        admin=visit("administrator","orders/"+saved[0][2]["id"]+"?tab=files")
        for title in ("upper","lower"):
            expect(admin.locator("body")).to_contain_text(title)
        snapshot(admin,"received")
        expect(button(admin,"Согласовать 2 скана")).to_have_count(0)
        owner,group=owner_set(saved[0][2]["id"])
        for width in (320,390,1366):
            owner.set_viewport_size(dict(width=width,height=844))
            group.scroll_into_view_if_needed()
            assert group.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
            if width<1024:
                assert group.evaluate("e=>[...e.querySelectorAll('button,a')].every(b=>b.offsetHeight>=44&&b.offsetWidth>=44)")
            assert owner.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
            group.screenshot(path=folder/("Dental-clinic-review-"+str(width)+".png"),animations="disabled")
        button(group,"Открыть 3D · lower.stl").click()
        model=owner.get_by_role("dialog")
        expect(model).to_contain_text("1 из 2")
        expect(model.locator("canvas")).to_be_visible()
        expect(button(model,"Назад")).to_be_disabled()
        button(model,"Далее").click()
        expect(model).to_contain_text("upper.stl")
        expect(model).to_contain_text("2 из 2")
        expect(model.locator("canvas")).to_be_visible()
        expect(button(model,"Далее")).to_be_disabled()
        owner.screenshot(path=folder/"Dental-clinic-view.png",animations="disabled")
        button(model,"Назад").click()
        expect(model).to_contain_text("lower.stl")
        expect(model.locator("canvas")).to_be_visible()
        owner.keyboard.press("Escape")
        owner.evaluate("""() => {
            const original=window.fetch
            window.attempts=[]
            window.fetch=async (url,options)=>{
                const response=await original(url,options)
                if (url==='/api.php?action=cad-approve-set' && response.ok) {
                    window.attempts.push(options.headers['X-Request-Id'])
                    if(window.attempts.length===1) throw new TypeError('Lost response')
                }
                return response
            }
        }""")
        button(group,"Согласовать 2 скана").click()
        button(group,"Проверить решение").click()
        expect(owner.get_by_text("Согласован",exact=True)).to_have_count(2)
        attempts=owner.evaluate("window.attempts")
        assert len(attempts)==2 and attempts[0]==attempts[1] and attempts[0]
        print("PASS owner 320/390/1366, step through both 3D files, one approval, replay of lost confirmation",flush=True)
        shared=form("shared")
        shared.set_viewport_size(dict(width=390,height=844))
        shared.get_by_text("Название, срочность и номер работы",exact=True).click()
        shared.get_by_label("Название заказа").fill("Две коронки")
        shared.get_by_label("Номер работы в клинике").fill("TEST-K12")
        shared.get_by_text("Название, срочность и номер работы",exact=True).click()
        shared.get_by_label("Прикрепить сканы",exact=True).set_input_files([upper,lower])
        button(shared,"Убрать lower.stl").click()
        button(shared,"Создать заказ").click()
        shared.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(shared.locator("body")).to_contain_text("Две коронки")
        assert len(saved)==3 and saved[-1][2]["scan_count"]==1
        assert not errors,errors
        print("PASS administrator sees both scans, shared clinic chooses doctor and submits one file in one click on mobile",flush=True)
    except Exception:
        if "p" in locals(): snapshot(p,"debug")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
