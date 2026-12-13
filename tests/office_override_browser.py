"""Ordinary one-time prices. The peer must use --office-override in an isolated lab."""
import json
import re
import uuid


def fixture():
    from incoming_scans import fixture as incoming
    from journal_shift import toggle
    from smoke import ORIGIN,Client
    assert ORIGIN=="https://dental.invalid"
    users,f=incoming()
    toggle(f["lab"],False)
    owner,admin,tech=[users[k] for k in ("email","administrator","technician")]
    clinic=f["clinic"]
    first,second=f["doctors"]
    doctor=Client()
    doctor.register("Врач",owner.request("invite",dict(id=clinic,clinic_doctor_id=first))["token"],f["password"])
    owner.request("clinic",dict(name="Апрель"))
    owner.request("clinic-discount",dict(clinic=clinic,discount="10"))
    def product(sku,name,kind,price):
        i=owner.request("catalog-item",dict(name=name,sku=sku,price=price,unit="шт.",journal_kind=kind,
            material="Диоксид циркония"))["id"]
        owner.request("production-template",dict(id=i,steps=[dict(name="Обработка",technician_id=tech.session()["id"],minutes=8)]))
        return i
    crown=product("OT-C","Коронка стандарт","single","4500")
    bridge=product("OT-B","Мост стандарт","bridge","4000")
    empty=product("OT-Z","Коронка без цены","single","0")
    def quote(item,who=first):
        c,=owner.request("catalog",clinic=clinic,reprice=item,doctor_id=who)["rows"]
        return c
    c=quote(crown)
    assert c["entry_revision"]==quote(crown,second)["entry_revision"]
    assert c["decision_version"]!=quote(crown,second)["decision_version"]
    def line(c,teeth="11 12"):
        return dict(catalog_id=c["id"],entry_revision=c["entry_revision"],catalog_price=c["price"],
            unit_mode=c["journal_kind"],quantity=len(teeth.split()),teeth=teeth,shade="A2")
    note="Вторая коронка по согласованию"
    decision=dict(target="single:12",version=c["decision_version"],price="4100.51",reason=note)
    item=dict(line(c),one_time=[decision])
    form=dict(clinic=clinic,doctor_id=first,branch=f["branch"],priority="normal",source="digital",
        entry_units=True,title="Сверка разовой цены",due_on="2031-02-05",items=[item],accept_now=True,expected_total=815051)
    def rejected(code=409,**changes):
        owner.request("new-order",dict(form,**changes),expect=code)
    admin.request("new-order",form,expect=403)
    doctor.request("new-order",dict(form,accept_now=False),expect=403)
    rejected(422,entry_units=False,accept_now=False)
    rejected(422,items=[dict(item,one_time=[decision,decision])])
    for fields,code in [(dict(price="0"),422),(dict(price="-1"),422),(dict(price="4000.333"),422),
                        (dict(reason="123"),422),(dict(version="c"*64),409),(dict(target="single:13"),409)]:
        rejected(code,items=[dict(item,one_time=[dict(decision,**fields)])])
    rejected(doctor_id=second)
    rejected(expected_total=810000)
    rejected(accept_now=False,expected_total=810000)
    assert not owner.request("orders")["count"]
    print("PASS owner only, changed doctor at identical tariff, invalid price, stale revision, wrong tooth, duplicate and wrong total refused",flush=True)
    row=dict(key=str(uuid.uuid4()),catalog_id=crown,teeth="11 12",shown_price=c["price"],
        shown_revision=c["entry_revision"],one_time=[decision])
    body=dict(clinic=clinic,doctor_id=first,source="digital",priority="normal",rows=[row],samples=dict(mode="pending"))
    admin.request("office-draft-save",dict(body=body),expect=403)
    saved=owner.request("office-draft-save",dict(body=body))
    draft=dict(draft_id=saved["draft_id"],draft_revision=saved["revision"])
    admin.request("office-draft",draft=draft["draft_id"],expect=404)
    rejected(**draft,items=[line(c)],expected_total=810000)
    rejected(**draft,items=[dict(item,one_time=[dict(decision,reason="Другая причина")])])
    assert owner.request("office-draft",draft=saved["draft_id"])["body"]["rows"][0]["one_time"]==[decision]
    key=str(uuid.uuid4())
    submitted=dict(form,**draft,items=[dict(item,teeth="12 11")])
    result=owner.request("new-order",submitted,key=key)
    assert owner.request("new-order",submitted,key=key)==result
    oid=result["id"]
    view=lambda:owner.request("order",id=oid)
    card=view()
    assert card["total"]==815051 and len(card["tasks"])==2 and len(card["price_history"])==1
    assert [(r["teeth"],r["unit_price"],r["price_adjustment"]) for r in card["items"]]==[("12",410051,0),("11",450000,-45000)]
    event,=card["price_history"]
    assert event["reason"]==note and event["previous_price"]==450000 and event["new_price"]==410051
    for other in (admin,doctor):
        assert note not in json.dumps(other.request("order",id=oid),ensure_ascii=False)
    owner.request("production-source",dict(order_id=oid,reference="QA-ORDINARY-OVERRIDE"))
    for task in card["tasks"]:
        tech.request("production-finish",dict(id=task["id"],order_id=oid,minutes=10))
    owner.request("production-quality",dict(order_id=oid,checked=True))
    preview=owner.request("document-preview",id=oid,kind="invoice")
    bill=owner.request("issue",dict(id=oid,kind="invoice",preview_hash=preview["preview_hash"]))["id"]
    doc=owner.request("document",id=bill)
    assert int(doc["total"])==815051 and note not in json.dumps(doc,ensure_ascii=False)
    assert [int(r["unit_price"]) for r in doc["snapshot"]["items"]]==[410051,450000]
    assert quote(crown)["price"]==405000
    owner.request("order-price-override",dict(id=oid,prices=["1","1"],reason="После приёмки"),expect=409)
    print("PASS draft cannot drop or replace reason, FDI reorder, replay, two tasks and QC, 4050 + 4100.51, issued invoice 8150.51, private history",flush=True)
    span=quote(bridge)
    fee=dict(decision,target="bridge:14,15,16:3",version=span["decision_version"],price="3900.55")
    one=dict(line(span,"14 15 16"),one_time=[fee])
    rejected(items=[dict(one,teeth="14 15 17")],expected_total=1170165)
    made=owner.request("new-order",dict(form,items=[one],expected_total=1170165))
    view_span=owner.request("order",id=made["id"])
    assert view_span["total"]==1170165 and len(view_span["items"])==len(view_span["tasks"])==1
    zero=quote(empty)
    fill=dict(decision,version=zero["decision_version"])
    rejected(items=[dict(line(zero),one_time=[fill])],expected_total=410051)
    filled=dict(line(zero),one_time=[fill,dict(fill,target="single:11",price="2500")])
    completed=owner.request("new-order",dict(form,items=[filled],expected_total=660051))
    assert completed["total"]==660051
    pending=owner.request("new-order",dict(form,accept_now=False))
    assert owner.request("order",id=pending["id"])["total"]==815051
    print("PASS one bridge at 3900.55 per link, changed span rejected, all unpriced teeth require valuation, pending order keeps decision",flush=True)
    return users,dict(assignment="Артикул: OT-C\nЗубы: 11, 12\nОттенок: A2\nСрок: 05.02.2031")


def run(pw,peer,folder):
    from isolated_browser_client import button,check,choose,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","orders/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    def start(page):
        choose(page,"Клиника","Белая линия")
        choose(page,"Филиал","Центральный · Тестовая, 1")
        choose(page,"Врач","Смирнова")
        button(page,"Вставить задание врача").click()
        page.get_by_label("Текст задания врача",exact=True).fill(f["assignment"])
        button(page,"Заполнить наряд").click()
        expect(button(page,"Принять наряд")).to_be_enabled()
    try:
        start(p)
        work=p.get_by_role("region",name="Работа 1",exact=True)
        total=p.get_by_role("region",name="Приёмка наряда")
        editor=p.get_by_role("dialog",name="Разовая цена")
        accept=button(p,"Принять наряд")
        expect(total).to_contain_text(re.compile(r"8\s*100,00"))
        personal="Договорённость по зубу 12"
        def custom():
            button(work,"Изменить цену только здесь").click()
            choose(p,"Изделие","Зуб 12")
            amount=editor.get_by_label("Цена за единицу, ₽",exact=True)
            apply=button(editor,"Применить цену")
            amount.fill("0")
            expect(apply).to_be_disabled()
            amount.fill("4100,51")
            expect(apply).to_be_disabled()
            editor.get_by_label("Причина изменения").fill(personal)
            return apply
        apply=custom()
        check(p,editor,folder,"edit","override")
        apply.click()
        expect(work).to_contain_text(re.compile(r"Зуб 11 · 4\s*050,00"))
        expect(work).to_contain_text(re.compile(r"Зуб 12 · 4\s*100,51"))
        expect(total).to_contain_text(re.compile(r"8\s*150,51"))
        expect(accept).to_be_enabled()
        assert not saved
        p.reload()
        expect(work).to_contain_text(personal)
        expect(total).to_contain_text(re.compile(r"8\s*150,51"))
        check(p,work,folder,"draft","override")
        choose(p,"Врач","Ким")
        expect(work).to_contain_text("Нужно проверить цену")
        expect(accept).to_have_count(0)
        button(work,"Проверить цену").click()
        expect(editor.get_by_label("Причина изменения")).to_have_value(personal)
        apply.click()
        expect(accept).to_be_enabled()
        teeth=work.get_by_label("Зубы FDI")
        teeth.fill("11 13")
        expect(work).to_contain_text("Изделие изменено")
        expect(accept).to_have_count(0)
        button(work,"Вернуть тариф").click()
        expect(total).to_contain_text(re.compile(r"8\s*100,00"))
        teeth.fill("11 12")
        custom().click()
        expect(accept).to_be_enabled()
        choose(p,"Клиника","Апрель")
        dialog=p.get_by_role("dialog")
        expect(dialog).to_contain_text("Разовые цены и причины изменений не перенесутся")
        button(dialog,"Отмена").click()
        expect(work).to_contain_text(personal)
        assert not saved
        accept.click()
        p.wait_for_url(re.compile(r"#/orders/[0-9a-f-]{36}$"))
        assert len(saved)==1 and saved[0][2]["total"]==815051
        p.get_by_role("tab",name="История").click()
        history=p.get_by_role("region",name="История цен")
        expect(history).to_contain_text(personal)
        check(p,history,folder,"history","override")
        for width in (320,390,768,1366):
            p.set_viewport_size(dict(width=width,height=820))
            assert history.locator('[data-slot="table-container"]').evaluate("el=>el.scrollWidth<=el.clientWidth+1")
        p.set_viewport_size(dict(width=1440,height=950))
        print("PASS owner, unique FDI price and discount, six sizes, restored draft, doctor recheck, tooth change, reset, no extra order, private history",flush=True)
        admin=visit("administrator","orders/new")
        start(admin)
        expect(button(admin,"Изменить цену только здесь")).to_have_count(0)
        expect(admin.get_by_role("region",name="Приёмка наряда")).to_contain_text(re.compile(r"8\s*100,00"))
        p.goto(p.url.split("#")[0]+"#/orders/new")
        start(p)
        custom().click()
        expect(accept).to_be_enabled()
        choose(p,"Клиника","Апрель")
        button(dialog,"Оставить работы и зубы").click()
        expect(button(p,"Отложить")).to_be_enabled()
        p.reload()
        expect(total).to_contain_text(re.compile(r"9\s*000,00"))
        expect(work).not_to_contain_text(personal)
        expect(button(work,"Вернуть тариф")).to_have_count(0)
        assert len(saved)==1
        assert not errors,errors
        print("PASS history fits at 320 to 1366, administrator sees original price, no override action, clinic change clears price and reason after reload",flush=True)
    except Exception:
        print("page errors",errors,flush=True)
        p.screenshot(path=folder/"Dental-override-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
