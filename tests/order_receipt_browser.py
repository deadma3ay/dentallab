"""Order receipts against the disposable --row-actions peer. No live postings."""
import json
import re
from isolated_browser_client import button, expect, launch, read_peer, session


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    def state(step="read"):
        print(json.dumps({"simulation":step}),file=peer.stdin,flush=True)
        return read_peer(peer)
    def command(action):
        return lambda r:"action=receipt-"+action in r.url
    path="journal/"+f["order"]+"?focus=payment"
    try:
        from datetime import date, timedelta
        page=visit("administrator",path)
        print("UI",page.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        def controls(p):
            dialog=p.get_by_role("dialog")
            return (dialog,dialog.get_by_label("Сумма оплаты, ₽",exact=True),
                dialog.get_by_label("Номер или основание",exact=True),
                dialog.get_by_role("region",name="Распределение оплаты"),
                button(dialog,"Записать оплату"))
        dlg,total,ref,plan,confirm=controls(page)
        expect(total).to_have_value("4500.00")
        expect(confirm).to_have_count(0)
        expect(button(dlg,"Проверить распределение")).to_have_count(0)
        ref.fill("   ")
        expect(dlg).to_contain_text("Введите номер или основание")
        total.fill("4500,01")
        ref.fill("QA 1")
        expect(dlg).to_contain_text("Сумма превышает долг")
        total.fill("10,001")
        expect(dlg).to_contain_text("с точностью до копейки")
        expect(confirm).to_have_count(0)
        # Deliver an old HTTP response after the new one, even if aborted.
        page.evaluate("""() => {
          const fetchNow=window.fetch
          window.fetch=async (url,options)=>{
            const res=await fetchNow(url,options)
            if (url.includes('action=receipt-plan') && JSON.parse(options.body).amount==='1200')
              await new Promise(resolve=>window.releaseOld=resolve)
            return res
          }
        }""")
        total.fill("1200")
        page.wait_for_function("() => !!window.releaseOld")
        total.fill("3000,01")
        expect(plan).to_contain_text(re.compile(r"Останется по наряду 1\s*499,99"))
        page.evaluate("()=>window.releaseOld()")
        ref.press("Enter")
        expect(plan).to_contain_text(re.compile(r"Останется по наряду 1\s*499,99"))
        assert state()["balance"]==450000
        for label,value in [("Номер или основание","QA 2"),("Комментарий","Изменение"),("Дата оплаты",(date.fromisoformat(f["day"])-timedelta(days=1)).isoformat())]:
            field=dlg.get_by_label(label,exact=True)
            with page.expect_response(command("plan")) as res:
                field.fill(value)
                expect(confirm).to_have_count(0)
            if label=="Дата оплаты":
                assert res.value.status==409
                field.fill(f["day"])
            else:
                assert res.value.ok
            expect(confirm).to_be_enabled()
        dlg.get_by_role("combobox",name="Способ оплаты").click()
        with page.expect_response(command("plan")) as change:
            page.get_by_role("option",name="Наличные").click()
        assert change.value.request.post_data_json["method"]=="cash"
        expect(confirm).to_be_enabled()
        print("PASS latest plan wins. Enter cannot post, cents, method, date, comment and reference rechecked.",flush=True)
        assert state("finish")["balance"]==900000
        with page.expect_response(command("confirm")) as stale:
            confirm.click()
        assert stale.value.status==409
        expect(dlg).to_contain_text("Долг по наряду изменился")
        expect(confirm).to_have_count(0)
        button(dlg,"Обновить наряд").click()
        expect(total).to_have_value("9000.00")
        ref.fill("QA 3")
        expect(plan).to_contain_text(re.compile(r"Останется по наряду 0,00"))
        expect(plan).to_contain_text("11")
        expect(plan).to_contain_text("12")
        for width,height in [(1366,800),(1024,768),(768,1024),(844,390),(320,680),(390,844)]:
            page.set_viewport_size(dict(width=width,height=height))
            confirm.scroll_into_view_if_needed()
            assert dlg.evaluate("d=>d.scrollWidth<=d.clientWidth+1"),width
            assert plan.evaluate("d=>d.scrollWidth<=d.clientWidth+1"),width
            assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            if width<=1024:
                controls_on_screen=dlg.locator('.order-receipt :is(button,input):visible')
                sizes=controls_on_screen.evaluate_all("els=>els.map(e=>[e.offsetWidth,e.offsetHeight])")
                assert len(sizes)>=7 and all(min(s)>=44 for s in sizes),(width,sizes)
            if width in (1366,390):
                page.screenshot(path=folder/f"Dental-order-payment-{width}.png",animations="disabled")
        assert state("revoke")["balance"]==900000
        with page.expect_response(command("confirm")) as denied:
            confirm.click()
        assert denied.value.status==403
        expect(confirm).to_have_count(0)
        assert state()["balance"]==900000
        print("PASS second handoff invalidates preview. Two crowns, 6 sizes, 44px touch targets, revoked grant blocks confirmation.",flush=True)

        page=visit("email",path)
        dlg,total,ref,plan,confirm=controls(page)
        expect(total).to_have_value("9000.00")
        ref.fill("QA 4")
        total.fill("9000,01")
        button(dlg,"Проверить распределение").click()
        expect(dlg).to_contain_text("На балансе клиники останется 0,01")
        button(dlg,"Изменить").click()
        total.fill("5000,01")
        expect(plan).to_contain_text(re.compile(r"Останется по наряду 3\s*999,99"))
        confirm.scroll_into_view_if_needed()
        page.screenshot(path=folder/"Dental-order-payment-partial.png",animations="disabled")
        # Commit through the peer, then lose the first acknowledgement.
        page.evaluate("""() => {
          const fetchNow=window.fetch
          let lose=true
          window.fetch=async (url,options)=>{
            const res=await fetchNow(url,options)
            if (lose && res.ok && url.includes('action=receipt-confirm')){
              lose=false
              throw new Error('test response lost')
            }
            return res
          }
        }""")
        with page.expect_response(command("confirm")) as first:
            confirm.click()
        retry=button(dlg,"Повторить запрос")
        expect(retry).to_be_enabled()
        expect(total).to_be_disabled()
        expect(ref).to_be_disabled()
        assert state()["balance"]==399999
        with page.expect_response(command("confirm")) as second:
            retry.click()
        assert first.value.request.headers["x-request-id"]==second.value.request.headers["x-request-id"]
        assert first.value.request.post_data==second.value.request.post_data and second.value.ok
        expect(total).to_have_value("3999.99")
        assert state()["balance"]==399999
        ref.fill("QA 4")
        expect(dlg).to_contain_text("уже зарегистрировано")
        expect(confirm).to_have_count(0)
        ref.fill("QA 5")
        expect(plan).to_contain_text("Останется по наряду 0,00")
        with page.expect_response(command("confirm")) as final:
            confirm.click()
        assert final.value.ok
        expect(total).to_have_count(0)
        assert state()["balance"]==0 and not errors,errors
        print("PASS excess reviewed separately. Lost response replayed once, duplicate reference refused. 5000.01 + 3999.99 = 9000.00.")
    finally:
        browser.close()


def office(pw,peer,folder):
    from isolated_browser_client import check, check_dialog_actions
    from office_debt_browser import row_payment
    from order_menu import order_step
    f,visit,_,errors,browser=session(pw,peer)
    def state(step="read"):
        print(json.dumps({"simulation":step}),file=peer.stdin,flush=True)
        return read_peer(peer)
    def line(page):
        return page.locator("tbody tr").filter(has=page.locator('[data-order-link="'+f["order"]+'"]'))
    def form(page,sum_text,reference):
        dialog=page.get_by_role("dialog")
        expect(dialog.get_by_label("Сумма оплаты, ₽",exact=True)).to_have_value(sum_text)
        dialog.get_by_label("Номер или основание",exact=True).fill(reference)
        expect(button(dialog,"Записать оплату")).to_be_enabled()
        return dialog
    try:
        path="orders?status=active&q="+str(f["number"])+"&sort=due"
        p=visit("administrator",path)
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        row=line(p)
        expect(p.get_by_role("tab",name="С долгом")).to_have_count(0)
        expect(row).to_contain_text("Сдано 1 из 2")
        expect(row).to_contain_text(re.compile(r"9\s*000,00"))
        expect(row).to_contain_text(re.compile(r"Начислено 4\s*500,00"))
        order_step(p,"Сдать",row=row)
        check(p,row,folder,"partial","office-receipt")
        expect(row.get_by_role("button",name=re.compile("Учесть оплату по наряду"))).to_have_count(0)
        row_payment(p,row,f["number"])
        d=form(p,"4500.00","ОП-1")
        expect(d).to_contain_text("Сдано 1 из 2")
        expect(d.get_by_text("Коронка ZrO₂ · 11",exact=True)).to_be_visible()
        expect(button(d,"Выбрать работы")).to_have_count(0)
        d.get_by_text("Добавить комментарий").click()
        d.get_by_label("Комментарий",exact=True).fill("Первая выдача")
        d.get_by_text("Добавить комментарий").click()
        d.get_by_label("Сумма оплаты, ₽",exact=True).fill("1500")
        expect(d).to_contain_text(re.compile(r"Останется по наряду 3\s*000,00"))
        for width in (320,390,1366):
            p.set_viewport_size(dict(width=width,height=890))
            check_dialog_actions(d)
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
            button(d,"Записать оплату").scroll_into_view_if_needed()
            expect(button(d,"Записать оплату")).to_be_in_viewport()
            if width!=320:
                d.screenshot(path=folder/f"Dental-office-receipt-pay-{width}.png",animations="disabled")
        button(d,"Записать оплату").click()
        expect(d).to_have_count(0)
        expect(row).to_contain_text(re.compile(r"Долг 3\s*000,00"))
        expect(p.get_by_role("status").filter(has_text="Оплата учтена")).to_contain_text(re.compile(r"1\s*500,00"))
        expect(p.get_by_role("link",name="Открыть счёт")).to_have_count(0)
        expect(row.locator("[data-order-link]")).to_be_focused()
        assert p.url.endswith("#/"+path) and state()["balance"]==300000
        print("PASS ordinary administrator pays 1500 for one of two crowns. Filter, row focus, remaining 3000 and no invoice link.",flush=True)
        row.locator("[data-order-link]").click()
        expect(p.get_by_text("Выдана",exact=True)).to_be_visible()
        expect(p.get_by_text("Начислено за сданные работы",exact=True)).to_be_visible()
        button(p,"Оплата").click()
        d=form(p,"3000.00","ОП-2")
        button(d,"Записать оплату").click()
        expect(p.get_by_text("Сданное оплачено",exact=True)).to_be_visible()
        assert state()["balance"]==0
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(row).to_contain_text("Сданное оплачено")
        row_payment(p,row,f["number"],available=False)
        expect(row.get_by_role("button",name=re.compile("Учесть оплату по наряду"))).to_have_count(0)
        order_step(p,"Сдать",row=row)
        assert state("finish")["balance"]==450000
        p=visit("administrator","orders?status=all")
        row=line(p)
        row_payment(p,row,f["number"])
        d=form(p,"4500.00","ОП-3")
        assert state("revoke")["balance"]==450000
        with p.expect_response(lambda r:"action=receipt-confirm" in r.url) as reply:
            button(d,"Записать оплату").click()
        assert reply.value.status==403
        button(d,"Обновить наряд").click()
        expect(d).to_contain_text("Приём оплаты по этому наряду недоступен")
        button(d,"Вернуться").click()
        expect(row).not_to_contain_text("Долг")
        row_payment(p,row,f["number"],available=False)
        expect(row.get_by_role("button",name=re.compile("Учесть оплату по наряду"))).to_have_count(0)
        assert state()["balance"]==450000
        print("PASS card settles the first crown only. Second handoff adds 4500. Revocation after preview rejects posting and hides debt.",flush=True)
        p=visit("email","orders?status=debt")
        row=line(p)
        row_payment(p,row,f["number"])
        d=form(p,"4500.00","ОП-4")
        button(d,"Записать оплату").click()
        expect(p.get_by_role("status").filter(has_text="Долг по наряду №")).to_contain_text("погашен")
        expect(row).to_have_count(0)
        assert state()["balance"]==0 and not errors,errors
        print("PASS owner settles second crown, row leaves debt filter. Two handoffs, total paid 9000.",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    import sys
    ordinary=sys.argv[1:2]==["--office"]
    if ordinary:
        sys.argv.pop(1)
    launch(office if ordinary else run)
