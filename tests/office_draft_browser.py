"""Ordinary draft recovery. Requires the disposable peer with --office-draft."""
import re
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
    first=upload()["id"]
    admin.request("cad-download",id=first,expect=404)
    assert upload()==dict(id=first,duplicate=True)
    other=mesh.replace(b"vertex 1",b"vertex 4")
    upload(content=other,status=409)
    state=admin.request(read,draft=d["draft_id"])
    assert state["scans"]==[dict(id=first,name="top.stl",size=len(mesh),key=keys[0])]
    assert "top.stl" not in str(admin.request(read))
    data=dict(form,draft_id=d["draft_id"],draft_revision=d["revision"],office_scans=[first])
    admin.request("new-order",data,expect=409)
    second=upload(i=1,content=other)["id"]
    admin.request("new-order",dict(data,office_scans=[second,first]),expect=409)
    data.update(office_scans=[first,second])
    code=token()
    result=admin.request("new-order",data,key=code)
    assert result["scan_count"]==2 and admin.request("new-order",data,key=code)==result
    files=owner.request("cad-files",order=result["id"])["files"]
    assert len(files)==2 and all(r["decision"]=="pending" for r in files)
    assert sorted(r["title"] for r in files)==["base","top"]
    for r in files:
        with owner.http.open(ORIGIN+"/api.php?action=cad-download&id="+r["version_id"],timeout=15) as response:
            assert response.read()==(mesh if r["title"]=="top" else other)
    upload(status=404)
    d=admin.request(save,dict(body=source))
    upload()
    d=admin.request(save,dict(d,body=dict(source,scan_keys=[],file_count=0)))
    assert not admin.request(read,draft=d["draft_id"])["scans"]
    upload(status=409)
    admin.request(clear,d)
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
        p.reload()
        expect(p.locator("body")).to_contain_text("Сканов в черновике · 2 из 2")
        expect(button(p,"Убрать top.stl")).to_be_visible()
        expect(button(p,"Убрать bottom.stl")).to_be_visible()
        expect(field("Оттенок")).to_have_value("A2")
        expect(field("Материал")).to_have_value("Диоксид циркония")
        expect(accept).to_be_enabled()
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
