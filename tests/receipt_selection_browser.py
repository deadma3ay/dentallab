"""Two issued crowns, real receipt plans and posting in the disposable browser peer."""


def fixture():
    from datetime import datetime
    from zoneinfo import ZoneInfo
    from journal_shift import setup
    from supply_roles import sign_in
    f=setup()
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
    owner=users["email"]
    owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=True))
    scope=dict(clinic=f["clinic"],catalog_id=f["catalog"],doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    order=owner.request("journal-create",dict(scope,version=quote["version"],kind="single",teeth=["11","12"],
        branch=f["branch"],shade="A2",due_on=day,handover_mode="self",source="digital"))["id"]
    owner.request("production-source",dict(order_id=order,reference="QA"))
    for task in owner.request("order",id=order)["tasks"]:
        owner.request("production-finish",dict(order_id=order,id=task["id"],minutes="10"))
    for item in owner.request("journal",id=order)["items"]:
        owner.request("production-quality",dict(order_id=order,checked=True,item_id=item["id"]))
    record=owner.request("journal",id=order)
    assert record["command"]=="handoff" and record["allow_partial_handoff"]
    member=next(m for m in owner.request("staff")["accounts"] if m["role"]=="administrator")
    owner.request("staff-receipt-access",dict(id=member["id"],enabled=True,revision=member["receipt_revision"]))
    return users,{"order":order,"handoff":record["next_action"]}


def run(pw,peer,folder):
    import re
    from isolated_browser_client import session,button,expect
    f,visit,_,errors,browser=session(pw,peer)
    page=visit("administrator","journal/"+f["order"])
    page.set_viewport_size(dict(width=1366,height=768))
    sheet=page.get_by_role("dialog")
    select_all=button(sheet,"Выбрать все готовые · 2")
    expect(select_all).to_be_visible()
    select_all.scroll_into_view_if_needed()
    page.screenshot(path=folder/"Dental-receipt-selection-ready.png")
    ready=sheet.get_by_role("checkbox",name=re.compile("Коронка ZrO₂"))
    handed=sheet.get_by_role("checkbox",name="Указанные изделия переданы получателю")
    submit=button(sheet,f["handoff"])
    expect(ready).to_have_count(2)
    expect(sheet.get_by_text("Выбрано 0 из 2 готовых")).to_be_visible()
    select_all.click()
    expect(sheet.get_by_text("Выбрано 2 из 2 готовых")).to_be_visible()
    expect(ready.first).to_be_checked()
    expect(ready.last).to_be_checked()
    expect(submit).to_be_disabled()
    recipient=sheet.get_by_label("Получатель",exact=True)
    recipient.fill("Получатель")
    handed.click()
    expect(submit).to_be_enabled()
    ready.last.click()
    expect(sheet.get_by_text("Выбрано 1 из 2 готовых")).to_be_visible()
    expect(handed).not_to_be_checked()
    expect(submit).to_be_disabled()
    expect(sheet).to_contain_text("Сумма выдачи 4 500,00")
    select_all.click()
    handed.click()
    button(sheet,"Снять выбор").click()
    expect(ready.first).not_to_be_checked()
    expect(ready.last).not_to_be_checked()
    expect(handed).not_to_be_checked()
    select_all.click()
    handed.click()
    recipient.fill("Представитель клиники")
    expect(handed).not_to_be_checked()
    expect(sheet).to_contain_text("Сумма выдачи 9 000,00")
    handed.click()
    submit.scroll_into_view_if_needed()
    page.screenshot(path=folder/"Dental-receipt-selection-handoff.png")
    with page.expect_response(lambda r:"action=journal-handoff" in r.url) as reply:
        submit.click()
    assert reply.value.ok
    print("PASS both crowns handed off once, partial choice, clear selection, recipient change requires recheck",flush=True)
    total=sheet.get_by_label("Сумма оплаты, ₽",exact=True)
    expect(total).to_have_value("9000.00")
    print("Assets",page.locator('script[type="module"]').first.get_attribute("src"),flush=True)
    sheet.get_by_label("Номер или основание").fill("Тест 11-12")
    button(sheet,"Выбрать работы").click()
    form=sheet.locator('form:has(input[name="amount"])')
    picks=form.get_by_role("checkbox",name=re.compile("Коронка ZrO₂"))
    auto=form.get_by_role("checkbox",name="Остаток распределить по другим работам этого наряда")
    expect(picks).to_have_count(2)
    amounts=form.locator('input[inputmode="decimal"]')
    picks.nth(0).click()
    expect(total).to_have_value("4500.00")
    picks.nth(1).click()
    values=amounts.evaluate_all("els=>els.map(e=>e.value)")
    print("Selected both (total, 11, 12)",values,flush=True)
    assert values==["9000.00","4500.00","4500.00"],values
    review=button(sheet,"Проверить распределение")
    confirm=button(sheet,"Записать оплату")

    def capture(stem,width=1366):
        page.set_viewport_size(dict(width=width,height=768 if width>400 else 844))
        page.evaluate("()=>document.fonts.ready")
        review.scroll_into_view_if_needed()
        assert sheet.evaluate("s=>s.scrollWidth<=s.clientWidth+1"),(stem,width)
        assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        page.screenshot(path=folder/("Dental-receipt-selection-"+stem+".png"))

    def preview(expected):
        with page.expect_response(lambda r:"action=receipt-plan" in r.url) as reply:
            review.click()
        assert reply.value.ok
        data=reply.value.json()
        plan=data.get("data",data)
        assert plan["free"]==0 and plan["amount"]==sum(expected)
        assert sorted(row["amount"] for row in plan["rows"])==sorted(expected)
        expect(confirm).to_be_visible()

    def post():
        with page.expect_response(lambda r:"action=receipt-confirm" in r.url) as reply:
            confirm.click()
        assert reply.value.ok
        expect(confirm).to_have_count(0)

    capture("both")
    preview([450000,450000])
    page.screenshot(path=folder/"Dental-receipt-selection-preview.png")
    button(sheet,"Изменить").click()
    picks.nth(0).click()
    expect(total).to_have_value("4500.00")
    button(sheet,"Убрать").click()
    expect(total).to_have_value("")
    expect(review).to_be_disabled()
    picks.nth(1).click()
    picks.nth(0).click()
    expect(total).to_have_value("9000.00")
    total.fill("4500")
    expect(review).to_be_disabled()
    expect(sheet).to_contain_text("больше суммы оплаты")
    capture("blocked")
    button(sheet,"Взять сумму работ").click()
    amounts.nth(1).fill("4500.01")
    expect(review).to_be_disabled()
    amounts.nth(1).fill("3000.001")
    expect(review).to_be_disabled()
    amounts.nth(1).fill("3000,01")
    expect(total).to_have_value("7500.01")
    amounts.nth(2).fill("999.99")
    expect(total).to_have_value("4000.00")
    preview([300001,99999])
    button(sheet,"Изменить").click()
    button(sheet,"Оплатить весь наряд").click()
    expect(total).to_have_value("9000.00")
    total.fill("5000,01")
    button(sheet,"Выбрать работы").click()
    expect(picks).to_have_count(2)
    picks.nth(0).click()
    expect(review).to_be_disabled()
    expect(sheet).to_contain_text("Осталось распределить")
    auto.click()
    preview([450000,50001])
    button(sheet,"Изменить").click()
    auto.click()
    picks.nth(1).click()
    expect(amounts.nth(2)).to_have_value("500.01")
    picks.nth(1).click()
    expect(total).to_have_value("5000,01")
    expect(review).to_be_disabled()
    picks.nth(1).click()
    capture("narrow",320)
    capture("mobile",390)
    preview([450000,50001])
    post()
    page.reload()
    expect(total).to_have_value("3999.99")
    sheet.get_by_label("Номер или основание").fill("Тест остаток")
    button(sheet,"Выбрать работы").click()
    expect(picks).to_have_count(1)
    picks.first.click()
    expect(total).to_have_value("3999.99")
    preview([399999])
    post()
    page.reload()
    expect(sheet).to_be_visible()
    expect(sheet.get_by_text("Оплачено · Без счёта",exact=True)).to_have_count(2)
    expect(total).to_have_count(0)
    print("PASS 9000 both ways, remove, no empty allocation, explicit mismatch blocked, automatic remainder, 5000.01 + 3999.99 posted, 1366/390/320")
    assert not errors,errors
    browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
