"""Delete only the author's own chat entries. Disposable --delete-chat peer."""
from base64 import b64encode
from urllib.parse import parse_qs,urlsplit
from uuid import uuid4


def fixture(f):
    import quality_checks as qc
    from doctor_access import binary
    from smoke import Client,ORIGIN,has_notification,owner_token,sample_photo

    assert ORIGIN=="https://dental.invalid"
    owner,admin,tech=qc.prepare(f)
    order=qc.create(f,owner,tech,["11"],False)
    other=qc.create(f,owner,tech,["21"],False)
    cid=f["clinic"]
    second=owner.request("clinic",dict(name="Учебная клиника"))["id"]
    clinic,foreign=Client(),Client()
    token=owner.request("invite",dict(id=cid,clinic_doctor_id="clinic"))["token"]
    clinic.register("Клиника",token,f["password"])
    foreign.register("Другая лаборатория",owner_token(),f["password"])
    photo=b64encode(sample_photo()).decode()

    def unread():
        return clinic.request("notifications",summary="1")["unread"]

    def deny(action,data,wrong_parent):
        for actor in (admin,foreign):
            actor.request(action,data,expect=404)
        owner.request(action,dict(data,**wrong_parent),expect=404)

    def remove(action,data):
        key=str(uuid4())
        result=owner.request(action,data,key=key)
        assert result["ok"] and owner.request(action,data,key=key)==result
        owner.request(action,data,expect=404)

    def thread():
        return clinic.request("order-chat",id=order)["rows"]

    before=unread()
    # Keep one other author's entry in each thread to catch broad deletions.
    clinic.request("message",dict(id=order,body="Ответ клиники"))
    clinic.request("message",dict(id=other,body="Другой наряд"))
    owner.request("message",dict(id=order,body="Снимок конструкции",photos=[photo]))
    entry,reply=thread()
    data=dict(id=order,message_id=entry["id"])
    assert entry["body"]=="Снимок конструкции" and reply["body"]=="Ответ клиники"
    assert unread()==before+1 and has_notification(clinic,"message",order)
    deny("message-delete",data,dict(id=other))
    clinic.request("message-delete",data,expect=404)
    owner.request("message-delete",dict(id=order,message_id=reply["id"]),expect=404)
    image,=entry["photos"]
    binary(clinic,"chat-photo",image,"image/jpeg")
    binary(foreign,"chat-photo",image,denied=True)
    remove("message-delete",data)
    assert thread()==[reply] and owner.request("order-chat",id=order)["rows"]==[reply]
    assert [r["body"] for r in owner.request("order",id=order)["messages"]]==["Ответ клиники"]
    inbox={r["id"]:r["body"] for r in owner.request("inbox")}
    assert inbox[order]=="Ответ клиники" and inbox[other]=="Другой наряд"
    assert unread()==before and not has_notification(clinic,"message",order)
    for actor in (owner,clinic):
        binary(actor,"chat-photo",image,denied=True)

    admin.request("order-note",dict(id=order,note="Заметка администратора"))
    note=owner.request("order-note",dict(id=order,note="Приватный комментарий"))["id"]
    data=dict(id=order,message_id=note)
    deny("order-note-delete",data,dict(id=other))
    clinic.request("order-note-delete",data,expect=403)
    remove("order-note-delete",data)
    assert [r["body"] for r in admin.request("order-notes",id=order)["rows"]]==["Заметка администратора"]
    assert thread()==[reply] and unread()==before

    def send(text,photos=None):
        return owner.request("clinic-chat-send",dict(clinic=cid,body=text,photos=photos or []))["id"]

    def general(ids,expected):
        chat=clinic.request("clinic-chat")
        assert [r["id"] for r in chat["rows"]]==ids
        assert chat["unread"]==expected and unread()==before+expected
        return chat["rows"]

    first=send("Уже прочитано")
    pic=send("Общий чат с фото",[photo])
    target=general([pic,first],2)[0]
    attachment,=target["photos"]
    clinic.request("clinic-chat-read",dict(message_id=pic))
    last=send("Пока не прочитано")
    general([last,pic,first],1)
    data=dict(clinic=cid,message_id=pic)
    deny("clinic-chat-delete",data,dict(clinic=second))
    clinic.request("clinic-chat-delete",data,expect=404)
    binary(clinic,"chat-photo",attachment,"image/jpeg")
    binary(foreign,"chat-photo",attachment,denied=True)
    # Removing the last read entry must not revive older messages or read newer ones.
    remove("clinic-chat-delete",data)
    general([last,first],1)
    for actor in (owner,clinic):
        binary(actor,"chat-photo",attachment,denied=True)
    remove("clinic-chat-delete",dict(clinic=cid,message_id=first))
    general([last],1)
    assert has_notification(clinic,"clinic_message",cid)
    remove("clinic-chat-delete",dict(clinic=cid,message_id=last))
    general([],0)
    assert not has_notification(clinic,"clinic_message",cid)

    # The browser peer serves JSON. Both binary attachments were checked above.
    owner.request("message",dict(id=order,body="Сообщение для удаления"))
    message=thread()[0]["id"]
    note=owner.request("order-note",dict(id=order,note="Заметка для удаления"))["id"]
    print("PASS author, cross-lab and parent isolation, retries, photos, notifications and read cursor",flush=True)
    return {"email":owner},dict(order=order,message=message,note=note)


def run(pw,peer,folder):
    from isolated_browser_client import button,check_dialog_actions,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        page=visit("email","orders/"+f["order"]+"?tab=chat")
        url=page.url
        writes=[]
        def action(request):
            return parse_qs(urlsplit(request.url).query).get("action",[""])[0]
        def record(request):
            if request.method=="POST" and action(request) in ("message","order-note","message-delete","order-note-delete"):
                writes.append((action(request),request.post_data_json))
        page.on("request",record)

        def check(internal):
            key="note" if internal else "message"
            command="order-note-delete" if internal else "message-delete"
            label="Удалить заметку" if internal else "Удалить сообщение"
            actions="Действия заметки" if internal else "Действия сообщения"
            field=page.get_by_role("textbox",name="Внутренняя заметка" if internal else "Сообщение",exact=True)
            feed=page.get_by_role("list",name="Заметки лаборатории" if internal else "Диалог с клиникой",exact=True)
            text="Заметка для удаления" if internal else "Сообщение для удаления"
            keep="Заметка администратора" if internal else "Ответ клиники"
            own=feed.get_by_role("listitem").filter(has_text=text)
            other=feed.get_by_role("listitem").filter(has_text=keep)
            expect(other).to_be_visible()
            expect(button(other,actions)).to_have_count(0)
            expect(button(feed,actions)).to_have_count(1)
            draft="Неотправленная заметка" if internal else "Набираю ответ клинике"
            field.fill(draft)
            original=len(writes)
            dialog=page.get_by_role("dialog",name=label+"?",exact=True)
            for confirm in (False,True):
                button(own,actions).click()
                item=page.get_by_role("menuitem",name=label,exact=True)
                expect(item).to_have_attribute("data-variant","destructive")
                expect(item.locator(".lucide-trash-2")).to_be_visible()
                item.click()
                expect(dialog).to_contain_text(text)
                check_dialog_actions(dialog)
                assert len(writes)==original
                if not confirm:
                    page.screenshot(path=folder/f"Dental-delete-{key}.png",animations="disabled")
                    button(dialog,"Отмена").click()
                    expect(dialog).to_be_hidden()
                    expect(own).to_be_visible()
                    expect(field).to_have_value(draft)
                    assert len(writes)==original
                else:
                    with page.expect_response(lambda r:action(r.request)==command) as reply:
                        button(dialog,label).click()
                    assert reply.value.ok
            expect(dialog).to_be_hidden()
            expect(own).to_have_count(0)
            expect(other).to_be_visible()
            expect(button(feed,actions)).to_have_count(0)
            expect(field).to_have_value(draft)
            assert writes[original:]==[(command,dict(id=f["order"],message_id=f[key]))]
            assert page.url==url
            return field,draft

        message,public_draft=check(False)
        page.get_by_role("tab",name="Внутренние заметки",exact=True).click()
        note,private_draft=check(True)
        with page.expect_response(lambda r:action(r.request)=="order-chat") as public:
            page.get_by_role("tab",name="С клиникой",exact=True).click()
        assert [r["body"] for r in public.value.json()["rows"]]==["Ответ клиники"]
        expect(message).to_have_value(public_draft)
        expect(page.get_by_text("Ответ клиники",exact=True)).to_be_visible()
        expect(page.get_by_text("Сообщение для удаления",exact=True)).to_have_count(0)
        with page.expect_response(lambda r:action(r.request)=="order-notes") as private:
            page.get_by_role("tab",name="Внутренние заметки",exact=True).click()
        assert [r["body"] for r in private.value.json()["rows"]]==["Заметка администратора"]
        expect(note).to_have_value(private_draft)
        assert page.url==url
        assert len(writes)==2 and not saved and not errors,(writes,saved,errors)
        print("PASS one order page, author menus, cancel, confirm, preserved replies and both drafts",flush=True)
        from smoke import sample_photo
        page.get_by_role("tab",name="С клиникой",exact=True).click()
        photo=page.get_by_label("Фото (до трёх)",exact=True)
        picker=page.locator("[data-file-picker]")
        expect(picker.locator("svg.lucide-paperclip")).to_be_visible()
        expect(picker).to_contain_text("Прикрепите фото")
        with page.expect_file_chooser() as chooser:
            photo.click(position={"x":12,"y":12})
        def png(name):
            return dict(name=name+".png",mimeType="image/png",buffer=sample_photo())
        assert chooser.value.is_multiple()
        chooser.value.set_files(png("Файл"))
        expect(picker).to_contain_text("Файл.png")
        form=photo.locator("xpath=ancestor::form")
        for width in (1440,390,320):
            page.set_viewport_size(dict(width=width,height=820))
            photo.set_input_files(png("Длинное имя файла "*8))
            assert form.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),width
            button(picker,"Убрать выбранные фото").click()
            expect(picker).to_contain_text("Прикрепите фото")
            expect(message).to_have_value(public_draft)
            height=picker.locator(".file-zone").bounding_box()["height"]
            if width==1440:
                assert height==button(form,"Отправить").bounding_box()["height"],(width,height)
            form.screenshot(path=folder/f"Dental-attach-{width}.png",animations="disabled")
        from file_drop_browser import drop_files
        drop_files(photo,[png("Файл"),png("Снимок")])
        expect(picker).to_contain_text("Фото · 2")
        message.fill("")
        assert not message.evaluate("el=>el.required")
        # The isolated peer only carries JSON. File access is covered by the fixture.
        page.route("**/api.php?action=chat-photo&*",lambda r:r.fulfill(content_type="image/png",body=sample_photo()))
        with page.expect_response(lambda r:action(r.request)=="message") as sent:
            button(form,"Отправить").click()
        assert sent.value.ok and len(writes[-1][1]["photos"])==2
        expect(picker).to_contain_text("Прикрепите фото")
        expect(button(picker,"Убрать выбранные фото")).to_have_count(0)
        assert message.evaluate("el=>el.required") and not errors,errors
        print("PASS paperclip, multiple files, long names, clear, send and reset",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
