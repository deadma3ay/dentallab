"""Run against the isolated signed-in lab supplied through stdin."""
import json
import os
import re
import sys
import tempfile
import uuid
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert f["email"].startswith("synthetic-") and f["email"].endswith("@example.test")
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


with tempfile.TemporaryDirectory(prefix="billable-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",accept_downloads=True)
    def get(action,**params):
        res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
        assert res.ok,(action,res.status)
        return res.json()
    token=get("session")["csrf"]
    res=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=f["email"],password=f["password"]),
        headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
    assert res.ok,res.status
    user=get("session")["user"]
    assert user["lab_id"]==f["lab"] and user["role"]=="owner"
    p=ctx.new_page()
    p.set_default_timeout(12000)
    p.on("pageerror",lambda e: errors.append(str(e)))
    order=f["order"]
    url=ORIGIN+"/#/orders/"+order+"?tab=warranty"
    p.goto(url)
    select=p.get_by_role("combobox",name="Решение",exact=True)
    expect(select).to_contain_text("Одобрить гарантийную переделку")
    select.click()
    p.get_by_role("option",name="Новая платная работа").click()
    form=p.get_by_role("form",name="Расчёт новой работы")
    expect(form).to_contain_text("Тариф врача")
    expect(form).to_contain_text("Коронка ZrO₂ · 12")
    expect(form).not_to_contain_text("Коронка ZrO₂ · 11")
    expect(form).to_contain_text("4 200,00")
    accept=form.get_by_role("checkbox")
    submit=form.get_by_role("button",name="Создать платный заказ")
    expect(submit).to_be_disabled()
    form.get_by_label("Срок новой работы").fill(f["due"])
    reason=form.get_by_label("Основание платной работы")
    reason.fill("Согласование с клиникой")
    accept.check()
    expect(submit).to_be_enabled()
    reason.fill("Согласована новая работа по тарифу врача")
    expect(submit).to_be_disabled()
    accept.check()
    form.get_by_role("button",name="Обновить расчёт").click()
    expect(accept).not_to_be_checked()
    expect(reason).to_have_value("Согласована новая работа по тарифу врача")
    expect(submit).to_be_disabled()
    check(p,form)
    form.screenshot(path=folder/"Dental-claim-mobile.png",animations="disabled")
    p.set_viewport_size(dict(width=1440,height=950))
    accept.check()
    form.screenshot(path=folder/"Dental-claim-quote.png",animations="disabled")
    print("PASS current doctor quote, item 12 only, consent reset on edit and refresh, entered note kept, 6 viewport sizes.")
    with p.expect_response(lambda r:"action=warranty-decision" in r.url) as reply:
        submit.click()
    assert reply.value.ok,reply.value.status
    claims=get("warranty-claims",order=order)
    claim,=claims
    child=claim["billable_order_id"]
    assert child and claim["state"]=="billable"
    forward=p.get_by_role("link",name=re.compile("^Платная работа №"))
    expect(forward).to_have_attribute("href","#/journal/"+child)
    expect(p.get_by_role("link",name="Себестоимость новой работы")).to_have_attribute("href","#/orders/"+child+"?tab=costs")
    p.reload()
    expect(forward).to_be_visible()
    p.screenshot(path=folder/"Dental-claim-decision.png",animations="disabled")
    forward.click()
    panel=p.get_by_role("dialog")
    back=panel.get_by_role("link",name=re.compile("Исходный наряд"))
    expect(back).to_have_attribute("href","#/journal/"+order)
    expect(panel).to_contain_text("4 200,00")
    after=get("journal",id=child)
    assert after["total"]==420000 and not after["charged"] and len(after["items"])==1
    assert after["items"][0]["teeth"]=="12" and not after["warranty"] and not after["handoffs"]
    before=get("journal",id=order)
    assert before["charged"]==900000 and before["balance"]==600000 and len(before["items"])==2
    back.click()
    expect(panel.get_by_role("link",name="Рекламации и гарантия")).to_have_attribute("href","#/orders/"+order+"?tab=warranty")
    assert not errors,errors
    print("PASS billable order created, both directions, costs link, original balance 6000, child 4200 with zero charges before handoff, no page errors.")
    browser.close()
