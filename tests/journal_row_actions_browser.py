"""Journal menu, A5 working copies and access to handoff acts and receipts.
Only run with the disposable --row-actions peer. Never opens a real print dialog.
"""
import json
import re


def fixture():
    from receipt_selection_browser import fixture as ready
    users,f=ready()
    owner=users["email"]
    order=f["order"]
    row=owner.request("journal",id=order)
    ids=[i["id"] for i in row["items"]]
    owner.request("journal-handoff",dict(id=order,item_ids=ids[:1],recipient="Представитель А",handed_on=row["today"]))
    row=owner.request("journal",id=order)
    assert row["command"]=="handoff" and row["balance"]==450000 and not row["documents"]
    f.update(number=row["number"],code=row["case_code"],day=row["today"],last=ids[1])
    return users,f


def simulate(owner,f,step):
    order=f["order"]
    if step=="revoke":
        member=next(m for m in owner.request("staff")["accounts"] if m["role"]=="administrator")
        owner.request("staff-receipt-access",dict(id=member["id"],enabled=False,revision=member["receipt_revision"]))
    if step=="finish":
        owner.request("journal-handoff",dict(id=order,item_ids=[f["last"]],recipient="Представитель Б",handed_on=f["day"]))
    if step=="issue":
        card=owner.request("journal",id=order)
        done={d["handoff_id"] for d in card["documents"] if d["kind"]=="act"}
        handoff=next(h for h in card["handoffs"] if h["id"] not in done)
        params=dict(id=order,kind="act",handoff_id=handoff["id"])
        preview=owner.request("document-preview",**params)
        owner.request("issue",dict(params,preview_hash=preview["preview_hash"]))
    row=owner.request("journal",id=order)
    return dict(balance=row["balance"],documents=[d["kind"] for d in row["documents"]],issued=len(row["handoffs"]))


def run(pw,peer,folder):
    from isolated_browser_client import session,button,expect,read_peer
    f,visit,_,errors,browser=session(pw,peer)
    def state(step="read"):
        print(json.dumps({"simulation":step}),file=peer.stdin,flush=True)
        return read_peer(peer)
    try:
        p=visit("administrator","journal")
        p.set_viewport_size(dict(width=1366,height=768))
        n=str(f["number"])
        print("UI",p.locator('script[src*="assets/index-"]').get_attribute("src"),flush=True)
        menu=button(p,"Действия наряда № "+n)
        def select(text):
            menu.click()
            p.get_by_role("menuitem",name=text,exact=True).click()
        expect(menu).to_be_visible()
        search=p.get_by_role("searchbox",name="Найти наряд")
        search.fill("Белая линия")
        p.wait_for_url(re.compile(r".*#/journal$"))
        p.wait_for_timeout(350)
        expect(menu).to_be_visible()
        p.evaluate("()=>{window.calls=0;window.print=()=>{window.calls+=1}}")
        writes=[]
        p.on("request",lambda r:writes.append(r.url) if r.method=="POST" else None)
        for width in (1024,1188,1366,390,320,1366):
            p.set_viewport_size(dict(width=width,height=768))
            expect(menu).to_be_visible()
            expect(p.locator(".journal-commands:visible > a")).to_have_count(0)
            expect(p.get_by_role("button",name=re.compile("Напечатать наряд"))).to_have_count(0)
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            assert menu.evaluate("""el=>el.parentElement.scrollWidth<=el.parentElement.clientWidth+1&&
                el.parentElement.parentElement.scrollWidth<=el.parentElement.parentElement.clientWidth+1"""),width
            if width<1024:
                rect=menu.bounding_box()
                assert min(rect["width"],rect["height"])>=44,rect
            if width in (390,1366):
                p.screenshot(path=folder/("Dental-row-"+str(width)+".png"),animations="disabled")
        button(p,"Столбцы").click()
        columns=p.get_by_role("dialog",name="Столбцы таблицы")
        grid=p.get_by_role("table",name="Наряды",exact=True)
        expect(columns).to_be_visible()
        extra=columns.get_by_role("checkbox",name="Дата создания",exact=True)
        expect(extra).not_to_be_checked()
        extra.click()
        expect(grid.locator("thead th").filter(has_text="Дата создания")).to_be_visible()
        expect(extra).to_be_checked()
        button(columns,"Готово").click()
        created=grid.locator("thead th").filter(has_text="Дата создания")
        work=grid.locator("thead th").filter(has_text="Работа")
        created.drag_to(work,target_position={"x":12,"y":14})
        expect(grid.locator('thead th').filter(has_text="Дата создания")).to_be_visible()
        def verify_position():
            labels=grid.locator('thead th').all_text_contents()
            assert labels.index("Дата создания")+1==labels.index("Работа"),labels
        verify_position()
        button(p,"Столбцы").click()
        extra.click()
        expect(created).to_have_count(0)
        extra.click()
        expect(created).to_be_visible()
        verify_position()
        print("PASS optional column position survives hide and show",flush=True)
        columns.get_by_role("checkbox",name="Работа",exact=True).click()
        expect(grid.locator("thead th").filter(has_text="Работа")).to_be_hidden()
        button(columns,"Сбросить").click()
        expect(grid.locator("thead th").filter(has_text="Работа")).to_be_visible()
        expect(grid.locator("thead th").filter(has_text="Дата создания")).to_have_count(0)
        button(columns,"Готово").click()
        print("PASS single menu for core columns, journal options and reset",flush=True)
        for name,style in (("Компактная","compact"),("Обычная","normal")):
            button(p,"Столбцы").click()
            p.get_by_role("button",name=name).click()
            expect(p.locator(".journal-"+style)).to_be_visible()
            assert menu.evaluate("el=>el.parentElement.scrollWidth<=el.parentElement.clientWidth+1")
        before=state()
        assert before=={"balance":450000,"documents":[],"issued":1}
        for index in (1,2):
            pos=menu.bounding_box()["y"]
            with p.expect_response(lambda r:"action=journal-batch" in r.url) as reply:
                select("Напечатать наряд")
            assert reply.value.ok and "papers=1" in reply.value.url and f["order"] in reply.value.url
            assert not any(key in reply.value.text() for key in ["unit_price","payment","balance","billing_rate"])
            try:
                p.wait_for_function("n=>window.calls===n",arg=index,timeout=5000)
            except Exception:
                print(p.evaluate("()=>[window.calls,document.hidden,document.fonts.status]"),errors,p.locator("body").inner_text()[-480:],flush=True)
                raise
            printed=p.locator("body > .single-paper")
            expect(printed).to_have_count(1)
            p.emulate_media(media="print")
            expect(printed).to_be_visible()
            expect(printed).to_contain_text("Технический наряд № "+n)
            for value in (f["code"],"Смирнова","11","12","A2","Коронка"):
                expect(printed).to_contain_text(value)
            visible=p.locator("body").inner_text()
            assert "Технический наряд" in visible and not any(s in visible for s in ("₽","Оплата","Долг","Акт сдачи","Сумма")),visible
            if index==1:
                pdf=p.pdf(prefer_css_page_size=True,print_background=True,path=folder/"Dental-row-sheet.pdf")
                sizes=re.findall(rb"/MediaBox\s*\[\s*0\s+0\s+([0-9.]+)\s+([0-9.]+)",pdf)
                assert len(sizes)==1 and 415<float(sizes[0][0])<425 and 590<float(sizes[0][1])<601,sizes
                print("PASS one A5 page, media box",sizes,flush=True)
            p.emulate_media(media="screen")
            p.evaluate("window.dispatchEvent(new Event('afterprint'))")
            expect(printed).to_have_count(0)
            expect(menu).to_be_focused()
            assert abs(pos-menu.bounding_box()["y"])<=2
            expect(search).to_have_value("Белая линия")
        # A stale row may still show the icon after a colleague cancels an order.
        p.route("**/api.php?action=journal-batch*",lambda route:route.fulfill(json={
            "orders":[{"id":f["order"],"status":"canceled","paper":None}]}),times=1)
        select("Напечатать наряд")
        expect(p.get_by_text("Наряд отменён.")).to_be_visible()
        assert p.evaluate("window.calls")==2
        p.keyboard.press("Escape")
        expect(menu).to_be_focused()
        assert not writes,writes
        assert state()==before
        print("PASS two prints, one page, no prices, POST, document or payment. Search, focus and position restored.",flush=True)
        def leave():
            p.keyboard.press("Escape")
            expect(menu).to_be_visible()
            expect(search).to_have_value("Белая линия")
        menu.click()
        expect(p.get_by_role("menu")).to_have_css("opacity","1")
        p.screenshot(path=folder/"Dental-row-menu.png",animations="disabled")
        p.get_by_role("menuitem",name="Акты сдачи").click()
        acts=p.locator('[data-part="acts"]')
        expect(acts).to_be_focused()
        expect(acts).to_contain_text("Представитель А")
        button(acts,"Предпросмотр акта").click()
        preview=p.get_by_role("dialog",name="Проверка перед выпуском")
        expect(preview).to_contain_text("Представитель А")
        expect(preview).to_contain_text(re.compile(r"4\s*500,00"))
        p.screenshot(path=folder/"Dental-row-act.png",animations="disabled")
        button(preview,"Вернуться к форме").click()
        expect(preview).to_have_count(0)
        leave()
        select("Учесть оплату")
        payment=p.locator('[data-part="payment"]')
        expect(payment).to_be_focused()
        amount=p.get_by_label("Сумма оплаты, ₽",exact=True)
        expect(amount).to_have_value("4500.00")
        p.get_by_label("Номер или основание").fill("Тест строки")
        amount.fill("3000")
        expect(button(payment,"Проверить распределение")).to_have_count(0)
        expect(payment.get_by_role("region",name="Распределение оплаты")).to_contain_text(re.compile(r"Останется по наряду 1\s*500,00"))
        post=button(payment,"Записать оплату")
        expect(post).to_be_enabled()
        assert state()==before
        p.screenshot(path=folder/"Dental-row-payment.png",animations="disabled")
        with p.expect_response(lambda r:"action=receipt-confirm" in r.url) as reply:
            post.click()
        assert reply.value.ok
        expect(amount).to_have_value("1500.00")
        assert state()==dict(before,balance=150000)
        leave()
        assert state("finish")==dict(before,issued=2,balance=600000)
        p.reload()
        expect(p.get_by_role("tab",name="В работе")).to_have_attribute("aria-selected","true")
        expect(p.get_by_text("Нарядов по этим условиям нет")).to_be_visible()
        p.get_by_role("tab",name="Нужно действие").click()
        menu.click()
        expect(p.get_by_role("menuitem",name="Оплата",exact=True)).to_be_visible()
        p.keyboard.press("Escape")
        select("Акты сдачи")
        expect(acts).to_be_focused()
        expect(button(acts,"Предпросмотр акта")).to_have_count(2)
        expect(acts).to_contain_text("Представитель Б")
        p.screenshot(path=folder/"Dental-row-acts.png",animations="disabled")
        leave()
        assert state("issue")==dict(before,documents=["act"],issued=2,balance=600000)
        select("Акты сдачи")
        expect(acts.get_by_role("link",name=re.compile("Акт №"))).to_have_count(1)
        summary=p.get_by_role("region",name="Выдача и документы")
        expect(summary).to_contain_text("Выдано 2 из 2")
        expect(summary).to_contain_text("Актов готово 1 из 2")
        acts.get_by_role("link",name=re.compile("Акт №")).click()
        back=p.get_by_role("link",name="Назад",exact=True)
        expect(back).to_have_attribute("href","#/journal/"+f["order"])
        back.click()
        button(summary,"Актов готово 1 из 2").click()
        expect(p.locator('[data-part="act"]')).to_be_focused()
        expect(button(acts,"Предпросмотр акта")).to_have_count(1)
        p.screenshot(path=folder/"Dental-row-issued.png",animations="disabled")
        leave()
        print("PASS canceled order blocked, issued act and separate preview for the other handoff",flush=True)
        select("Оплата")
        expect(amount).to_have_value("6000.00")
        leave()
        print("PASS acts for two handoffs, one payment after review, 4500 -> 1500 -> 6000, no duplicate",flush=True)
        state("revoke")
        p.goto(p.url.split("#")[0]+"#/journal/"+f["order"]+"?focus=payment")
        expect(p.locator('[data-part="status"]')).to_be_focused()
        expect(amount).to_have_count(0)
        expect(p.get_by_role("dialog")).not_to_contain_text("Долг")
        p.keyboard.press("Escape")
        p.get_by_role("tab",name="Все",exact=True).click()
        menu.click()
        expect(p.get_by_role("menuitem",name="Учесть оплату")).to_have_count(0)
        expect(p.get_by_role("menuitem",name="Акты сдачи")).to_be_visible()
        expect(p.get_by_role("menuitem",name="Оплата",exact=True)).to_have_count(0)
        p.keyboard.press("Escape")
        p.get_by_role("tab",name="Нужно действие").click()
        expect(p.get_by_role("region",name="Журнал нарядов")).not_to_contain_text("Долг")
        select("Оформить акт")
        missing=p.locator('[data-part="act"]')
        expect(missing).to_be_focused()
        expect(missing).to_contain_text("Представитель Б")
        expect(button(missing,"Предпросмотр акта")).to_be_in_viewport()
        p.keyboard.press("Escape")
        # Settle the debt separately. No document is silently issued by a payment.
        owner=visit("email","journal/"+f["order"]+"?focus=action")
        expect(owner.get_by_label("Сумма оплаты, ₽",exact=True)).to_have_value("6000.00")
        owner.get_by_label("Номер или основание").fill("Остаток по двум выдачам")
        with owner.expect_response(lambda r:"action=receipt-confirm" in r.url) as reply:
            button(owner,"Записать оплату").click()
        assert reply.value.ok
        assert state()==dict(before,documents=["act"],issued=2,balance=0)
        owner.keyboard.press("Escape")
        owner.get_by_role("tab",name="Нужно действие").click()
        button(owner,"Действия наряда № "+n).click()
        expect(owner.get_by_role("menuitem",name="Оформить акт",exact=True)).to_be_visible()
        owner.keyboard.press("Escape")
        expect(owner.get_by_role("link",name="Актов готово 1 из 2",exact=True)).to_be_visible()
        expect(owner.get_by_role("link",name="Состав и сумма наряда № "+n,exact=True)).to_contain_text("Оплачено")
        owner.screenshot(path=folder/"Dental-journal-paid-pending-act.png",animations="disabled")
        p.reload()
        menu.click()
        expect(p.get_by_role("menuitem",name="Оформить акт",exact=True)).to_be_visible()
        p.keyboard.press("Escape")
        assert state("issue")==dict(before,documents=["act","act"],issued=2,balance=0)
        for page in [owner,p]:
            page.reload()
            expect(page.get_by_role("tab",name="Нужно действие")).to_have_attribute("aria-selected","true")
            expect(page.get_by_text("Нарядов по этим условиям нет")).to_be_visible()
            page.get_by_role("tab",name="Все",exact=True).click()
            expect(page.get_by_role("link",name="Актов готово 2 из 2",exact=True)).to_be_visible()
        print("PASS payment kept second act actionable, no balance leak, acted on correct handoff, cleared both queues",flush=True)
        assert not errors,errors
        print("PASS withdrawn receipt access, stale link, actions by role, desktop and phone",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
