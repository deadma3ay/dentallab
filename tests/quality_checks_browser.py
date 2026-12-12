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


with tempfile.TemporaryDirectory(prefix="quality-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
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
    p.goto(ORIGIN+"/#/catalog/"+f["catalog"])
    editor=p.locator('section[aria-label="Пункты контроля"]')
    expect(editor.get_by_role("textbox").nth(1)).to_be_visible()
    extra="Сверить номер упаковки"
    fresh=get("catalog",id=f["catalog"])["quality_checks"]
    if fresh==f["checks"]:
        editor.get_by_role("button",name="Добавить пункт").click()
        editor.get_by_role("textbox").nth(2).fill(extra)
        p.get_by_role("button",name="Сохранить шаблон").click()
        expect(p.get_by_text("Шаблон сохранён",exact=True)).to_be_visible()
    p.reload()
    expect(editor.get_by_role("textbox").nth(2)).to_have_value(extra)
    assert get("catalog",id=f["catalog"])["quality_checks"]==f["checks"]+[extra]
    check(p,editor)
    p.set_viewport_size(dict(width=1440,height=950))
    editor.scroll_into_view_if_needed()
    editor.screenshot(path=folder/"Dental-quality-template.png",animations="disabled")
    print("PASS template saved via catalogue, reload 3 checks. No overflow on 6 viewports.")
    order=f["order"]
    p.goto(ORIGIN+"/#/orders/"+order+"?tab=work")
    p.get_by_role("button",name=re.compile("Контроль · .*11")).first.click()
    dialog=p.get_by_role("dialog").last
    expect(dialog).to_contain_text("SCAN-01")
    expect(dialog).to_contain_text("Проверено 0 из 2")
    boxes=dialog.get_by_role("checkbox")
    expect(boxes).to_have_count(3)
    ok=dialog.get_by_role("button",name="Подтвердить качество")
    expect(ok).to_be_disabled()
    expect(boxes.last).to_be_disabled()
    boxes.first.check()
    expect(boxes.last).to_be_disabled()
    check(p,dialog)
    p.set_viewport_size(dict(width=1440,height=950))
    p.screenshot(path=folder/"Dental-quality-form.png",animations="disabled")
    boxes.nth(1).check()
    boxes.last.check()
    expect(ok).to_be_enabled()
    boxes.first.uncheck()
    expect(boxes.last).not_to_be_checked()
    expect(ok).to_be_disabled()
    dialog.get_by_role("button",name="Отмена").click()
    expect(dialog).not_to_be_visible()
    assert all(not x["quality_history"] for x in get("journal",id=order)["items"])
    print("PASS item 11 shows two original checks and source. Undo clears approval. Cancel leaves history empty.")
    p.goto(ORIGIN+"/#/journal/"+order)
    card=p.get_by_role("dialog")
    form=card.locator("form").filter(has_text="Качество всех изделий проверено")
    groups=form.locator("fieldset")
    expect(groups).to_have_count(2)
    all_ok=form.get_by_role("checkbox",name="Качество всех изделий проверено")
    submit=form.get_by_role("button",name="Проверить качество")
    for pos,tooth in enumerate(("11","12")):
        group=groups.nth(pos)
        expect(group.locator("legend")).to_contain_text(tooth)
        expect(group).to_contain_text("Проверено 0 из 2")
        for label in f["checks"]:
            expect(all_ok).to_be_disabled()
            expect(submit).to_be_disabled()
            group.get_by_role("checkbox",name=label).check()
        expect(group).to_contain_text("Проверено 2 из 2")
    check(p,form)
    p.set_viewport_size(dict(width=1440,height=950))
    all_ok.check()
    expect(submit).to_be_enabled()
    form.screenshot(path=folder/"Dental-quality-journal.png",animations="disabled")
    with p.expect_response(lambda r:"action=production-quality" in r.url) as reply:
        submit.click()
    assert reply.value.ok,reply.value.status
    expect(form).not_to_be_visible()
    p.reload()
    summaries=card.locator("summary").filter(has_text="История контроля")
    expect(summaries).to_have_count(2)
    summaries.first.click()
    expect(card.get_by_text(f["checks"][0],exact=True).first).to_be_visible()
    final=get("journal",id=order)
    assert final["status"]=="ready" and final["total"]==900000
    for i in final["items"]:
        event,=i["quality_history"]
        assert event["source_snapshot"]["checks"]==f["checks"]
        assert event["source_snapshot"]["product"]["teeth"]==i["teeth"]
        assert event["author_id"]==user["id"]
    assert not errors,errors
    print("PASS journal 11 and 12 independent. 4 checks plus human approval. Ready, 2 history entries, 9000 unchanged, no page errors.")
    browser.close()
