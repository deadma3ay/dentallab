def fixture(f):
    from supply_roles import sign_in
    from smoke import ORIGIN
    from v3_blockers import run

    assert ORIGIN=="https://dental.invalid"
    users={role:sign_in(f[role],f["password"]) for role in ("email","administrator")}
    owner=users["email"]
    branch=owner.request("clinic-branch",dict(id=f["branch"],revision=1,clinic=f["clinic"],name="Центральный",
        address="Тестовая, 1",contact="Стойка выдачи",phone="+79990001234"))
    assert branch["revision"]==2
    order=owner.request("new-order",dict(title="Готовая работа из прежнего журнала",clinic=f["clinic"],
        branch=f["branch"],doctor_id=f["doctors"][0],source="digital",priority="normal",due_on="2031-02-01",
        items=[dict(name="Ручная работа",price="250",quantity=1)]))["id"]
    # Simulate the ready order that predates delivery drafts without production routes.
    run("php8.5","-r",'''require "server/core.php";
        query(db(),"UPDATE orders SET status='ready' WHERE id=? AND lab_id=?",[$argv[1],$argv[2]]);''',order,f["lab"])
    return users,dict(id=order)


def run(pw, peer, folder):
    from order_menu import order_step
    from isolated_browser_client import expect, session
    f, visit, saved, errors, browser = session(pw, peer)
    try:
        p=visit("administrator","orders?status=attention")
        print("UI", p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        stage=p.locator(".office-orders .office-status")
        expect(stage.get_by_text("Готов",exact=True)).to_be_visible()
        ready=stage.locator("[data-order-progress]")
        expect(ready.locator("svg.lucide-circle-check")).to_be_visible()
        assert ready.evaluate("b=>getComputedStyle(b).borderTopStyle==='solid'")
        ready.click()
        expect(p.get_by_role("dialog").get_by_text("К доставке",exact=True)).to_be_visible()
        p.keyboard.press("Escape")
        expect(p.get_by_role("dialog")).to_have_count(0)
        order_step(p,"Оформить доставку",order_id=f["id"],select=True,
                   href=f'#/orders/{f["id"]}?from=%23%2Forders%3Fstatus%3Dattention&tab=logistics')
        expect(p.get_by_role("tab",name="Логистика",exact=True)).to_have_attribute("aria-selected","true")
        expect(p.locator('.order-flow li[aria-current="step"]')).to_have_attribute("data-state","ready")
        p.get_by_role("link",name="Открыть черновик доставки").click()
        expect(p.get_by_role("heading",name="Новая логистическая заявка")).to_be_visible()
        expect(p.get_by_label("Адрес",exact=True)).to_have_value("Тестовая, 1")
        expect(p.get_by_label("Контакт на точке",exact=True)).to_have_value("Стойка выдачи · +79990001234")
        assert not errors and not saved
        print("PASS old ready order, attention action and branch address and contact prefilled",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
