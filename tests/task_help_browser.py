"""Technician to owner and back on the isolated --task-help fixture."""
from isolated_browser_client import button, check, expect, launch, session


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    order=f["order"]
    question="На скане не видно границу. Как продолжить?"
    answer="Посмотри второй скан в задании."
    try:
        p=visit("technician","production?order="+order)
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        def table(page):
            return page.get_by_role("table",name="Производственные задания")
        rows=table(p).locator("tbody tr")
        expect(rows).to_have_count(2)
        button(rows.first,"Взять").click()
        expect(button(rows.first,"Пауза")).to_be_visible()
        p.set_viewport_size(dict(width=390,height=844))
        button(rows.first,"Нужна помощь").click()
        form=p.get_by_role("dialog")
        action=button(form,"Приостановить и сообщить")
        expect(action).to_be_disabled()
        form.get_by_label("Что мешает работе?",exact=True).fill(question)
        form.screenshot(path=folder/"Dental-help-report.png")
        action.click()
        expect(form).not_to_be_visible()
        expect(rows.first).to_contain_text(question)
        expect(button(rows.first,"Продолжить")).to_be_visible()
        expect(button(rows.last,"Взять")).to_be_visible()
        check(p,table(p),folder,"waiting","help")
        print("PASS technician reports on phone, first paused, second available",flush=True)

        office=visit("administrator","journal/"+order)
        expect(office.locator("body")).to_contain_text("Техник смены")
        expect(office.locator("body")).not_to_contain_text(question)
        expect(office.get_by_role("link",name="Ответить технику")).to_have_count(0)
        office.context.close()
        account=visit("email","journal")
        link=account.get_by_role("link",name="Ответить технику",exact=True)
        expect(link).to_be_visible()
        expect(link).to_have_attribute("href","#/production?order="+order)
        account.set_viewport_size(dict(width=390,height=844))
        expect(link).to_be_visible()
        link.click()
        expect(table(account)).to_contain_text(question)
        check(account,table(account),folder,"question","help")
        account.context.close()

        owner=visit("email","notifications")
        owner.get_by_role("link",name="Технику нужна помощь",exact=True).click()
        response=table(owner).locator("tbody tr").filter(has_text=question)
        button(response,"Ответить технику").click()
        dialog=owner.get_by_role("dialog")
        expect(dialog).to_contain_text(question)
        dialog.get_by_label("Ваш ответ",exact=True).fill(answer)
        dialog.screenshot(path=folder/"Dental-help-reply.png")
        button(dialog,"Отправить ответ").click()
        expect(response).to_contain_text(answer)
        expect(button(response,"Ответить технику")).to_have_count(0)
        print("PASS private text, owner journal link on both screens, owner notification and reply",flush=True)

        p.context.close()
        p=visit("technician","notifications")
        p.get_by_role("link",name="Владелец ответил на ваш вопрос",exact=True).click()
        row=table(p).locator("tbody tr").filter(has_text=question)
        expect(row).to_contain_text(answer)
        expect(button(row,"Продолжить")).to_be_visible()
        check(p,table(p),folder,"answer","help")
        button(row,"Понятно").click()
        expect(button(table(p),"Продолжить")).to_be_visible()
        expect(table(p)).not_to_contain_text(question)
        button(table(p),"Продолжить").click()
        expect(button(table(p),"Пауза")).to_be_visible()
        owner=visit("email","orders/"+order+"?tab=work")
        owner.get_by_text("Прошлые вопросы · 1",exact=True).click()
        expect(owner.get_by_text(answer,exact=True)).to_be_visible()
        print("PASS acknowledgement keeps timer paused, manual resume, owner archive, 360 to 1440",flush=True)
        assert not errors,errors
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
