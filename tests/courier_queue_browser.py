"""L6. A synthetic, journal-enabled lab, saved courier profile, no real external messages."""
import json
import os
import sys
import tempfile
import uuid
from datetime import date, timedelta
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN
from supply_roles import sign_in

f=json.load(sys.stdin)
owner,driver,tech=[sign_in(f[k],f["password"]) for k in ("email","courier_email","technician")]
assert owner.session()["lab_id"]==f["lab"] and owner.session()["journal"]
courier=driver.session()["id"]
tag=uuid.uuid4().hex[:8]
def free_days():
    previous=None
    for offset in range(12):
        when=date.today()+timedelta(days=offset)
        if owner.request("courier-route",courier=courier,date=when.isoformat())["points"]:
            previous=None
        elif previous:
            return previous
        else:
            previous=when
    raise AssertionError("Need two empty route days in the synthetic lab")
day=free_days()
branch=owner.request("clinic-branch",dict(clinic=f["clinic"],name="Блок "+tag,address="Тестовая, 73",
    contact="Стойка",latitude="56.8",longitude="60.6"))["id"]
q=dict(clinic=f["clinic"],doctor_id=f["doctors"][0],catalog_id=f["catalog"])
if not owner.request("journal-quote",**q)["allow_partial_handoff"]:
    owner.request("journal-policy",dict(clinic=f["clinic"],allow_partial_handoff=True))
order=owner.request("journal-create",dict(q,version=owner.request("journal-quote",**q)["version"],
    teeth=["11","12"],kind="single",shade="A2",due_on=day.isoformat(),handover_mode="delivery",branch=branch,source="digital"))["id"]
owner.request("production-source",dict(order_id=order,reference="Скан "+tag))
for task in tech.request("production-queue",order=order):
    tech.request("production-finish",dict(id=task["id"],order_id=order,minutes=9))
owner.request("production-quality",dict(order_id=order,checked=True))
card=lambda:owner.request("journal",id=order)
visit=lambda rid:owner.request("logistics-item",id=rid)
def assign(when,kind,**extra):
    rid=owner.request("logistics-new",dict(clinic=f["clinic"],kind=kind,visit_date=when.isoformat(),branch=branch,
        contact="Стойка",window_from="14:00",window_to="16:00",**extra))["id"]
    owner.request("logistics-status",dict(id=rid,status="scheduled",courier_id=courier))
    return rid
def publish(when,ids):
    scope=dict(courier=courier,date=when.isoformat())
    plan=owner.request("courier-route",**scope)
    owner.request("courier-publish",dict(scope,validator=plan["validator"],points=ids,groups=[ids] if len(ids)>1 else []))
pickup=assign(day,"pickup",shipment_count=1,shipment_contents=["PRIVATE-FREE-TEXT"])
delivery=assign(day,"delivery",order_id=order,item_ids=[i["id"] for i in card()["items"]])
publish(day,[pickup,delivery])
out=visit(delivery)
assert out["route_stop_id"]==visit(pickup)["route_stop_id"] and out["route_stop_id"]
packages=[s["id"] for s in out["shipments"]]
owner.request("logistics-shipment-dispatch",dict(id=delivery,courier_id=courier,courier=out["courier"],shipment_ids=packages))
late_day=day+timedelta(days=1)
late=assign(late_day,"pickup",shipment_count=1)
publish(late_day,[late])
for step in ("depart","arrive"):
    driver.request("courier-action",dict(id=late,step=step))

options=dict(headless=True,viewport=dict(width=390,height=844),locale="ru-RU")
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]
if os.environ.get("DENTAL_TEST_ADDRESS"):
    options["args"]=["--host-resolver-rules=MAP "+urlsplit(ORIGIN).hostname+" "+os.environ["DENTAL_TEST_ADDRESS"]]
def login(ctx,role):
    session=ctx.request.get(ORIGIN+"/api.php?action=session").json()
    if not session["user"]:
        response=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=f[role],password=f["password"]),
            headers={"X-CSRF-Token":session["csrf"],"X-Request-Id":str(uuid.uuid4())})
        assert response.ok,response.status
    else:
        assert session["user"]["email"]==f[role]
def capture(p,name):
    if folder:=os.environ.get("DENTAL_EVIDENCE"):
        p.screenshot(path=str(Path(folder)/("Dental-offline-"+name+".png")),full_page=True)
key="dental-courier:"+courier+":pending:"
def rows(p):
    return p.evaluate("""k=>Object.keys(localStorage).filter(s=>s.startsWith(k))
        .map(s=>JSON.parse(localStorage[s])).sort((a,b)=>a.sequence-b.sequence)""",key)
def drained(p):
    p.wait_for_function("key=>!Object.keys(localStorage).some(k=>k.startsWith(key))",arg=key,timeout=30000)
def open_day(p,when):
    p.goto(ORIGIN+"/#/logistics?date="+when.isoformat(),wait_until="domcontentloaded")
def click(p,label):
    p.get_by_role("button",name=label,exact=True).click(timeout=15000)
def save(p,when):
    open_day(p,when)
    click(p,"Сохранить для работы без сети")
    expect(p.get_by_text("Маршрут сохранён на этом устройстве на 12 часов.")).to_be_visible(timeout=20000)
    saved=p.evaluate("()=>localStorage['dental-courier-offline-route']")
    assert "PRIVATE-FREE-TEXT" not in saved and "holder_name" not in saved and '"comment"' not in saved

with tempfile.TemporaryDirectory(prefix="dental-courier-",ignore_cleanup_errors=True) as profile,sync_playwright() as pw:
    def boot(offline=False):
        return pw.chromium.launch_persistent_context(profile,offline=offline,**options)
    ctx=boot()
    login(ctx,"courier_email")
    save(ctx.pages[0],day)
    ctx.close()

    ctx=boot(True)
    p=ctx.pages[0]
    open_day(p,day)
    click(p,"В путь")
    click(p,"На месте")
    click(p,"Забрал")
    for number in [1,2]:
        click(p,"Передал")
        p.get_by_role("checkbox").first.check()
        p.get_by_label("Получатель",exact=True).fill("Приёмная "+str(number))
        click(p,"Подтвердить передачу")
    queued=rows(p)
    assert [r["data"]["step"] for r in queued]==["depart","arrive","collect","deliver","deliver"]
    assert [r["data"]["shipment_ids"][0] for r in queued[-2:]]==packages
    assert not card()["charged"] and visit(pickup)["status"]=="scheduled"
    capture(p,"waiting")
    ctx.close()

    ctx=boot(True)
    p=ctx.pages[0]
    open_day(p,day)
    expect(p.get_by_text("Ожидает отправки · 5",exact=True)).to_be_visible(timeout=15000)
    assert rows(p)==queued
    expect(p.get_by_role("button",name="Передал",exact=True)).to_have_count(0)
    login(ctx,"courier_email")
    sent=[]
    p.on("request",lambda req:sent.append(req.headers.get("x-request-id")) if "action=courier-action" in req.url else None)
    ctx.set_offline(False)
    drained(p)
    assert sent==[r["requestId"] for r in queued],sent
    expect(p.get_by_text("Подтверждено сервером · 5",exact=True)).to_be_visible()
    done=card()
    assert done["charged"]==done["balance"]==900000 and len(done["handoffs"])==2
    assert visit(pickup)["status"]=="picked_up" and visit(delivery)["status"]=="completed"
    assert len(visit(pickup)["shipment_events"])==1
    assert sorted(e["action"] for e in visit(delivery)["shipment_events"])==["deliver","deliver","dispatch","dispatch"]
    print("L6: offline combined stop, five queued marks after restart, two distinct handoffs totalling 9000 RUB")
    save(p,late_day)
    ctx.set_offline(True)
    click(p,"Забрал")
    assert len(rows(p))==1
    publish(late_day,[late])
    ctx.set_offline(False)
    drained(p)
    expect(p.get_by_text("Передано владельцу на разбор · 1",exact=True)).to_be_visible()
    assert visit(late)["status"]=="on_way" and not visit(late)["shipment_events"]
    ctx.close()

    review=next(row for row in owner.request("courier-reviews") if row["visit_id"]==late)
    driver.request("courier-reviews",expect=403)
    admin=pw.chromium.launch(**{k:v for k,v in options.items() if k not in ("locale","viewport")})
    c=admin.new_context(viewport=dict(width=1360,height=870),locale="ru-RU")
    login(c,"email")
    p=c.new_page()
    p.goto(ORIGIN+"/#/logistics/routes")
    section=p.get_by_role("region",name="Сверка отметок")
    section.locator("summary").filter(has_text=late_day.strftime("%d.%m.%Y")).first.click(timeout=10000)
    expect(section).to_contain_text("маршрут переиздали")
    capture(p,"review")
    section.get_by_label("Результат сверки").fill("Тестовая сверка · передачи не было")
    click(section,"Закрыть разбор")
    expect(section).not_to_contain_text("маршрут переиздали")
    click(section,"История решений")
    expect(section).to_contain_text("Тестовая сверка")
    p.goto(ORIGIN+"/#/logistics/"+delivery)
    history=p.get_by_role("region",name="Сверка передач курьера")
    expect(history).to_contain_text("Приёмная 1")
    expect(history).to_contain_text("Приёмная 2")
    for package in packages:
        expect(history).to_contain_text(package[:8].upper())
    expect(history.get_by_text("Подтверждено",exact=True)).to_have_count(2)
    if folder:=os.environ.get("DENTAL_EVIDENCE"):
        history.screenshot(path=str(Path(folder)/"Dental-offline-handoffs.png"))
    admin.close()
    assert not visit(late)["shipment_events"] and card()["balance"]==900000
    owner.request("courier-review-close",dict(courier_id=courier,request_key=review["request_key"],resolution="Повтор"),expect=409)
    print("Obsolete route retained for owner review. No transfer, no duplicate charge or second resolution.")
