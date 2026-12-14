"""Same clinic reference in two forms and two tabs. Only with --office-reference."""
import os
import re
import subprocess
import uuid


def fixture():
    from journal_shift import setup, toggle
    from supply_roles import sign_in
    from smoke import Client, ORIGIN
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    f=setup()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
    owner,admin,tech=users.values()
    clinic=f["clinic"]
    ref="К-007"
    find=dict(clinic=clinic,reference=" № к-007 ")
    job=dict(clinic=clinic,branch=f["branch"],doctor_id=f["doctors"][0],title="Коронка",
             priority="normal",source="digital",due_on="2031-02-01",case_code=ref,
             items=[dict(name="Коронка",quantity=1,teeth="14",price="2500")])
    buyer=Client()
    buyer.register("Клиника",owner.request("invite",dict(id=clinic,clinic_doctor_id=f["doctors"][0]))["token"],f["password"])
    for client in (tech,buyer):
        client.request("order-reference",expect=403,**find)
    admin.request("order-reference",clinic=str(uuid.uuid4()),reference=ref,expect=404)
    for bad in ("№ ","A\nB","x"*81):
        admin.request("order-reference",clinic=clinic,reference=bad,expect=422)
    before=admin.request("order-reference",**find)
    assert not before["matches"]
    scope=dict(clinic=clinic,catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    submit=dict(scope,branch=f["branch"],version=quote["version"],kind="single",handover_mode="self",
                teeth=["11"],due_on=job["due_on"],shade="A2",input_kinds=["digital"],reference=ref)
    first=owner.request("journal-create",submit)
    toggle(f["lab"],False)
    first_id=first["id"]
    read=lambda:admin.request("order-reference",**find)
    match=read()
    assert [r["id"] for r in match["matches"]]==[first_id]
    assert match["matches"][0]["items"]==[dict(name="Коронка ZrO₂",teeth="11",shade="A2")]
    assert not admin.request("order-reference",clinic=clinic,reference="К-7")["matches"]
    other=owner.request("clinic",dict(name="Другая клиника"))["id"]
    assert not admin.request("order-reference",clinic=other,reference=ref)["matches"]
    admin.request("new-order",job,expect=409)
    admin.request("new-order",dict(job,reference_confirmation="wrong"),expect=409)
    key=str(uuid.uuid4())
    data=dict(job,case_code=find["reference"],reference_confirmation=match["confirmation"])
    next_order=admin.request("new-order",data,key=key)
    assert next_order==admin.request("new-order",data,key=key)
    owner.request("new-order",data,expect=409)
    second=owner.request("order",id=next_order["id"])
    assert second["clinic_reference"]=="к-007" and second["reference_duplicate_of"]==first_id
    assert re.fullmatch("DL-[0-9A-F]{12}",second["case_code"]) and second["case_code"]!=first["case_code"]
    assert "reference_duplicate_of" not in buyer.request("order",id=second["id"])
    assert admin.request("orders",q=ref)["count"]==2
    toggle(f["lab"],True)
    check=owner.request("journal-reference",**find)
    assert check==read() and check["matches"][0]["id"]==second["id"]
    admin.request("journal-create",dict(submit,reference_confirmation=match["confirmation"]),expect=409)
    toggle(f["lab"],False)
    legacy=owner.request("new-order",dict(job,case_code=""))["id"]
    # Model an existing record created by an old installation. Temporary database only.
    subprocess.run(["php8.5","-r",'''require "server/core.php";
        query(db(),"UPDATE orders SET case_code=? WHERE id=?",["№ АБ-009   X",$argv[1]]);''',legacy],check=True)
    old=admin.request("order-reference",clinic=clinic,reference="аб-009 x")
    assert [r["id"] for r in old["matches"]]==[legacy]
    admin.request("new-order",dict(job,case_code="АБ-009 X"),expect=409)
    print("PASS reference scope, roles, legacy and both directions, leading zeros, stale confirmation, new code and replay",flush=True)
    return users,dict(first=first_id,second=second["id"],number=second["number"])


def run(pw,peer,folder):
    from isolated_browser_client import button,choose,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("administrator","orders/new")
    print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
    approved="Это другая работа с тем же номером"
    def prepare(page,ref):
        field=lambda name:page.get_by_label(name,exact=True)
        field("Клиника").fill("Смирнова")
        page.get_by_role("option",name=re.compile("Смирнова")).click()
        field("Срок").fill("03022031")
        field("Работа из прайса").fill("ZR-CROWN")
        page.get_by_role("option",name=re.compile("ZR-CROWN")).click()
        if page.get_by_role("combobox",name="Единица расчёта").count():
            choose(page,"Единица расчёта","Отдельные изделия")
        button(page,"11").click()
        choose(page,"Оттенок","A2")
        page.get_by_text("Дополнительно",exact=True).click()
        field("Номер работы в клинике").fill(ref)
    def checkbox(page):
        return page.get_by_role("checkbox",name=approved)
    try:
        p.set_viewport_size(dict(width=1366,height=768))
        prepare(p,"№ к-007")
        accept=button(p,"Принять наряд")
        link=p.get_by_role("link",name="Открыть наряд № "+str(f["number"]),exact=True)
        expect(link).to_have_attribute("href","#/orders/"+f["second"])
        expect(accept).to_be_disabled()
        expect(button(p,"Сохранить заявку")).to_be_disabled()
        expect(button(p,"Отложить")).to_be_enabled()
        panel=p.locator("details").filter(has=link)
        expect(panel).to_contain_text("Коронка ZrO₂ · 11 · A2")
        expect(panel).to_contain_text("Коронка · 14")
        expect(panel).not_to_contain_text("₽")
        panel.evaluate("e=>e.scrollIntoView({block:'center'})")
        p.screenshot(path=folder/"Dental-reference-office.png",animations="disabled")
        checkbox(p).check()
        expect(accept).to_be_enabled()
        field=p.get_by_label("Номер работы в клинике",exact=True)
        field.fill("К-7")
        expect(checkbox(p)).to_have_count(0)
        expect(accept).to_be_enabled()
        field.fill("К-007")
        expect(checkbox(p)).not_to_be_checked()
        expect(button(p,"Отложить")).to_be_enabled()
        checkbox(p).check()
        expect(accept).to_be_enabled()
        p.reload()
        expect(checkbox(p)).not_to_be_checked()
        expect(accept).to_be_disabled()
        expect(field).to_have_value("К-007")
        expect(p.get_by_label("Зубы FDI",exact=True)).to_have_value("11")
        print("PASS two matches, draft restored with work and reference, confirmation not retained",flush=True)
        checkbox(p).check()
        expect(accept).to_be_enabled()
        other=visit("email","orders/new")
        prepare(other,"К-007")
        checkbox(other).check()
        button(other,"Принять наряд").click()
        other.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
        expect(other.get_by_text("Предыдущий наряд с этим номером")).to_have_attribute("href","#/orders/"+f["second"])
        newer=other.url.split("/")[-1]
        panel.locator("summary").click()
        accept.click()
        expect(checkbox(p)).not_to_be_checked()
        expect(field).to_be_visible()
        expect(accept).to_be_disabled()
        expect(p.get_by_role("link",name=re.compile("Открыть наряд №"))).to_have_count(3)
        p.set_viewport_size(dict(width=390,height=844))
        checkbox(p).evaluate("e=>e.closest('ul,div.rounded-lg').scrollIntoView({block:'center'})")
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        p.screenshot(path=folder/"Dental-reference-mobile.png",animations="disabled")
        checkbox(p).check()
        accept.click()
        p.wait_for_url(re.compile(r".*#/orders/[0-9a-f-]{36}"))
        expect(p.get_by_text("Предыдущий наряд с этим номером")).to_have_attribute("href","#/orders/"+newer)
        expect(p.get_by_text("К-007",exact=False).first).to_be_visible()
        assert len(saved)==2 and not errors,(saved,errors)
        print("PASS two operators, stale save blocked and details reopened, renewed consent linked to latest work, mobile",flush=True)
    except Exception:
        p.screenshot(path=folder/"Dental-reference-failure.png")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
