"""Private scan links. Only the disposable CGI peer may receive these requests."""
import re
import uuid


def fixture():
    from incoming_scans import fixture as incoming
    from journal_shift import toggle
    from smoke import ORIGIN, mesh_upload
    from scan_replacement_browser import mesh
    assert ORIGIN=="https://dental.invalid"
    users,f=incoming()
    toggle(f["lab"],False)
    owner,admin,tech=[users[k] for k in ("email","administrator","technician")]
    second=owner.request("clinic",dict(name="Апрель"))["id"]
    clinic=f["clinic"]
    work=owner.request("catalog-item",dict(name="Коронка из циркония",sku="TWO",unit="шт.",price="4500",
        material="Диоксид циркония",journal_kind="single"))["id"]
    owner.request("production-template",dict(id=work,steps=[dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
    save,read="office-draft-save","office-draft"
    url="https://scans.example.test/pack?key=private-marker"
    body=dict(clinic=clinic,source="digital",priority="normal",rows=[],source_url=url,samples=dict(mode="pending"))
    for bad in ["http://example.test/pack","file:///tmp/test","https://u:p@example.test","https://example.test/"+"x"*2050]:
        admin.request(save,dict(body=dict(body,source_url=bad)),expect=422)
    admin.request(save,dict(body=dict(body,source="physical")),expect=422)
    admin.request(save,dict(body=dict(body,link_expired="yes")),expect=422)
    d=admin.request(save,dict(body=body))
    token=d["draft_id"]
    owner.request(read,draft=token,expect=404)
    tech.request(read,draft=token,expect=403)
    def status(expected):
        state=admin.request(read)
        assert "private-marker" not in str(state) and "source_url" not in str(state)
        assert state["rows"][0]["link_state"]==expected
    status("download")
    assert admin.request(read,draft=token)["body"]["source_url"]==url
    admin.request(save,dict(d,body=dict(body,clinic=second)),expect=409)
    admin.request(save,dict(d,body={k:v for k,v in body.items() if k!="source_url"}),expect=409)
    sku,=admin.request("catalog",clinic=clinic,q="TWO")["rows"]
    data=dict(clinic=clinic,branch=f["branch"],doctor_id=f["doctors"][0],title=sku["name"],
        entry_units=True,source="digital",priority="normal",due_on="2031-02-01",accept_now=True,
        expected_total=900000,items=[dict(catalog_id=work,quantity=2,unit_mode="single",teeth="11 12",
        shade="A2",entry_revision=sku["entry_revision"],catalog_price=sku["price"])])
    def submit(expect,**fields):
        return admin.request("new-order",dict(data,draft_id=token,draft_revision=d["revision"],**fields),expect=expect)
    submit(409)
    submit(409,accept_now=False)
    d=admin.request(save,dict(d,body=dict(body,link_expired=True)))
    status("expired")
    submit(409)
    admin.request(save,dict(d,body=body),expect=422)
    assert not admin.request("orders")["count"]
    k=str(uuid.uuid4())
    updated=dict(body,source_url=url+"-2",scan_keys=[k],file_count=1,selection=str(uuid.uuid4()))
    d=admin.request(save,dict(d,body=updated))
    status("download")
    submit(409)
    target=dict(clinic=clinic,selection=updated["selection"],scan_key=k)
    uploaded=mesh_upload(admin,token,"test.stl",mesh,draft_upload=target)
    status("attached")
    submit(409)
    result=submit(200,office_scans=[uploaded["id"]])
    assert result["scan_count"]==1 and result["total"]==900000
    card=owner.request("order",id=result["id"])
    assert "private-marker" not in str(card) and "source_url" not in str(card)
    assert not admin.request(read)["count"]
    admin.request(read,draft=token,expect=404)
    print("PASS private link, stale and cross-clinic attempts refused, no registration from URL, expired and replaced, checked attachment only, no link in order",flush=True)
    return users,dict(url=url)


def run(pw,peer,folder):
    from draft_tabs_browser import draft_links,open_drafts,resume_back
    from isolated_browser_client import button,check,choose,expect,session
    from scan_replacement_browser import mesh
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","orders/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    seen=[]
    p.on("request",lambda r:seen.append(r.url))
    def field(name):
        return p.get_by_label(name,exact=True)
    def defer():
        expect(button(p,"Отложить")).to_be_enabled()
    def resume(status):
        defer()
        button(p,"Отложить").click()
        table=open_drafts(p,1)
        expect(table).to_contain_text(status)
        expect(table).not_to_contain_text("private-marker")
        draft_links(table).click()
        defer()
        resume_back(p)
    try:
        choose(p,"Клиника","Белая линия")
        choose(p,"Филиал","Центральный · Тестовая, 1")
        choose(p,"Врач","Ким")
        button(p,"Вставить задание врача").click()
        assignment=field("Текст задания врача")
        text="Артикул: TWO\nЗубы: 11, 12\nОттенок: A2\nСрок: 05.02.2031"
        assignment.fill(text+"\nСсылка на сканы: "+f["url"])
        expect(assignment).to_have_value(text)
        panel=p.get_by_role("region",name="Ссылка из черновика")
        expect(button(p,"Прислали ссылку")).to_have_count(0)
        expect(field("Ссылка на сканы")).to_have_count(0)
        expect(panel).to_have_count(0)
        expect(p.get_by_text("Ссылка исключена из задания.",exact=False)).to_be_visible()
        button(p,"Заполнить наряд").click()
        expect(button(p,"Принять наряд")).to_be_enabled()
        defer()
        p.reload()
        expect(field("Оттенок")).to_have_value("A2")
        expect(field("Количество")).to_have_value("2")
        expect(field("Срок")).to_have_value("05.02.2031")
        expect(panel).to_have_count(0)
        defer()
        # Emulate an older client saving a private URL to the disposable peer.
        # Reload restores normal fetch before checking the saved draft.
        p.evaluate("""url=>{
            const send=window.fetch.bind(window)
            window.fetch=(path,options)=>{
                if (String(path).includes('action=office-draft-save')) {
                    const data=JSON.parse(options.body)
                    data.body.source_url=url
                    options={...options,body:JSON.stringify(data)}
                }
                return send(path,options)
            }
        }""",f["url"])
        with p.expect_response(lambda r:"action=office-draft-save" in r.url) as reply:
            field("Количество").fill("3")
        assert reply.value.ok
        defer()
        p.reload()
        open_link=panel.get_by_role("link",name="Открыть scans.example.test")
        expect(open_link).to_have_attribute("href",f["url"])
        expect(open_link).to_have_attribute("rel","noopener noreferrer")
        expect(open_link).to_have_attribute("referrerpolicy","no-referrer")
        field("Количество").fill("2")
        resume("Нужно скачать файлы")
        expect(open_link).to_have_attribute("href",f["url"])
        check(p,panel,folder,"legacy","link")
        choose(p,"Что передаёт клиника","Слепок или модель")
        button(p.get_by_role("dialog"),"Отмена").click()
        expect(open_link).to_be_visible()
        with p.expect_response(lambda r:"action=office-draft-save" in r.url) as reply:
            button(panel,"Убрать ссылку").click()
        assert reply.value.ok
        defer()
        p.reload()
        expect(field("Количество")).to_have_value("2")
        expect(panel).to_have_count(0)
        field("Прикрепить сканы").set_input_files(dict(name="scan.stl",mimeType="application/octet-stream",buffer=mesh))
        expect(p.locator("body")).to_contain_text("Сканов в черновике · 1 из 1")
        defer()
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}"))
        assert len(saved)==1 and saved[0][2]["total"]==900000 and saved[0][2]["scan_count"]==1
        assert not any("private-marker" in u or "scans.example.test" in u for u in seen)
        assert not errors,errors
        print("PASS new order without URL, paste ignored, legacy draft resume and removal, checked file only, no external fetch",flush=True)
    except Exception:
        p.screenshot(path=folder/"Dental-link-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
