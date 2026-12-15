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


with tempfile.TemporaryDirectory(prefix="returns-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Владелец",
        lab_name="Учебная лаборатория",journal=True)
    user.update(role="storekeeper",name="Кладовщик",journal=False)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    supplier="Поставщик расходных материалов"
    sender="invoice@example.test"
    bid=f["order"]
    focus=f["clinic"]
    when="2026-12-13T04:11:00+05:00"
    lot=dict(id=71,batch_id=bid,batch_number=17,waybill_number="Ф-123",waybill_date="2026-12-11",
        received_at=when,label="ZR-А2",quantity=3000,remaining=3000,unit_cost=10000,supplier=supplier,last_movement=41)
    second=dict(lot,id=72,waybill_number="Ф-124",quantity=1000,remaining=1000,last_movement=44)
    stock=dict(id=focus,name="Цирконий",sku="ZR-12",unit="г",stock=4000,reserved=1000,
        lots=[lot,second],movements=[],lot_audits=[],suppliers=[])
    item=dict(id="item",material_id=focus,item=dict(name="Цирконий",unit="г",supplier_sku="SUP-12",unit_price=10000),
        quantity=4000,received=4000,returned=0,return_lots=[lot,second])
    batch=dict(id=bid,number=17,supplier_name=supplier,recipient=sender,amount=40000,status="received",created_at=when,
        waiting_orders=[],arrival_history=[],receipts=[],items=[item],returns=[],compensation_limit=40000,
        invoice_number="123",invoice_date="2026-12-11",invoice_amount=40000,paid_on="2026-12-11",payment_reference="ПП-19")
    row=dict(id=49,lot_id=71,material_id=focus,name=stock["name"],label=lot["label"],waybill_number=lot["waybill_number"],
        waybill_date=lot["waybill_date"],author="Кладовщик",quantity=500,cost=5000,unit="г",status="pending",
        created_at=when,return_number="В-107",reason="Скол на диске",
        letter=dict(subject="Возврат по закупочному листу № 17",body="Просим подтвердить получение возврата."))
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
            if action in ("purchases","suppliers"):
                return route.fulfill(json=[])
            if action=="material":
                return route.fulfill(json=stock)
            if action=="purchase-workspace":
                rows=[dict(id=bid,number=17,supplier_name=supplier,pending=1,oldest=when)] if row["status"]=="pending" else []
                return route.fulfill(json=dict(alerts=[],batches=[batch],mail_issues=[],open_returns=dict(rows=rows,page=1,count=len(rows))))
            if action=="purchase-batch":
                return route.fulfill(json=batch)
        else:
            body=req.post_data_json
            sent.append((action,body))
            if action=="stock-lot-audit":
                batch["returns"].append(row)
                lot.update(remaining=2500,last_movement=45)
                stock["stock"]=3500
                item["returned"]=500
                stock["movements"]=[dict(id=45,kind="supplier_return",quantity=500,note=row["reason"],created_at=when,
                    return_number=row["return_number"],return_batch=bid,return_batch_number=17,return_supplier=supplier,
                    author="Кладовщик",lots=[dict(lot,id=71,quantity=500,cost=5000)])]
            elif action=="purchase-return-close":
                row.update(status="settled",letter=None,settlement=dict(method=body["method"],amount=5000,settled_on=body["settled_on"],
                    reference=body["reference"],settled_by="Владелец"))
                batch["compensation_limit"]=35000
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
        panel.screenshot(path=folder/("Dental-return-"+name+"-mobile.png"))
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-return-"+name+".png"))

    p.goto(ORIGIN+"/#/stock/"+focus)
    p.get_by_role("button",name="Действия · ZR-А2").first.click()
    p.get_by_role("menuitem",name="Возврат поставщику").click()
    dialog=p.get_by_role("dialog")
    expect(dialog).to_contain_text("Накладная № Ф-123")
    dialog.locator("[name=return_number]").fill("В-107")
    dialog.locator("[name=quantity]").fill("0,5")
    dialog.locator("[name=reason]").fill("Скол на диске")
    capture(dialog,"stock")
    dialog.get_by_role("button",name="Подтвердить возврат").click()
    p.get_by_role("tab",name="Движения",exact=True).click()
    table=p.get_by_role("table",name="Журнал движений")
    expect(table).to_contain_text("Возвратная накладная № В-107")
    expect(table).to_contain_text(supplier)
    assert sent[0][1]==dict(kind="supplier_return",lot_id=71,expected_remaining=3000,expected_movement=41,material=focus,
        return_number="В-107",quantity="0,5",reason="Скол на диске")
    table.get_by_role("link",name="Закупка № 17").click()
    card=p.locator('[aria-label="Возвраты поставщику"]')
    expect(card).to_contain_text("Возвратная накладная № В-107")
    assert not card.get_by_role("button",name="Сверить возврат").count()
    p.get_by_role("table",name="Позиции закупочного листа").get_by_role("button",name="Действия ·").click()
    p.get_by_role("menuitem",name="Оформить возврат",exact=True).click()
    assert not dialog.locator("[name=quantity]").count()
    dialog.get_by_role("combobox").click()
    p.get_by_role("option",name="Ф-124").click()
    expect(dialog).to_contain_text("Накладная № Ф-124")
    dialog.locator("[name=quantity]").fill("1")
    dialog.get_by_role("combobox").click()
    p.get_by_role("option",name="Ф-123").click()
    expect(dialog.locator("[name=quantity]")).to_have_value("")
    expect(dialog).to_contain_text("Остаток 2,5 г")
    capture(dialog,"select")
    dialog.get_by_role("button",name="Отмена").click()
    print("PASS separate lots in purchase sheet and no stale quantities")
    print("PASS storekeeper return, source waybill, correct quantity, movement and purchase link")
    user.update(role="owner",name="Владелец")
    p.goto(ORIGIN+"/#/purchases")
    p.reload()
    p.get_by_role("link",name="К возвратам").click()
    expect(card).to_contain_text("Приход № Ф-123")
    expect(p.get_by_role("table",name="Позиции закупочного листа")).to_contain_text("За вычетом возвратов 3,5 г")
    card.locator("summary").click()
    expect(card).to_contain_text("Просим подтвердить получение возврата.")
    capture(card,"sheet")
    card.get_by_role("button",name="Сверить возврат").click()
    dialog.get_by_role("combobox").click()
    p.get_by_role("option",name="Зачёт поставщиком").click()
    dialog.locator("[name=amount]").fill("50")
    dialog.locator("[name=reference]").fill("Акт сверки № 18")
    capture(dialog,"confirm")
    dialog.get_by_role("button",name="Зафиксировать и закрыть").click()
    expect(card).to_contain_text("Акт сверки № 18")
    capture(card,"done")
    assert sent[-1][1]["expected_limit"]==40000 and sent[-1][1]["method"]=="credit" and sent[-1][1]["audit_id"]==49
    assert sent[-1][1]["amount"]=="50" and sent[-1][1]["id"]==bid
    assert [a for a,_ in sent]==["stock-lot-audit","purchase-return-close"]
    assert not card.get_by_role("button",name="Сверить возврат").count()
    assert not errors,errors
    print("Local API responses",p.locator("script[type=module]").first.get_attribute("src"))
    print("PASS owner queue, totals after return, draft letter and credit, 6 sizes")
    browser.close()
