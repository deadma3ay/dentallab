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


with tempfile.TemporaryDirectory(prefix="order-notes-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU",service_workers="block")
    user=dict(role="owner",id="30000000-0000-4000-8000-000000000003",lab_id="lab",name="Администратор смены",
        lab_name="Учебная лаборатория",journal=True)
    clinic=dict(name="Белая линия",id=f["clinic"])
    rows={"order-chat":[],"order-notes":[],"clinic-chat":[]}
    fail_once=set()
    reads=[]
    def get(action,**params):
        if action=="session":
            return dict(csrf="test-only",user=user,staff_workspaces=[])
        if action=="notifications":
            return dict(unread=0)
        if action=="order":
            return dict(id=f["order"],number=1,clinic=clinic["name"],clinic_id=f["clinic"],title="Коронка ZrO₂",
                status="accepted",due_on="2026-12-17",source="digital",items=[],next=[],operations=[],reserves=[],history=[],
                messages=rows["order-chat"],total=450000,pause_history=[],warranty_item_ids=[])
        if action in rows:
            return dict(rows=rows[action],older=None,clinic=clinic,unread=0)
        raise AssertionError(action)

    def serve(route):
        request=route.request
        url=urlsplit(request.url)
        if url.netloc!=urlsplit(ORIGIN).netloc:
            return route.abort()
        if url.path!="/api.php":
            if request.method=="GET" and (url.path=="/" or url.path.startswith(("/assets/","/fonts/"))):
                return route.continue_()
            return route.abort()
        action=parse_qs(url.query)["action"][0]
        if action in fail_once:
            fail_once.remove(action)
            return route.fulfill(status=503,json={"error":"Тестовый сбой связи"})
        if request.method=="GET":
            reads.append(action)
            return route.fulfill(json=get(action))
        source={"message":"order-chat","order-note":"order-notes","clinic-chat-send":"clinic-chat"}[action]
        data=request.post_data_json
        assert data["clinic" if source=="clinic-chat" else "id"]==f["clinic" if source=="clinic-chat" else "order"]
        key="note" if source=="order-notes" else "body"
        assert ("body" not in data if key=="note" else "note" not in data)
        data_row=dict(id=str(len(rows[source])+1),author=user["name"],author_id=user["id"],body=data[key],
            created_at="2026-12-13T04:11:00+05:00",photos=[])
        rows[source].insert(0,data_row)
        route.fulfill(json=dict(id=data_row["id"],ok=True))

    ctx.route("**/*",serve)
    p=ctx.new_page()
    p.set_default_timeout(12000)
    p.on("pageerror",lambda e: errors.append(str(e)))
    order=f["order"]
    p.goto(ORIGIN+"/#/orders/"+order+"?tab=chat")
    def delayed(action,button,field):
        # The response is held AFTER a simulated write, while the next draft is edited.
        p.evaluate("""action=>{
            const send=window.fetch
            window.fetch=async (...args)=>{
                const response=await send(...args)
                if (new URL(response.url).searchParams.get('action')===action){
                    window.fetch=send
                    await new Promise(resolve=>{
                        window.releaseReply=resolve
                        document.body.dataset.held=action
                    })
                }
                return response
            }
        }""",action)
        button.click()
        expect(p.locator("body")).to_have_attribute("data-held",action)
        field.fill("Следующий текст\nСтрока 2")
        p.evaluate("()=>{window.releaseReply();delete window.releaseReply;delete document.body.dataset.held}")
        expect(button).to_be_enabled()
        expect(field).to_have_value("Следующий текст\nСтрока 2")
    msg=p.get_by_role("textbox",name="Сообщение",exact=True)
    public=p.get_by_role("tab",name="С клиникой")
    private=p.get_by_role("tab",name="Внутренние заметки")
    note=p.get_by_role("textbox",name="Внутренняя заметка")
    refresh=p.get_by_role("button",name="Обновить",exact=True)
    submit=p.get_by_role("button",name="Отправить",exact=True)
    record=p.get_by_role("button",name="Сохранить заметку")
    print("Public UI with local fixtures",p.locator('script[src*="assets/index-"]').first.get_attribute("src"))
    expect(msg).to_be_visible()
    expect(p.get_by_text("Клиника · Белая линия",exact=True)).to_be_visible()
    msg.fill("Подтверждаем срок работы")
    with p.expect_response(lambda r:"action=order-chat" in r.url) as reply:
        refresh.click()
    assert reply.value.ok
    expect(msg).to_have_value("Подтверждаем срок работы")
    private.click()
    expect(msg).not_to_be_visible()
    note.fill("Перед выдачей сверить маркировку")
    public.click()
    expect(note).not_to_be_visible()
    expect(msg).to_have_value("Подтверждаем срок работы")
    delayed("message",submit,msg)
    expect(p.get_by_text("Подтверждаем срок работы",exact=True)).to_be_visible()
    assert len(get("order-chat",id=order)["rows"])==1
    assert not get("order-notes",id=order)["rows"]
    check(p,p.get_by_role("tabpanel",name="С клиникой"))
    private.click()
    expect(note).to_have_value("Перед выдачей сверить маркировку")
    delayed("order-note",record,note)
    expect(p.get_by_text("Перед выдачей сверить маркировку",exact=True)).to_be_visible()
    p.get_by_role("tab",name="Основное").click()
    p.get_by_role("tab",name="Переписка").click()
    expect(note).to_have_value("Следующий текст\nСтрока 2")
    note.fill("Напомнить о проверке упаковки")
    check(p,p.get_by_role("tabpanel",name="Внутренние заметки"))
    p.get_by_role("tabpanel",name="Переписка").screenshot(path=folder/"Dental-notes-mobile.png",animations="disabled")
    p.set_viewport_size(dict(width=1440,height=950))
    p.screenshot(path=folder/"Dental-notes.png",animations="disabled")
    fail_once.add("order-notes")
    refresh.click()
    expect(p.get_by_text("Тестовый сбой связи",exact=True)).to_be_visible()
    expect(p.get_by_text("Перед выдачей сверить маркировку",exact=True)).to_be_visible()
    expect(note).to_have_value("Напомнить о проверке упаковки")
    refresh.click()
    expect(p.get_by_text("Тестовый сбой связи",exact=True)).not_to_be_visible()
    fail_once.add("order-note")
    record.click()
    expect(p.get_by_text("Тестовый сбой связи",exact=True)).to_be_visible()
    expect(note).to_have_value("Напомнить о проверке упаковки")
    assert not fail_once
    public.click()
    expect(msg).to_have_value("Следующий текст\nСтрока 2")
    expect(p.get_by_text("Перед выдачей сверить маркировку",exact=True)).not_to_be_visible()
    msg.fill("Спасибо")
    submit.click()
    expect(msg).to_have_value("")
    expect(p.get_by_text("Спасибо",exact=True)).to_be_visible()
    p.screenshot(path=folder/"Dental-notes-chat.png",animations="disabled")
    assert len(get("order-notes",id=order)["rows"])==1
    assert len(get("order",id=order)["messages"])==2
    print("PASS separate drafts, manual refresh, slow responses, order tabs, 6 sizes in each channel. Two public messages and one note.")
    p.goto(ORIGIN+"/#/messages/clinic?clinic="+f["clinic"])
    expect(p.get_by_text("Клиника · Белая линия",exact=True)).to_be_visible()
    msg.fill("Уточните время")
    delayed("clinic-chat-send",submit,msg)
    expect(p.get_by_text("Уточните время",exact=True)).to_be_visible()
    expect(msg).to_have_value("Следующий текст\nСтрока 2")
    assert not errors,errors
    print("PASS general chat addressee and next draft on slow send. No page errors.")
    p.goto("about:blank")
    user.update(id="40000000-0000-4000-8000-000000000004",role="clinic",name="Врач",clinic_id=f["clinic"],
        clinic_doctor_id="50000000-0000-4000-8000-000000000005",journal=False)
    reads.clear()
    p.goto(ORIGIN+"/#/orders/"+order+"?tab=chat")
    expect(msg).to_have_value("")
    expect(p.get_by_text("Лаборатория · Учебная лаборатория",exact=True)).to_be_visible()
    expect(p.get_by_text("Подтверждаем срок работы",exact=True)).to_be_visible()
    expect(private).to_have_count(0)
    expect(p.locator("[name=note]")).to_have_count(0)
    assert "order-chat" in reads and "order-notes" not in reads
    assert not errors,errors
    p.screenshot(path=folder/"Dental-notes-doctor.png",animations="disabled")
    print("PASS retained note and last history after refresh failure, draft on save failure. Doctor has only public messages, no notes query, no staff drafts.")
    browser.close()
