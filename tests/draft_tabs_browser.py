"""Use the existing disposable --office-draft and --journal-multi-draft peers."""
import re
from urllib.parse import parse_qs,urlsplit


def draft_tab(page,count):
    from isolated_browser_client import expect
    tab=page.get_by_role("tab",name=f"Черновики · {count}",exact=True)
    expect(tab).to_be_visible()
    expect(page.get_by_role("button",name=re.compile("^Мои черновики"))).to_have_count(0)
    return tab


def draft_links(table):
    return table.get_by_role("link",name=re.compile("^Продолжить черновик · "))


def draft_actions(table):
    return table.get_by_role("button",name=re.compile("^Действия черновика · "))


def open_drafts(page,count):
    from isolated_browser_client import expect
    tab=draft_tab(page,count)
    if tab.get_attribute("aria-selected")!="true":
        tab.click()
    expect(tab).to_have_attribute("aria-selected","true")
    expect(page.get_by_role("dialog",name="Мои черновики")).to_have_count(0)
    table=page.get_by_role("table",name="Мои черновики",exact=True)
    expect(table).to_be_visible()
    expect(draft_links(table)).to_have_count(count)
    expect(draft_actions(table)).to_have_count(count)
    expect(table.get_by_role("button")).to_have_count(count)
    expect(table.get_by_role("link",name="Продолжить",exact=True)).to_have_count(0)
    return table


def resume_back(page):
    from isolated_browser_client import expect
    back=page.get_by_role("link",name="Назад",exact=True)
    expect(back).to_have_count(1)
    expect(back).to_be_visible()
    expect(back).to_have_text("Назад")
    expect(back.locator(".lucide-arrow-left")).to_be_visible()
    expect(page.get_by_text("К списку нарядов",exact=True)).to_have_count(0)
    return back


def run(pw,peer,folder):
    from isolated_browser_client import button,check_dialog_actions,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    office="change" in f
    mode="office" if office else "journal"
    try:
        page=visit("administrator","orders/new?draft="+f["change"] if office else "journal/new?fresh=1")
        if office:
            button(page,"Применить изменения").click()
            expect(button(page,"Отложить")).to_be_enabled()
        else:
            clinic=page.get_by_label("Клиника",exact=True)
            clinic.fill("Смирнова")
            expect(page.get_by_role("option")).to_have_count(1)
            clinic.press("Enter")
            page.get_by_label("Срок",exact=True).fill(f["due"])
            page.wait_for_url(re.compile(r"#/journal/new\?draft=[0-9a-f-]{36}$"))
        expect(button(page,"Удалить черновик")).to_be_enabled()
        original=page.url
        draft_id=parse_qs(urlsplit(original).fragment.split("?",1)[1])["draft"][0]
        if office:
            button(page,"Отложить").click()
        else:
            resume_back(page).click()
        table=open_drafts(page,1)
        resume=draft_links(table)
        href="#"+urlsplit(original).fragment
        expect(resume).to_have_attribute("href",href)
        expect(resume).to_have_text(re.compile(r"\S"))
        clinic=resume.inner_text()
        trigger=draft_actions(table)
        expect(trigger.locator(".lucide-ellipsis")).to_be_visible()
        menu=page.get_by_role("menu")
        edit=menu.get_by_role("menuitem",name="Продолжить",exact=True)
        remove=menu.get_by_role("menuitem",name="Удалить черновик",exact=True)
        trigger.click()
        expect(edit).to_have_attribute("href",href)
        expect(edit.locator(".lucide-pencil")).to_be_visible()
        edit.click()
        page.wait_for_url(original)
        expect(button(page,"Удалить черновик")).to_be_enabled()
        resume_back(page).click()
        table=open_drafts(page,1)
        dialog=page.get_by_role("dialog",name="Удалить черновик?",exact=True)
        writes=[]
        page.on("request",lambda req:writes.append(req) if req.method=="POST" and "draft-clear" in req.url else None)
        for width in (1366,390,320):
            page.set_viewport_size(dict(width=width,height=820))
            expect(trigger).to_be_visible()
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            assert table.evaluate("el=>el.parentElement.scrollWidth<=el.parentElement.clientWidth+1"),width
            for control in (resume,trigger):
                assert control.evaluate("el=>el.offsetHeight>=(innerWidth<768?44:32)"),width
            trigger.click()
            expect(menu.get_by_role("menuitem")).to_have_count(2)
            expect(edit).to_have_attribute("href",href)
            expect(remove.locator(".lucide-trash-2")).to_be_visible()
            expect(remove).to_have_css("color","rgb(186, 39, 45)")
            for control in (edit,remove):
                assert control.evaluate("el=>el.offsetHeight>=(innerWidth<768?44:32)"),width
            page.screenshot(path=folder/f"Dental-{mode}-draft-tab-{width}.png",animations="disabled")
            remove.click()
            back=button(dialog,"Вернуться")
            expect(back).to_be_focused()
            expect(dialog).to_contain_text(clinic)
            check_dialog_actions(dialog)
            back.press("Enter")
            expect(dialog).to_have_count(0)
            expect(trigger).to_be_focused()
            expect(draft_tab(page,1)).to_have_attribute("aria-selected","true")
            assert not writes
        page.reload()
        expect(draft_tab(page,1)).to_have_attribute("aria-selected","true")
        expect(resume).to_have_attribute("href",href)
        trigger.click()
        remove.click()
        confirm=button(dialog,"Удалить")
        expect(confirm.locator(".lucide-trash-2")).to_be_visible()
        assert not writes
        confirm.click()
        expect(dialog).to_have_count(0)
        for refresh in (False,True):
            if refresh:
                page.reload()
            expect(draft_tab(page,0)).to_have_attribute("aria-selected","true")
            expect(page.get_by_text("Черновиков пока нет",exact=False)).to_be_visible()
            expect(draft_links(page)).to_have_count(0)
            expect(draft_actions(page)).to_have_count(0)
            expect(page.get_by_role("link",name="Продолжить",exact=True)).to_have_count(0)
            expect(button(page,"Удалить черновик")).to_have_count(0)
        assert len(writes)==1 and not errors and not saved,(writes,errors,saved)
        assert parse_qs(urlsplit(writes[0].url).query)["action"]==[mode+"-draft-clear"]
        assert writes[0].post_data_json["draft_id"]==draft_id and writes[0].post_data_json["revision"]
        print("PASS",mode,"draft actions, one back link, cancel and refocus at 1366/390/320, one confirmed delete, counter and reload")
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
