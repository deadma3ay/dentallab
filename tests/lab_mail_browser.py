"""Local build and synthetic network only."""
import os
from pathlib import Path
from urllib.parse import urlsplit, parse_qs
from playwright.sync_api import expect, sync_playwright

origin=os.environ["DENTAL_TEST_ORIGIN"]
stage=Path(os.environ["DENTAL_PROJECT_STAGE"]).resolve()
user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Владелец",lab_name="Учебная лаборатория",journal=False)
calls=[]
connected=dict(address="example@ya.ru",provider="yandex",connection_id="test",test_state="")
def serve(route):
    req=route.request
    url=urlsplit(req.url)
    if url.netloc!=urlsplit(origin).netloc:
        return route.abort()
    if url.path!="/api.php":
        target=(stage/(url.path.strip("/") or "index.html")).resolve()
        if target.is_relative_to(stage) and target.is_file():
            return route.fulfill(path=target)
        return route.abort()
    action=parse_qs(url.query)["action"][0]
    if req.method=="GET":
        if action=="session":
            return route.fulfill(json=dict(csrf="test-only",user=user,staff_workspaces=[]))
        if action=="notifications":
            return route.fulfill(json=dict(unread=0))
        if action=="lab-mail-status":
            return route.fulfill(json=dict(connected,test_state="received"))
        return route.fulfill(json={})
    calls.append(action)
    fields=req.post_data_json
    if action=="lab-mail-connect":
        assert fields["address"]==connected["address"] and fields["provider"]=="yandex"
        assert fields["password"]=="local-only"
        return route.fulfill(json=connected)
    assert fields=={"connection_id":"test"}
    if action=="lab-mail-test":
        return route.fulfill(json=dict(connected,test_state="sent",tested_at="2099-01-02T00:00:00Z"))
    if action=="lab-mail-disconnect":
        return route.fulfill(body="null",content_type="application/json")
    return route.abort()

with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True,channel=os.environ["DENTAL_BROWSER_CHANNEL"])
    try:
        page=browser.new_page(locale="ru-RU",service_workers="block")
        page.route("**/*",serve)
        errors=[]
        page.on("pageerror",lambda e: errors.append(str(e)))
        page.goto(origin+"/#/settings")
        card=page.locator('[aria-label="Почта закупок"]')
        expect(card).to_be_visible()
        for w in [1440,320,390,1366]:
            page.set_viewport_size(dict(width=w,height=840))
            assert card.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
        card.get_by_label("Почта лаборатории",exact=True).fill(connected["address"])
        card.get_by_label("Пароль приложения",exact=True).fill("local-only")
        card.get_by_role("button",name="Проверить и подключить").click()
        expect(card.get_by_text(connected["address"],exact=True)).to_be_visible()
        assert calls==["lab-mail-connect"]
        card.get_by_role("button",name="Отправить письмо себе").click()
        expect(card.get_by_role("status")).to_contain_text("Письмо отправлено")
        expect(card.get_by_role("status")).to_contain_text("получено",timeout=9000)
        card.get_by_role("button",name="Отключить",exact=True).click()
        page.get_by_role("button",name="Отключить почту",exact=True).click()
        expect(card.get_by_label("Почта лаборатории",exact=True)).to_have_value("")
        assert calls==["lab-mail-connect","lab-mail-test","lab-mail-disconnect"] and not errors,(calls,errors)
        print("PASS mailbox settings: connect, self-test, delivery, disconnect and mobile")
    finally:
        browser.close()
