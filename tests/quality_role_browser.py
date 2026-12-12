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


with tempfile.TemporaryDirectory(prefix="control-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",accept_downloads=True)
    def get(action,**params):
        res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
        assert res.ok,(action,res.status)
        return res.json()
    token=get("session")["csrf"]
    res=ctx.request.post(ORIGIN+"/api.php?action=login",data=dict(email=f["administrator"],password=f["password"]),
        headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
    assert res.ok,res.status
    user=get("session")["user"]
    assert user["lab_id"]==f["lab"] and user["role"]=="administrator"
    p=ctx.new_page()
    p.set_default_timeout(12000)
    p.on("pageerror",lambda e: errors.append(str(e)))
    p.goto(ORIGIN+"/#/")
    def switch(before,target):
        p.get_by_role("button",name=re.compile("Рабочее место · .*"+before)).click()
        p.get_by_role("menuitem",name=target,exact=True).click()
        expect(p.get_by_role("button",name=re.compile("Рабочее место · .*"+target))).to_be_visible()
    switch("Администратор","Контролёр")
    assert get("session")["user"]["id"]==f["member"]
    queue=p.locator('section[aria-label="Очередь контроля"]')
    expect(queue).to_contain_text("Показано 1–2 из 2")
    expect(p.get_by_role("link",name="Документы",exact=True)).to_have_count(0)
    expect(p.get_by_role("link",name="Расчёты",exact=True)).to_have_count(0)
    assert "₽" not in p.locator("body").inner_text()
    p.screenshot(path=folder/"Dental-controller.png",animations="disabled")
    check(p,queue)
    p.screenshot(path=folder/"Dental-controller-mobile.png",animations="disabled")
    find=queue.get_by_role("searchbox")
    find.fill("11")
    expect(queue).to_contain_text("Показано 1–1 из 1")
    find.clear()
    expect(queue).to_contain_text("Показано 1–2 из 2")
    print("PASS controller profile switch, isolated navigation, two units, search and six viewport sizes.")
    current=p.locator('section[aria-label="Изделие на проверке"]')
    first=queue.get_by_role("button",name=re.compile("Открыть · .*11"))
    first.click()
    expect(current).to_contain_text("SCAN-01")
    check(p,current)
    current.get_by_role("button",name=re.compile("Контроль · .*11")).click()
    dialog=p.get_by_role("dialog").last
    boxes=dialog.get_by_role("checkbox")
    expect(boxes).to_have_count(3)
    expect(boxes.last).to_be_disabled()
    for box in boxes.all():
        box.check()
    dialog.get_by_role("button",name="Подтвердить качество").click()
    expect(queue).to_contain_text("Показано 1–1 из 1")
    expect(first).to_have_count(0)
    p.set_viewport_size(dict(width=1440,height=950))
    queue.get_by_role("button",name=re.compile("Открыть · .*12")).click()
    current.get_by_role("button",name=re.compile("Вернуть на доработку · .*12")).click()
    dialog.get_by_role("textbox",name="Причина доработки").fill("Сверить маркировку упаковки")
    p.screenshot(path=folder/"Dental-controller-return.png",animations="disabled")
    dialog.get_by_role("button",name="Создать задание").click()
    expect(queue).to_contain_text("Нет изделий на проверке")
    assert get("quality-queue")["total"]==0
    switch("Контролёр","Администратор")
    expect(p.get_by_role("heading",name="Наряды",exact=True).first).to_be_visible()
    card=get("journal",id=f["order"])
    assert card["status"]=="production" and card["total"]==900000
    a,b=card["items"]
    assert a["quality_checked_at"] and not b["quality_checked_at"]
    assert "review_source" not in a and "review_source" not in b
    assert not errors,errors
    print("PASS 11 approved at mobile width, 12 returned to selected stage. Admin profile restored, status production, price 9000 unchanged, no page errors.")
    browser.close()
