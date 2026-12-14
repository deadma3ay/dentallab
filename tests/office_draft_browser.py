"""Ordinary draft recovery. Requires the disposable peer with --office-draft."""
import hashlib
import re
import struct
import uuid


def fixture():
    from office_intake_browser import fixture as ordinary
    from smoke import ORIGIN
    assert ORIGIN=="https://dental.invalid"
    users,f=ordinary()
    admin,owner,tech=[users[k] for k in ("administrator","email","technician")]
    save,read,clear="office-draft-save","office-draft","office-draft-clear"
    scope=dict(clinic=f["clinic"])
    sku,=admin.request("catalog",**scope,active="1",q="TWO")["rows"]
    branch=admin.request("clinic-branches",**scope)[0]["id"]
    row=dict(key=str(uuid.uuid4()),catalog_id=sku["id"],shown_price=450001,shown_revision=sku["entry_revision"],
        teeth="11 12",count="1",shade="A2",name="fake",catalog=dict(price=1))
    body=dict(**scope,branch=branch,source="digital",priority="normal",rows=[row],reference="K-566",samples={"mode":"pending"},
        file_names=["local-only.stl"],due="2031-02-01")
    before=admin.request("orders")
    reserved=owner.request("stock")
    key=str(uuid.uuid4())
    a=admin.request(save,dict(body=body),key=key)
    assert a==admin.request(save,dict(body=body),key=key)
    assert admin.request("orders")==before and owner.request("stock")==reserved
    assert owner.request(read)["count"]==0 and admin.request(read)["count"]==1
    assert "K-566" not in str(admin.request(read))
    owner.request(read,draft=a["draft_id"],expect=404)
    owner.request(clear,a,expect=409)
    tech.request(read,expect=403)
    tech.request(save,dict(body=body),expect=403)
    state=admin.request(read,draft=a["draft_id"])
    assert "local-only" not in str(state) and "fake" not in str(state)
    assert state["body"]["rows"][0]["catalog"]["price"]==450000
    admin.request(save,dict(body=dict(body,branch=str(uuid.uuid4()))),expect=422)
    b=admin.request(save,dict(a,body=body))
    admin.request(save,dict(a,body=body),expect=409)
    admin.request(clear,a,expect=409)
    form=dict(**scope,branch=branch,entry_units=True,source="digital",title=sku["name"],priority="normal",
        due_on="2031-02-01",draft_id=b["draft_id"],draft_revision=b["revision"],items=[
            dict(catalog_id=sku["id"],quantity=2,unit_mode="single",teeth="11 12",shade="A2",catalog_price=sku["price"])])
    admin.request("new-order",dict(form,draft_revision=a["revision"]),expect=409)
    admin.request("new-order",dict(form,title=""),expect=422)
    assert admin.request(read,draft=b["draft_id"])["revision"]==b["revision"]
    request_key=str(uuid.uuid4())
    new=admin.request("new-order",form,key=request_key)
    assert new==admin.request("new-order",form,key=request_key)
    admin.request("new-order",form,expect=409)
    assert admin.request(read)["count"]==0
    assert admin.request("orders")["count"]==before["count"]+1
    print("PASS private by employee, denied technician, stale save/delete/submit, rollback, replay, one order, no draft reservations",flush=True)
    from smoke import mesh_upload
    from scan_replacement_browser import mesh
    def token():
        return str(uuid.uuid4())
    keys=[token(),token()]
    source=dict(body,scan_keys=keys,selection=token(),file_count=2)
    d=admin.request(save,dict(body=source))
    def upload(client=admin,i=0,content=mesh,status=200,**changes):
        target=dict(scope,selection=source["selection"],scan_key=keys[i])
        target.update(changes)
        return mesh_upload(client,d["draft_id"],("top.stl","base.stl")[i],content,expect=status,draft_upload=target)
    upload(tech,status=403)
    upload(owner,status=404)
    upload(content=b"bad",status=422)
    upload(status=409,scan_key=token())
    upload(status=409,selection=token())
    initial=upload()
    first=initial["id"]
    assert initial["sha256"]==hashlib.sha256(mesh).hexdigest()
    admin.request("cad-download",id=first,expect=404)
    assert upload()==dict(initial,duplicate=True)
    download="office-draft-download"
    address=dict(id=first,draft=d["draft_id"])
    def original(scan,content):
        url=ORIGIN+"/api.php?action="+download+"&draft="+d["draft_id"]+"&id="+scan
        with admin.http.open(url,timeout=10) as response:
            assert response.headers["Content-Type"]=="application/octet-stream"
            assert response.headers["Cache-Control"]=="no-store"
            assert "attachment;" in response.headers["Content-Disposition"]
            assert int(response.headers["Content-Length"])==len(content)
            assert response.read()==content
    original(first,mesh)
    owner.request(download,**address,expect=404)
    tech.request(download,**address,expect=403)
    admin.request(download,draft=token(),id=first,expect=404)
    admin.request(download,draft=d["draft_id"],id=token(),expect=404)
    other=mesh.replace(b"vertex 1",b"vertex 4")
    upload(content=other,status=409)
    state=admin.request(read,draft=d["draft_id"])
    assert state["scans"]==[dict(id=first,name="top.stl",size=len(mesh),key=keys[0],sha256=initial["sha256"])]
    assert state["revision"]==d["revision"]
    assert "top.stl" not in str(admin.request(read))
    data=dict(form,draft_id=d["draft_id"],draft_revision=d["revision"],office_scans=[first])
    admin.request("new-order",data,expect=409)
    second=upload(i=1,content=other)["id"]
    original(second,other)
    admin.request("new-order",dict(data,office_scans=[second,first]),expect=409)
    data.update(office_scans=[first,second])
    code=token()
    result=admin.request("new-order",data,key=code)
    admin.request(download,**address,expect=404)
    assert result["scan_count"]==2 and admin.request("new-order",data,key=code)==result
    files=owner.request("cad-files",order=result["id"])["files"]
    assert len(files)==2 and all(r["decision"]=="pending" for r in files)
    assert sorted(r["title"] for r in files)==["base","top"]
    for r in files:
        with owner.http.open(ORIGIN+"/api.php?action=cad-download&id="+r["version_id"],timeout=15) as response:
            assert response.read()==(mesh if r["title"]=="top" else other)
    upload(status=404)
    d=admin.request(save,dict(body=source))
    settings=owner.request("settings")
    assert settings["viewer_enabled"] is True
    for denied in (admin,tech):
        denied.request("settings-viewer",dict(enabled=False),expect=403)
    owner.request("settings-viewer",dict(enabled="false"),expect=422)
    request_key=token()
    for _ in range(2):
        assert owner.request("settings-viewer",dict(enabled=False),key=request_key)==dict(viewer_enabled=False)
    assert owner.request("settings")==dict(settings,viewer_enabled=False)
    binary=b"Dental".ljust(80,b"\x00")+struct.pack("<I12fH",1,0,0,1,0,0,0,1,0,0,0,1,0,0)
    hidden=upload(content=binary)
    assert hidden["sha256"] is None
    assert admin.request(read,draft=d["draft_id"])["scans"][0]["sha256"] is None
    original(hidden["id"],binary)
    assert owner.request("settings-viewer",dict(enabled=True))==dict(viewer_enabled=True)
    assert owner.request("settings")==settings
    print("PASS owner alone can set 3D, repeated command, bank and stock settings unchanged",flush=True)
    assert admin.request(read,draft=d["draft_id"])["scans"][0]["sha256"]==hashlib.sha256(binary).hexdigest()
    d=admin.request(save,dict(d,body=dict(source,scan_keys=[],file_count=0)))
    admin.request(download,draft=d["draft_id"],id=hidden["id"],expect=404)
    assert not admin.request(read,draft=d["draft_id"])["scans"]
    upload(status=409)
    admin.request(clear,d)
    d=admin.request(save,dict(body=source))
    removed=upload()["id"]
    admin.request(clear,d)
    admin.request(download,draft=d["draft_id"],id=removed,expect=404)
    print("PASS draft originals byte exact including binary STL, viewer setting, private scope, revoked on removal, deletion and registration",flush=True)
    print("PASS private draft uploads, validation, deduplication, removal, stale keys, atomic registration, pending review and byte match",flush=True)
    return users,dict(change=admin.request(save,dict(body=body))["draft_id"])


def run(pw,peer,folder):
    from isolated_browser_client import button,check,choose,expect,session
    from scan_replacement_browser import mesh
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","orders/new?draft="+f["change"])
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    def field(name):
        return p.get_by_label(name,exact=True)
    def saved_state():
        expect(button(p,"Отложить")).to_be_enabled()
    try:
        accept=button(p,"Принять наряд")
        expect(p.get_by_text("Цена изменилась",exact=False)).to_be_visible()
        expect(accept).to_be_disabled()
        button(p,"Применить изменения").click()
        saved_state()
        button(p,"Удалить черновик").click()
        button(p,"Удалить").click()
        expect(p.get_by_role("link",name="Новый наряд",exact=True)).to_be_visible()
        p.get_by_role("link",name="Новый наряд",exact=True).click()
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Смирнова")
        field("Срок").fill("03022031")
        field("Работа из прайса").fill("TWO")
        p.get_by_role("option",name=re.compile("TWO")).click()
        button(p,"11").click()
        button(p,"12").click()
        choose(p,"Оттенок","A2")
        p.get_by_text("Дополнительно",exact=True).click()
        field("Номер работы в клинике").fill("ABC-27")
        file=lambda name,content:dict(name=name,mimeType="application/octet-stream",buffer=content)
        p.locator("input[type=file]").set_input_files([file("top.stl",mesh),file("bottom.stl",mesh.replace(b"vertex 1",b"vertex 3"))])
        saved_state()
        link=p.url
        assert "#/orders/new?draft=" in link
        scans=p.get_by_role("list",name="Прикреплённые сканы")
        def preview(width,restored=False):
            p.set_viewport_size(dict(width=width,height=820))
            expect(scans).to_be_visible()
            expect(scans.get_by_role("link")).to_have_count(2)
            assert scans.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
            if width<1024:
                assert scans.evaluate("el=>[...el.querySelectorAll('button,a')].every(b=>b.offsetHeight>=44)")
                assert button(scans,"Убрать top.stl").bounding_box()["y"]<button(scans,"Открыть 3D · top.stl").bounding_box()["y"]
            scans.screenshot(path=folder/f"Dental-draft-files-{width}.png",animations="disabled")
            first=scans.get_by_role("link",name="Скачать top.stl").get_attribute("href")
            second=scans.get_by_role("link",name="Скачать bottom.stl").get_attribute("href")
            assert first!=second and all("office-draft-download&draft="+link.split("draft=")[1]+"&id=" in url for url in (first,second))
            button(scans,"Открыть 3D · top.stl").click()
            viewer=p.get_by_role("dialog")
            def verify(name,url):
                expect(viewer).to_contain_text(name+" · черновик")
                expect(viewer.locator("canvas")).to_be_visible()
                expect(viewer.get_by_role("link",name="Скачать оригинал")).to_have_attribute("href",url)
                assert viewer.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
            verify("top.stl",first)
            expect(viewer).to_contain_text("1 из 2")
            if width==1366:
                choose(p,"Вторая модель","bottom.stl · черновик")
                expect(viewer.locator("canvas")).to_be_visible()
                expect(viewer.get_by_role("slider",name=re.compile("Видимость первой модели"))).to_be_visible()
            button(viewer,"Далее").click()
            verify("bottom.stl",second)
            expect(viewer.get_by_role("combobox",name="Вторая модель")).to_have_value("Без наложения")
            expect(viewer).to_contain_text("2 из 2")
            if restored:
                viewer.screenshot(path=folder/f"Dental-draft-view-{width}.png",animations="disabled")
            button(viewer,"Назад").click()
            verify("top.stl",first)
            p.keyboard.press("Escape")
            expect(viewer).to_have_count(0)
            expect(accept).to_be_enabled()
            assert p.url==link and not saved
        preview(1366)
        button(p,"Отложить").click()
        p.get_by_role("button",name=re.compile("Мои черновики.*1")).click()
        modal=p.get_by_role("dialog",name="Мои черновики")
        expect(modal).to_contain_text("Смирнова")
        expect(modal).not_to_contain_text("ABC-27")
        check(p,modal,folder,"list","office-draft")
        p.get_by_role("link",name="Продолжить",exact=True).click()
        expect(field("Оттенок")).to_have_value("A2")
        expect(field("Номер работы в клинике")).to_have_value("ABC-27")
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(field("Срок")).to_have_value("03.02.2031")
        expect(field("Врач")).to_have_value("Смирнова")
        expect(field("Филиал")).to_have_value("Центральный · Тестовая, 1")
        expect(p.get_by_text("Для приёмки укажите",exact=False)).to_have_count(0)
        expect(accept).to_be_enabled()
        expect(button(p,"Убрать top.stl")).to_be_visible()
        expect(button(p,"Убрать bottom.stl")).to_be_visible()
        owner=visit("email","settings")
        controls=owner.get_by_role("region",name="Просмотр сканов в 3D")
        button(controls,"Выключить 3D").click()
        expect(controls).to_contain_text("Просмотр выключен")
        owner.reload()
        expect(button(controls,"Включить 3D")).to_be_enabled()
        owner.set_viewport_size(dict(width=320,height=810))
        assert controls.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
        controls.screenshot(path=folder/"Dental-draft-setting-320.png",animations="disabled")
        p.reload()
        expect(p.locator("body")).to_contain_text("Сканов в черновике · 2 из 2")
        expect(scans.get_by_role("button",name=re.compile("Открыть 3D"))).to_have_count(0)
        expect(scans.get_by_role("link",name="Скачать top.stl")).to_be_visible()
        button(controls,"Включить 3D").click()
        expect(controls).to_contain_text("Просмотр включён")
        owner.reload()
        expect(button(controls,"Выключить 3D")).to_be_enabled()
        owner.set_viewport_size(dict(width=1366,height=768))
        controls.screenshot(path=folder/"Dental-draft-setting-1366.png",animations="disabled")
        owner.close()
        print("PASS owner setting on desktop and phone, off retains original, changes survive reload",flush=True)
        p.reload()
        expect(p.locator("body")).to_contain_text("Сканов в черновике · 2 из 2")
        expect(button(p,"Убрать top.stl")).to_be_visible()
        expect(button(p,"Убрать bottom.stl")).to_be_visible()
        expect(field("Оттенок")).to_have_value("A2")
        expect(field("Материал")).to_have_value("Диоксид циркония")
        expect(accept).to_be_enabled()
        preview(390,True)
        preview(320,True)
        print("PASS open both draft scans before registration, original URLs, resume and reload, 1366/390/320, no accidental save",flush=True)
        check(p,p.locator("form.order-entry"),folder,"restored","office-draft")
        print("PASS revised tariff warning and deletion, resume clinic, branch, doctor, FDI, shade, reference, due date and both files, six sizes",flush=True)
        other=visit("administrator",link.split("#/")[1])
        expect(button(other,"Прикрепить позже")).to_have_count(0)
        expect(button(other,"Принять наряд")).to_be_enabled()
        expect(button(other,"Убрать top.stl")).to_be_visible()
        expect(button(other,"Убрать bottom.stl")).to_be_visible()
        expect(button(other,"Отложить")).to_be_enabled()
        field("Номер работы в клинике").fill("ABC-28")
        saved_state()
        button(other,"Убрать top.stl").click()
        expect(other.get_by_text("Черновик уже изменили",exact=False)).to_be_visible()
        expect(button(other,"Принять наряд")).to_be_disabled()
        accept.click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        expect(p.get_by_role("table",name="Позиции заказа").locator("tbody tr")).to_have_count(2)
        assert len([r for r in saved if r[1]=="new-order"])==1
        expect(p.locator("body")).to_contain_text("Загружено сканов · 2 из 2")
        button(other,"Открыть 3D · bottom.stl").click()
        stale=other.get_by_role("dialog")
        expect(stale).to_contain_text("Скан больше не доступен в черновике")
        expect(stale.locator("canvas")).to_have_count(0)
        other.keyboard.press("Escape")
        p.goto(link)
        expect(p.locator("body")).to_contain_text("Черновик недоступен")
        assert not errors,errors
        print("PASS both files restored on reload and second session, stale removal blocked, one accepted order, consumed link closed",flush=True)
        p.goto(link.split("?")[0])
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Указать вручную")
        field("ФИО врача").fill("Тестовый врач")
        field("Срок").fill("04022031")
        choose(p,"Что передаёт клиника","Слепок или модель")
        button(p,"Уже в лаборатории").click()
        field("Кто передал").fill("Администратор")
        button(p,"Добавить работу вне прайса").click()
        field("Конструкция").fill("Работа по образцу")
        choose(p,"Единица расчёта","Отдельные изделия")
        field("Цена за ед., ₽").fill("901,25")
        button(p,"14").click()
        button(p,"15").click()
        saved_state()
        p.route("**/api.php?action=office-draft-save",lambda route:route.fulfill(
            status=503,content_type="application/json",body='{"error":"Временно нет связи"}'),times=1)
        field("Оттенок").fill("Spec-27")
        button(p,"Повторить сохранение").click()
        saved_state()
        p.reload()
        expect(field("ФИО врача")).to_have_value("Тестовый врач")
        expect(field("Кто передал")).to_have_value("Администратор")
        expect(field("Конструкция")).to_have_value("Работа по образцу")
        expect(field("Цена за ед., ₽")).to_have_value("901,25")
        expect(field("Количество")).to_have_value("2")
        expect(field("Оттенок")).to_have_value("Spec-27")
        saved_state()
        assert not errors,errors
        print("PASS interrupted save, retry, reload with manual doctor, physical handoff, two teeth, custom price and shade",flush=True)
    except Exception:
        p.screenshot(path=folder/"office-draft-failure.png")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
