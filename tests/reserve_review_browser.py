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


with tempfile.TemporaryDirectory(prefix="reserve-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Владелец",
        lab_name="Учебная лаборатория",journal=True)
    stage=os.getenv("DENTAL_PROJECT_STAGE")
    sent=[]
    when="2026-12-13T04:11:00+05:00"
    member=dict(id=f["clinic"],name="Анна Крылова")
    rule=dict(allowance=0,revision=0,reviewer_id=None,options=[member],history=[],journal_enabled=True)
    row=dict(request_id=f["order"],quantity=400,unit="г",norm=2000,required_quantity=2500,reserved_quantity=2500,
        number=149,priority="urgent",due_on="2026-12-14",operation="Фрезеровка",item_name="Коронка",teeth="11",
        rule_revision=1,material_revision=3,material="Диоксид циркония",sku="ZR-12",allowance_at_request=25,
        requested_at=when,requester="Алексей Орлов",reason="Повторная обработка края после примерки")
    rows=[row,dict(row,request_id=member["id"],number=154,priority="normal",operation="Окрашивание",
        teeth="12",material="Краситель",sku="A2",quantity=300,reason="Дополнительный слой",norm=1000,
        required_quantity=1000,reserved_quantity=1000)]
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
            if action=="settings":
                return route.fulfill(json=dict(id="lab",name=user["lab_name"],reserve_rule=rule,production_reserve_allowance=0))
            if action in ("production-queue","production-shifts"):
                return route.fulfill(json=[])
            if action=="dental-projects":
                return route.fulfill(json=dict(count=0,rows=[]))
            if action=="production-coordination":
                data=dict(count=0,rows=[],page=1)
                if rows:
                    data.update(reserve_inbox=dict(count=len(rows),page=1,rows=rows))
                return route.fulfill(json=data)
        else:
            body=req.post_data_json
            sent.append((action,body))
            if action=="production-reserve-allowance":
                rule.update(revision=1,reviewer_id=member["id"],allowance=25,
                    history=[dict(revision=1,allowance=25,reviewer=member["name"],changed_at=when,author=user["name"])])
                return route.fulfill(json=dict(ok=True,reserve_rule=rule))
            if action=="production-reserve-senior":
                assert rows.pop(0)["request_id"]==body["request_id"]
                return route.fulfill(json=dict(status=body["decision"]))
        print("unexpected API",action,flush=True)
        errors.append(action)
        route.fulfill(json={})
    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(7000)
    p.on("pageerror",lambda e:(print(str(e),flush=True),errors.append(str(e))))
    def capture(panel,name):
        check(p,panel)
        panel.screenshot(path=folder/("Dental-overuse-"+name+"-mobile.png"))
        p.set_viewport_size(dict(width=1440,height=950))
        panel.screenshot(path=folder/("Dental-overuse-"+name+".png"))

    p.goto(ORIGIN+"/#/settings")
    field=p.get_by_label("Старший техник",exact=True)
    expect(field).to_have_value("Только владелец")
    field.click()
    field.fill("Крыл")
    expect(p.get_by_role("option",name="Только владелец")).to_have_count(0)
    p.get_by_role("option",name=member["name"]).click()
    expect(field).to_have_value(member["name"])
    p.locator("[name=allowance]").fill("25")
    p.get_by_role("button",name="Сохранить допуск").click()
    expect(p.get_by_text("Допуск сохранён")).to_be_visible()
    card=p.locator('[data-slot="card"]').filter(has=field)
    card.locator("summary").click()
    expect(card).to_contain_text("25 % · Анна Крылова")
    capture(card,"settings")
    assert sent[0]==("production-reserve-allowance",dict(allowance="25",revision=0,reviewer_id=member["id"])),sent
    print("PASS owner settings, opt-in and history, 6 sizes")
    # Leave the owner session before changing the role. A hash-only navigation
    # would send the owner's request for unplanned work before the new login.
    p.goto("about:blank")
    user.update(role="technician",name=member["name"],journal=False,piecework=True,id=member["id"])
    p.goto(ORIGIN+"/#/production")
    queue=p.get_by_role("region",name="Согласование материалов")
    expect(queue).to_contain_text("Дополнительный материал · 2")
    capture(queue,"queue")
    queue.get_by_role("button",name="Рассмотреть").first.click()
    dialog=p.get_by_role("dialog")
    expect(dialog).to_contain_text("Сверх нормы 0,9 г (+45 %)")
    expect(dialog).to_contain_text("Допуск на момент запроса 25 %")
    dialog.locator("[name=note]").fill("Согласовано по результатам примерки")
    capture(dialog,"decision")
    dialog.get_by_role("button",name="Согласовать").click()
    expect(p.get_by_text("Наряд № 149 · Диоксид циркония · Запрос согласован")).to_be_visible()
    expect(queue).to_contain_text("Дополнительный материал · 1")
    queue.get_by_role("button",name="Рассмотреть").click()
    expect(dialog).to_contain_text("Сверх нормы 0,3 г (+30 %)")
    dialog.locator("[name=note]").fill("Сначала проверьте остаток")
    dialog.get_by_role("button",name="Отклонить").click()
    expect(p.get_by_text("Наряд № 154 · Краситель · Запрос отклонён")).to_be_visible()
    expect(queue).to_have_count(0)
    assert [a for a,_ in sent[1:]]==["production-reserve-senior"]*2
    assert [b["decision"] for a,b in sent[1:]]==["approved","rejected"]
    assert all(b["rule_revision"]==1 and b["material_revision"]==3 and b["note"] for a,b in sent[1:])
    assert not errors,errors
    print("Local API responses",p.locator("script[type=module]").first.get_attribute("src"))
    print("PASS senior review queue without lead assignments, cumulative delta, approve and reject, 6 sizes")
    browser.close()
