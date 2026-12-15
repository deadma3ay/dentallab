"""Use the existing disposable --office-draft and --journal-multi-draft peers."""
import re
from urllib.parse import parse_qs,urlsplit


def draft_tab(page,count):
    from isolated_browser_client import expect
    tab=page.get_by_role("tab",name=f"Черновики · {count}",exact=True)
    expect(tab).to_be_visible()
    expect(page.get_by_role("button",name=re.compile("^Мои черновики"))).to_have_count(0)
    return tab


def open_drafts(page,count):
    from isolated_browser_client import expect
    tab=draft_tab(page,count)
    if tab.get_attribute("aria-selected")!="true":
        tab.click()
    expect(tab).to_have_attribute("aria-selected","true")
    expect(page.get_by_role("dialog",name="Мои черновики")).to_have_count(0)
    table=page.get_by_role("table",name="Мои черновики",exact=True)
    expect(table).to_be_visible()
    expect(table.get_by_role("link",name="Продолжить",exact=True)).to_have_count(count)
    expect(table.get_by_role("button",name="Удалить черновик",exact=True)).to_have_count(count)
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
        resume=table.get_by_role("link",name="Продолжить",exact=True)
        expect(resume).to_have_attribute("href","#"+urlsplit(original).fragment)
        resume.click()
        page.wait_for_url(original)
        expect(button(page,"Удалить черновик")).to_be_enabled()
        resume_back(page).click()
        table=open_drafts(page,1)
        row=table.get_by_role("row").filter(has=page.get_by_role("link",name="Продолжить",exact=True))
        remove=button(row,"Удалить черновик")
        expect(remove.locator(".lucide-trash-2")).to_be_visible()
        expect(remove).to_have_css("color","rgb(186, 39, 45)")
        dialog=page.get_by_role("dialog",name="Удалить черновик?",exact=True)
        writes=[]
        page.on("request",lambda req:writes.append(req) if req.method=="POST" and "draft-clear" in req.url else None)
        for width in (1366,390,320):
            page.set_viewport_size(dict(width=width,height=820))
            expect(remove).to_be_visible()
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            assert table.evaluate("el=>el.parentElement.scrollWidth<=el.parentElement.clientWidth+1"),width
            for control in (resume,remove):
                assert control.evaluate("el=>el.offsetHeight>=(innerWidth<768?44:32)"),width
            table.screenshot(path=folder/f"Dental-{mode}-draft-tab-{width}.png",animations="disabled")
            remove.click()
            back=button(dialog,"Вернуться")
            expect(back).to_be_focused()
            check_dialog_actions(dialog)
            back.press("Enter")
            expect(dialog).to_have_count(0)
            expect(remove).to_be_focused()
            expect(draft_tab(page,1)).to_have_attribute("aria-selected","true")
            assert not writes
        page.reload()
        expect(draft_tab(page,1)).to_have_attribute("aria-selected","true")
        expect(resume).to_have_attribute("href","#"+urlsplit(original).fragment)
        remove.click()
        confirm=button(dialog,"Удалить")
        expect(confirm.locator(".lucide-trash-2")).to_be_visible()
        confirm.click()
        expect(dialog).to_have_count(0)
        for refresh in (False,True):
            if refresh:
                page.reload()
            expect(draft_tab(page,0)).to_have_attribute("aria-selected","true")
            expect(page.get_by_text("Черновиков пока нет",exact=False)).to_be_visible()
            expect(page.get_by_role("link",name="Продолжить",exact=True)).to_have_count(0)
            expect(button(page,"Удалить черновик")).to_have_count(0)
        assert len(writes)==1 and not errors and not saved,(writes,errors,saved)
        assert parse_qs(urlsplit(writes[0].url).query)["action"]==[mode+"-draft-clear"]
        assert writes[0].post_data_json["draft_id"]==draft_id and writes[0].post_data_json["revision"]
        print("PASS",mode,"draft tab, one back link, cancel at 1366/390/320, one confirmed delete, counter and reload")
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
