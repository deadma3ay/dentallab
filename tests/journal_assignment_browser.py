"""Two concurrent owners on one synthetic order. No real notifications or mail."""


def fixture():
    from production_dispatch import seed, create, setup, sign_in
    f=setup()
    owner,crew,_,_=seed(f)
    office=sign_in(f["administrator"],f["password"])
    owner.request("production-template",dict(id=f["catalog"],steps=[f["job"],f["scan"]]))
    order=create(f,office,["11","12"])["id"]
    owner.request("production-source",dict(order_id=order,reference="SCAN-MIXED"))
    row=owner.request("journal",id=order)
    assert row["command"]=="assign" and row["unassigned"]
    tasks=owner.request("production-queue",order=order)
    free=[t["id"] for t in tasks if t["work_dispatch"]=="assign"]
    tags=[t["id"] for t in tasks if t["work_dispatch"]=="scan"]
    assert len(free)==len(tags)==2
    return {"email":owner,"administrator":office},dict(order=order,free=free,tags=tags)


def run(pw,peer,folder):
    from isolated_browser_client import button, check, expect, session
    f,visit,_,errors,browser=session(pw,peer)
    try:
        job="journal/"+f["order"]+"?focus=action"
        admin=visit("administrator",job)
        expect(admin.locator("[data-item-state]")).to_have_count(2)
        expect(button(admin,"Подобрать техника")).to_have_count(0)
        owner=visit("email",job)
        print("UI",owner.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        sent=[]
        def record(request):
            if "action=production-assign" in request.url and request.method=="POST":
                sent.append(request.post_data_json)
        owner.on("request",record)
        group=owner.get_by_role("region",name="Назначения по операциям")
        expect(button(group,"Подобрать техника")).to_have_count(2)
        expect(group.get_by_text("Техник возьмёт по бирке")).to_have_count(2)
        check(owner,group,folder,"mixed","team")

        def preview(page):
            button(page,"Подобрать техника").first.click()
            dialog=page.get_by_role("dialog",name="Исполнитель",exact=False)
            expect(dialog).to_contain_text("Рекомендован")
            return dialog

        stale=visit("email",job)
        old=preview(stale)
        first=preview(owner)
        button(first,"Назначить").click()
        expect(first).not_to_be_visible()
        expect(button(group,"Подобрать техника")).to_have_count(1)
        expect(group.get_by_text("Назначено · ",exact=False)).to_have_count(1)
        button(old,"Назначить").click()
        expect(old).to_contain_text("Обновите расчёт")
        stale.context.close()
        second=preview(owner)
        button(second,"Назначить").click()
        expect(second).not_to_be_visible()
        expect(group).to_have_count(0)
        owner.reload()
        expect(owner.locator("[data-item-state]").filter(has_text="Назначено")).to_have_count(2)
        expect(owner.get_by_role("dialog")).to_contain_text("По бирке")
        expect(button(owner,"Подобрать техника")).to_have_count(0)
        assert len(sent)==2 and {d["id"] for d in sent}==set(f["free"])
        assert all(len(d["version"])==64 and d["id"] not in f["tags"] for d in sent)
        assert not errors,errors
        print("PASS mixed order, 2 versioned assignments, 2 tag steps untouched, administrator read only, stale decision rejected")
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
