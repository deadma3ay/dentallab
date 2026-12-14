"""One recipient field and pasted work requests on --journal-input."""
import json
import re
import uuid


def fixture():
    from incoming_scans import fixture as incoming
    from journal_shift import toggle
    from smoke import ORIGIN
    assert ORIGIN=="https://dental.invalid"
    users,f=incoming()
    owner,admin,tech=[users[k] for k in ("email","administrator","technician")]
    lab=f["lab"]
    search,preview="journal-doctor-search","journal-assignment"
    toggle(lab,False)
    for action in (search,preview):
        admin.request(action,{},expect=403)
    toggle(lab,True)
    for action in (search,preview):
        tech.request(action,{},expect=403)
    clinic=owner.request("clinic",dict(name="Апрель"))["id"]
    branch=owner.request("clinic-branch",dict(clinic=clinic,name="Основной",address="Лесная, 1"))["id"]
    doctor=owner.request("clinic-doctor",dict(clinic=clinic,name="Смирнова"))["id"]
    other=owner.request("clinic-doctor",dict(clinic=clinic,name="Фёдоров Пётр"))["id"]
    item=owner.request("catalog-item",dict(name="Коронка из циркония",sku="TWO",unit="шт.",price="4500",
        material="Диоксид циркония",journal_kind="single"))["id"]
    owner.request("production-template",dict(id=item,steps=[dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=item,price="4300"))
    owner.request("journal-rate",dict(clinic=clinic,doctor_id=other,catalog_id=item,
        valid_from="2025-01-01",price="4200",revision=0))
    for sku in ("V-1","V-2"):
        owner.request("catalog-item",dict(name="Винир",sku=sku,unit="шт.",price="1300",journal_kind="single"))
    assert {d["id"] for d in admin.request(search,dict(q="Смир"))}=={doctor,f["doctors"][0]}
    assert [d["id"] for d in admin.request(search,dict(q="петр апр фед"))]==[other]
    assert not admin.request(search,dict(q="ким апр"))
    text="Артикул: TWO\nЗубы: 11, 12\nОттенок: а2\nСрок: 05.02.2031\nЦена: 1"
    data=dict(clinic=clinic,doctor_id=doctor,assignment=text)
    admin.request(preview,dict(data,clinic=str(uuid.uuid4())),expect=404)
    admin.request(preview,dict(data,doctor_id=f["doctors"][0]),expect=404)
    admin.request(preview,dict(data,assignment="С"*4001),expect=422)
    for who,price in ((doctor,430000),(other,420000)):
        result=admin.request(preview,dict(data,doctor_id=who))
        work,=result["works"]
        assert result["warnings"] and work["teeth"]==["11","12"] and work["shade"]=="A2"
        assert work["item"]["price"]==price and "production_template" not in work["item"]
    assert not admin.request("journal-draft",list="1")["count"] and not admin.request("orders")["count"]
    print("PASS journal search and preview scoped by role, lab, doctor and feature, no order, draft or price from text",flush=True)
    return users,dict(assignment=text,clinic=clinic,doctor=doctor,branch=branch)


def run(pw,peer,folder):
    from isolated_browser_client import session,button,expect,choose
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","journal/new?fresh=1")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    calls=[]
    p.on("request",lambda r:calls.append((r.url,r.post_data)) if "api.php" in r.url else None)
    def field(name):
        return p.get_by_label(name,exact=True)
    def shot(name):
        p.screenshot(path=folder/("Dental-take-"+name+".png"),animations="disabled")
    def wait_draft():
        expect(p.get_by_text(re.compile("Черновик сохранён")).first).to_be_visible()
        p.wait_for_url(re.compile(r".*#/journal/new\?draft=[0-9a-f-]{36}$"))
    try:
        p.set_viewport_size(dict(width=1366,height=768))
        clinic=field("Клиника")
        expect(p.get_by_role("combobox")).to_have_count(1)
        clinic.click(position=dict(x=16,y=16))
        clinic.press_sequentially("смир",delay=65)
        options=p.get_by_role("option")
        expect(options).to_have_count(2)
        clinic.press("Enter")
        expect(field("Врач")).to_have_count(0)
        shot("doctors")
        p.get_by_role("option",name="Смирнова · Апрель").click()
        expect(clinic).to_have_value("Апрель")
        expect(field("Врач")).to_have_value("Смирнова")
        expect(field("Филиал")).to_have_value("Основной")
        expect(p.get_by_role("listbox")).to_have_count(0)
        button(p,"Вставить задание врача").click()
        note=field("Текст задания врача")
        box=p.get_by_role("region",name="Задание врача")
        apply=button(box,"Заполнить наряд")
        note.fill("Работа: Винир\nЗубы: 11, 12\nОттенок: A2")
        expect(box).to_contain_text("несколько совпадений")
        expect(apply).to_have_count(0)
        field("Уточнить работу № 1").fill("V-2")
        p.get_by_role("option",name=re.compile("V-2")).click()
        expect(apply).to_be_visible()
        note.fill("Артикул: ZR-CROWN\nЗубы: 14, 15, 16\nОттенок: А2")
        expect(field("Конструкция для работы № 1")).to_be_visible()
        expect(apply).to_have_count(0)
        choose(p,"Конструкция для работы № 1","Мост")
        expect(apply).to_be_visible()
        note.fill(f["assignment"]+"\nМатериал: Титан")
        expect(box).to_contain_text("В задании «Титан»")
        expect(apply).to_have_count(0)
        note.fill(f["assignment"])
        expect(box).to_contain_text(re.compile(r"8\s*600,00"))
        expect(box).to_contain_text("Цена из сообщения не применяется")
        wait_draft()
        p.reload()
        expect(note).to_have_value(f["assignment"])
        expect(box).to_contain_text(re.compile(r"8\s*600,00"))
        print("PASS ambiguous catalogue and kind, conflicting material, draft before application, 8600 after reload",flush=True)
        clinic.fill("петр фед")
        expect(p.get_by_role("option",name="Фёдоров Пётр · Апрель")).to_be_visible()
        clinic.press("Enter")
        expect(field("Врач")).to_have_value("Фёдоров Пётр")
        expect(box).to_contain_text(re.compile(r"8\s*400,00"))
        choose(p,"Врач","Смирнова")
        expect(box).to_contain_text(re.compile(r"8\s*600,00"))
        shot("preview")
        p.set_viewport_size(dict(width=390,height=844))
        apply.scroll_into_view_if_needed()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        shot("phone")
        apply.click()
        expect(field("Срок")).to_have_value("05.02.2031")
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(field("Оттенок")).to_have_value("A2")
        expect(button(p,"Принять наряд")).to_be_enabled()
        wait_draft()
        p.reload()
        expect(field("Оттенок")).to_have_value("A2")
        expect(note).to_have_count(0)
        p.set_viewport_size(dict(width=1366,height=768))
        button(p,"Прикрепить сканы").click()
        dialog=p.get_by_role("dialog")
        shared=dialog.get_by_label("Задание врача",exact=True)
        expect(shared).to_have_value("")
        button(dialog,"Взять задание из наряда").click()
        expect(shared).to_have_value(f["assignment"])
        p.keyboard.press("Escape")
        expect(dialog).to_have_count(0)
        clinic.fill("ким")
        expect(p.get_by_role("option",name="Ким · Белая линия")).to_be_visible()
        clinic.press("Enter")
        button(p.get_by_role("dialog"),"Отмена").click()
        expect(clinic).to_have_value("Апрель")
        expect(field("Зубы FDI")).to_have_value("11 12")
        button(p,"Принять наряд").click()
        p.wait_for_url(re.compile(r".*#/journal/[0-9a-f-]{36}$"))
        assert len(saved)==1 and saved[0][1]=="journal-create",saved
        writes=[json.loads(body) for url,body in calls if "action=journal-create" in url]
        assert len(writes)==1 and all("Смир" not in url and "TWO" not in url for url,body in calls)
        body=writes[0]
        assert "assignment" not in body and body["clinic"]==f["clinic"] and body["doctor_id"]==f["doctor"]
        assert body["branch"]==f["branch"] and body["works"][0]["teeth"]==["11","12"]
        print("PASS doctor change 8600/8400/8600, mobile apply, cancel clinic switch, one acceptance with linked doctor, no raw assignment",flush=True)
        p=visit("administrator","journal/new?fresh=1")
        clinic=field("Клиника")
        clinic.fill("смир апр")
        expect(p.get_by_role("option",name="Смирнова · Апрель")).to_be_visible()
        clinic.press("Enter")
        field("Срок").fill("03022031")
        button(p,"Вставить задание врача").click()
        field("Текст задания врача").fill(f["assignment"])
        expect(p.locator("body")).to_contain_text("Оставим выбранный вами срок")
        button(p,"Заполнить наряд").click()
        expect(field("Срок")).to_have_value("03.02.2031")
        clinic.fill("ким")
        expect(p.get_by_role("option",name="Ким · Белая линия")).to_be_visible()
        clinic.press("Enter")
        button(p,"Оставить состав без описаний").click()
        expect(field("Врач")).to_have_value("Ким")
        expect(field("Филиал")).to_have_value("")
        expect(field("Срок")).to_have_value("")
        expect(field("Оттенок")).to_have_value("")
        expect(field("Зубы FDI")).to_have_value("11 12")
        expect(p.get_by_text("Текст задания врача",exact=True)).to_have_count(0)
        expect(p.get_by_text(re.compile(r"9\s*000,00")).first).to_be_visible()
        wait_draft()
        p.reload()
        expect(field("Врач")).to_have_value("Ким")
        expect(p.get_by_text("Текст задания врача",exact=True)).to_have_count(0)
        assert not errors,errors
        print("PASS explicit due retained, confirmed clinic change drops assignment, shade and date, 9000 and branch unselected after reload")
    except Exception:
        shot("failure")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
