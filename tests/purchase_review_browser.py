"""Run public UI assets with local synthetic responses. Never log in or write to the site."""
import os
import tempfile
from pathlib import Path
from urllib.parse import urlsplit, parse_qs
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f={"order":"10000000-0000-4000-8000-000000000001","clinic":"20000000-0000-4000-8000-000000000002"}
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]


def check(p,panel):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        p.set_viewport_size(dict(width=w,height=h))
        p.evaluate("()=>document.fonts.ready")
        expect(panel).to_be_visible()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)


with tempfile.TemporaryDirectory(prefix="supply-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Владелец",
        lab_name="Учебная лаборатория",journal=True)
    user.update(role="purchaser",name="Сотрудник закупок",journal=False)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    supplier="Поставщик расходных материалов"
    sender="invoice@example.test"
    bid=f["order"]
    focus=f["clinic"]
    when="2026-12-13T04:11:00+05:00"
    msg="Здравствуйте!\n\nПросим выставить счёт и указать срок поставки\n• Диски (SUP-12) — 4 шт.\n\nПокупатель · Учебная лаборатория\nИНН · 1234567890\nКПП · 123456789\nЮридический адрес · Тестовая, 12\nАдрес доставки · Учебная, 1\nЭлектронная почта · lab@example.test\n\nПриложите счёт в PDF к ответу на это письмо."
    batch=dict(id=bid,number=17,supplier_name=supplier,recipient=sender,amount=40000,status="prepared",created_at=when,
        waiting_orders=[],arrival_history=[],receipts=[],mail_ready=True,automatic=True,mail_state="sending",mail_attempt=2,
        subject="Запрос счёта по закупочному листу № 17 [DL-"+bid+"]",message=msg,mail_reconcile_ready=True,mail_handled_at=when,
        mail_history=[dict(kind=k,attempt=2,created_at=when) for k in ("sending","queued")],
        items=[dict(id="item",material_id="stock",item=dict(name="Диски",unit="шт.",supplier_sku="SUP-12",unit_price=10000),
            quantity=4000,received=0)])
    candidates=[dict(id=bid,number=17,supplier=supplier,amount=40000),dict(id="second",number=13,supplier=supplier,amount=30000)]
    responses=[dict(id=focus,sender=sender,reason="ambiguous",received_at=when,original_name="Счёт № 107.pdf",candidates=candidates),
        dict(id="other",sender=sender,reason="missing_pdf",received_at=when,candidates=[])]
    sent=[]
    def serve(route):
        req=route.request
        url=urlsplit(req.url)
        if url.netloc!=urlsplit(ORIGIN).netloc:
            return route.abort()
        if url.path!="/api.php":
            if req.method=="GET" and (url.path=="/" or url.path.startswith(("/assets/","/fonts/"))):
                if stage:
                    path=(Path(stage)/(url.path.strip("/") or "index.html")).resolve()
                    assert path.is_relative_to(Path(stage).resolve())
                    return route.fulfill(path=path)
                return route.continue_()
            return route.abort()
        params=parse_qs(url.query)
        action=params["action"][0]
        if req.method=="GET":
            if action=="session":
                return route.fulfill(json=dict(csrf="test-only",user=user,staff_workspaces=[]))
            if action=="notifications":
                return route.fulfill(json=dict(unread=0))
            if action=="purchases":
                return route.fulfill(json=[])
            if action=="purchase-workspace":
                issues=[dict(id=bid,number=17,supplier_name=supplier,state="sending",handled_at=when)] if batch["mail_state"]=="sending" else []
                return route.fulfill(json=dict(alerts=[],batches=[batch],mail_issues=issues,
                    replies=dict(rows=responses,page=1,count=len(responses))))
            if action=="purchase-batch":
                return route.fulfill(json=batch)
        else:
            body=req.post_data_json
            sent.append((action,body))
            if action=="purchase-reply-review":
                responses[:]=[r for r in responses if r["id"]!=body["id"]]
                if body["decision"]=="attach":
                    batch.update(status="sent",mail_state="submitted",
                        invoice_inbox=[dict(id="pdf",original_name="Счёт № 107.pdf",sender=sender,received_at=when)])
                return route.fulfill(json=dict(id=body["id"],batch_id=body.get("batch_id")))
            if action=="purchase-mail-reconcile":
                batch.update(mail_state="failed",mail_reconcile_ready=False,mail_error="Сотрудник подтвердил, что письмо не отправлено.")
                batch["mail_history"].insert(0,dict(kind="not_sent",attempt=2,created_at=when,actor="Закупщик"))
            elif action=="purchase-mail-queue":
                batch.update(mail_state="queued",mail_attempt=3,mail_error="")
            elif action=="purchase-cancel":
                batch.update(status="canceled")
            else:
                errors.append(action)
            return route.fulfill(json=dict(id=bid))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})
    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(7000)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def capture(panel,name):
        check(p,panel)
        panel.screenshot(path=folder/("Dental-supply-"+name+"-mobile.png"))
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-supply-"+name+".png"))

    p.goto(ORIGIN+"/#/purchases")
    card=p.locator('[aria-label="Ответы поставщиков"]')
    capture(card,"queue")
    p.get_by_role("region",name="Проблемы с отправкой поставщикам").get_by_role("link").click()
    panel=p.locator('[aria-label="Запрос счёта"]')
    expect(panel).to_contain_text("Результат отправки неизвестен")
    expect(panel).to_contain_text("Учебная, 1")
    for title in ("Повторить отправку","Отметить отправку","Скопировать письмо","Вернуть в черновики"):
        assert not panel.get_by_role("button",name=title).count()
    capture(panel,"unknown")
    panel.get_by_role("combobox").click()
    p.get_by_role("option",name="Письмо точно не отправлено").click()
    panel.get_by_role("button",name="Сохранить результат").click()
    expect(panel).to_contain_text("Повторить отправку")
    assert sent[-1][1]["mail_attempt"]==2 and sent[-1][1]["sent"] is False
    p.locator("summary").filter(has_text="История отправки").click()
    expect(p.get_by_text("Закупщик",exact=False).last).to_be_visible()
    panel.get_by_role("button",name="Повторить отправку").click()
    expect(panel).to_contain_text("попытка 3")
    assert sent[-1][1]["mail_attempt"]==2 and not panel.get_by_role("button",name="Повторить отправку").count()
    batch.update(mail_state="failed",mail_problem="Потребность в материале «Диски» снизилась. Пересчитайте закупку.")
    panel.get_by_role("button",name="Обновить статус").click()
    expect(panel).to_contain_text("Потребность")
    assert not panel.get_by_role("button",name="Повторить отправку").count()
    panel.get_by_role("button",name="Вернуть в черновики").click()
    modal=p.get_by_role("dialog")
    capture(modal,"return")
    modal.get_by_role("button",name="Отменить и пересчитать").click()
    expect(p.get_by_text("Отменён",exact=True)).to_be_visible()
    assert sent[-1][1]["return_to_drafts"] and sent[-1][1]["mail_state"]=="failed"
    print("PASS unknown dispatch cannot retry, confirmed retry, new attempt, held purchase and recalculation",flush=True)
    batch.update(status="sent",mail_state="submitted",mail_problem="")
    p.goto(ORIGIN+"/#/purchases")
    card.get_by_role("button",name="Разобрать").last.click()
    modal.get_by_label("Как решён вопрос").fill("Запросили PDF по телефону")
    modal.get_by_role("button",name="Закрыть вопрос").click()
    expect(card).to_contain_text("Ответы на разборе · 1")
    assert sent[-1][1]["note"]=="Запросили PDF по телефону"
    p.goto(ORIGIN+"/#/purchases?review="+focus)
    p.reload()
    expect(modal).to_contain_text("Счёт № 107.pdf")
    assert modal.get_by_role("link").get_attribute("href").endswith("review="+focus)
    button=modal.get_by_role("button",name="Передать на проверку")
    expect(button).to_be_disabled()
    for number in ("№ 13","№ 17"):
        modal.get_by_role("combobox").click()
        p.get_by_role("option",name=number,exact=False).click()
        expect(button).to_be_disabled()
        modal.get_by_role("checkbox").check()
    capture(modal,"match")
    button.click()
    expect(p.get_by_text("Зарегистрировать входящий счёт")).to_be_visible()
    assert sent[-1][1]==dict(id=focus,decision="attach",batch_id=bid,confirmed=True)
    assert [a for a,_ in sent]==["purchase-mail-reconcile","purchase-mail-queue","purchase-cancel","purchase-reply-review","purchase-reply-review"]
    # All requests are intercepted above. Only untouched requests can be sent together.
    requests=[dict(id=k,number=i,supplier_name="Тест "+str(i),recipient=f"qa{i}@example.test",
                   status="prepared",mail_attempt=0,mail_state=None) for i,k in enumerate([bid,focus],1)]
    batch.update(status="prepared",mail_state=None,mail_attempt=0,requests=requests,mail_ready=True,
                 mail_reconcile_ready=False,mail_problem="",mail_error="")
    p.reload()
    together=p.get_by_role("button",name="Отправить всем · 2")
    together.click()
    expect(panel).to_contain_text("В очереди")
    assert sent[-1]==("purchase-mail-queue",dict(id=bid,attempts={bid:0,focus:0}))
    requests[0].update(mail_state="queued",mail_attempt=1)
    p.reload()
    expect(panel).to_contain_text("В очереди")
    expect(together).to_have_count(0)
    assert not errors,errors
    print("PASS grouped send preview and repeat guard")
    print("Local API responses",p.locator("script[type=module]").first.get_attribute("src"))
    print("PASS two human decisions, address and number review, no invoice or payment, 6 sizes")
    browser.close()
