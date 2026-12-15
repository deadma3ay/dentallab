"""Screen audit on the disposable --office-supply and --row-actions fixtures."""
import json
import os
import re
from isolated_browser_client import session,launch,expect


MEASURE="""() => {
    const root=document.querySelector('[data-slot="sheet-content"][data-state="open"]') ||
        document.querySelector('main') || document.body
    const visible=el=>el.getClientRects().length&&el.getBoundingClientRect().width>0&&
        getComputedStyle(el).visibility!=='hidden'&&!el.closest('[hidden],.sr-only,[inert]')
    const content=[...root.querySelectorAll('*')].filter(e=>visible(e)&&
        [...e.childNodes].some(n=>n.nodeType===3&&n.textContent.trim())&&!e.closest('svg,script,style'))
    const controls=[...root.querySelectorAll('button,a[href],input:not([type=hidden]),textarea,select,summary')].filter(visible)
    const label=e=>(e.innerText||e.getAttribute('aria-label')||e.placeholder||e.tagName).trim().slice(0,42)
    const small=content.filter(e=>parseFloat(getComputedStyle(e).fontSize)<13)
    const hit=controls.filter(e=>e.getBoundingClientRect().height < (innerWidth<768?44:32))
    const minHeight=matchMedia('(max-width: 767px), (pointer: coarse)').matches?44:32
    const smallTargets=controls.filter(e=>e.getAttribute("aria-hidden")!=="true"&&
        !e.closest('.journal-compact,.print-document')&&
        (e.closest("label")||e).getBoundingClientRect().height<minHeight-0.1)
    const height=e=>Math.round(e.getBoundingClientRect().height)
    const nav=[...document.querySelectorAll('[data-slot="sidebar-content"] a[data-slot="sidebar-menu-button"] > span:last-child')].filter(visible)
    const cutOffNav=nav.filter(e=>e.scrollWidth>e.clientWidth+1||e.scrollHeight>e.clientHeight+1||
        e.getBoundingClientRect().bottom>e.parentElement.getBoundingClientRect().bottom+1)
    const records=controls.filter(e=>e.matches('a.table-link')&&!e.closest('.journal-compact,.print-document'))
    const shortLinks=records.filter(e=>height(e)<(matchMedia('(max-width: 767px), (pointer: coarse)').matches?44:32))
    const clippedTables=[...root.querySelectorAll('.tech-queue,.supply-lines,.office-orders,.journal-grid table,.price-list')]
        .filter(t=>visible(t)&&t.parentElement.scrollWidth>t.parentElement.clientWidth+1)
    const smallActions=controls.filter(e=>innerWidth<768&&e.matches(
        '.page-heading [data-size],.office-orders [data-size],.tech-queue [data-size],.toolbar [data-size],.registry-tools [data-size],.journal-commands [data-size],.supply-lines [data-size],.price-list [data-size],.filter-choices [data-slot="toggle-group-item"]')&&
        (e.getBoundingClientRect().height<43.9||e.getBoundingClientRect().width<43.9))
    const splitDates=[...root.querySelectorAll('.task-deadline')].filter(e=>{
        const range=document.createRange()
        range.selectNodeContents(e.firstChild)
        const boxes=[...range.getClientRects()]
        return boxes.length>1&&boxes.at(-1).top>boxes[0].top+4
    })
    return {heading:root.querySelector('h1,h2')?.innerText,width:innerWidth,overflow:document.documentElement.scrollWidth-innerWidth,
        nav:nav.map(label),cutOffNav:cutOffNav.map(label),shortLinks:shortLinks.map(e=>[label(e),height(e)]),
        shortestLink:records.length?Math.min(...records.map(height)):null,
        clipped:clippedTables.map(e=>e.className),smallActions:smallActions.map(e=>[label(e),e.getBoundingClientRect().width,height(e),e.dataset.slot]),splitDates:splitDates.length,
        height:document.documentElement.scrollHeight,words:root.innerText.trim().split(/\\s+/).length,
        controls:controls.length,belowSize:hit.length,smallExamples:hit.slice(0,8).map(e=>[label(e),height(e)]),
        smallTargets:smallTargets.map(label),
        under13:small.length,textExamples:small.slice(0,8).map(e=>[label(e),getComputedStyle(e).fontSize]),
        primary:[...root.querySelectorAll('[data-variant=default][data-slot=button]')].filter(visible).map(label).slice(0,8)}
}"""


def check_help(p,key,folder,label):
    examples={
        "orders":("кто делает наряд","orders","Исполнители","перенос"),
        "office":("что за кнопка запроса данных","orders","Отправить запрос","несуществующее"),
        "journal":("как выдать часть наряда","journal","переданные изделия","оплата труда"),
        "technician":("забыл включить таймер","production","Внести вручную","прайс"),
        "purchasing":("не хватает материала","purchases","Как рассчитано","привезли меньше"),
    }
    if key not in examples:
        return
    phrase,path,step,unavailable=examples[key]
    original=p.url
    p.get_by_role("button",name="Помощь",exact=True).click()
    panel=p.get_by_role("dialog",name="Где это теперь?")
    field=panel.get_by_role("searchbox")
    expect(field).to_be_focused()
    field.press("Enter")
    expect(panel).to_be_visible()
    field.fill(unavailable)
    expect(panel.get_by_role("link")).to_have_count(0)
    panel.get_by_role("button",name="Все действия").click()
    expect(field).to_be_focused()
    field.fill(phrase)
    first=panel.get_by_role("link").first
    expect(first).to_have_attribute("href","#/"+path)
    expect(first).to_contain_text(step)
    field.press("ArrowDown")
    expect(first).to_be_focused()
    assert panel.evaluate("e=>e.scrollWidth<=e.clientWidth+1")
    assert first.evaluate("el=>el.offsetHeight>=44")
    if key=="technician":
        p.screenshot(path=folder/f"{label}-help-320.png",animations="disabled")
    p.keyboard.press("Escape")
    expect(panel).to_be_hidden()
    assert p.url==original


def check_receipt(p,f,folder,label):
    writes=[]
    p.on("request",lambda req:writes.append(req.post_data_json) if "action=purchase-check" in req.url else None)
    go=p.get_by_role("button",name="Перейти к приёмке",exact=True)
    receipt=p.get_by_role("region",name="Проверка поставки")
    go.click()
    expect(receipt).to_be_focused()
    field=receipt.locator('input[name="actual-'+f["line"]+'"]')
    expect(field).to_be_in_viewport()
    confirmed=receipt.get_by_role("checkbox",name="Фактические количества проверены")
    submit=receipt.get_by_role("button",name="Подтвердить приёмку")
    def waybill(number):
        receipt.get_by_label("Номер накладной").fill(number)
        receipt.get_by_label("Дата накладной").fill(".".join(reversed(f["day"].split("-"))))
    waybill("УЧ-1")
    receipt.get_by_role("button",name="Ввести 3 г",exact=True).click()
    expect(field).to_have_value("3")
    expect(confirmed).not_to_be_checked()
    expect(submit).to_be_disabled()
    confirmed.click()
    field.fill("3,01")
    expect(receipt).to_contain_text("больше, чем осталось")
    expect(confirmed).not_to_be_checked()
    field.fill("2,5")
    expect(receipt).to_contain_text("не хватает 0,5 г")
    expect(submit).to_be_disabled()
    assert not writes
    receipt.screenshot(path=folder/f"{label}-partial-supply.png",animations="disabled")
    def save():
        confirmed.click()
        with p.expect_response(lambda r:"action=purchase-check" in r.url) as reply:
            submit.click()
        assert reply.value.ok
    save()
    expect(p.get_by_text("Письмо о недопоставке",exact=True)).to_be_visible()
    expect(p.locator("pre").filter(has_text="разница")).to_contain_text("0,5")
    go.click()
    waybill("УЧ-2")
    receipt.get_by_role("button",name="Ввести 0,5 г",exact=True).click()
    expect(field).to_have_value("0,5")
    expect(receipt).not_to_contain_text("Поступило не всё")
    expect(confirmed).not_to_be_checked()
    save()
    expect(p.get_by_text("Приёмка завершена",exact=True)).to_be_visible()
    expect(go).to_have_count(0)
    expect(receipt).to_have_count(0)
    assert [r["quantities"][f["line"]] for r in writes]==["2,5","0,5"]
    assert [r["expected"][f["line"]] for r in writes]==[3000,500]
    print("PASS receipt shortcut, reset, delivery 2.5/3, shortage letter, remainder 0.5 and closure",flush=True)


def interactions(p,key):
    if key=="technician":
        expect(p.get_by_role("checkbox",name="Старая бирка перенесённого наряда")).to_have_count(0)
        rows=p.locator(".tech-queue tbody tr")
        expect(rows.first).to_contain_text("Можно начать")
        expect(rows.first.get_by_role("button",name="Запустить таймер")).to_be_enabled()
        expect(rows.nth(1)).to_contain_text("Срочный")
        finish=p.get_by_role("button",name="Завершить операцию")
        expect(finish).to_have_count(0)
        manual=rows.first.get_by_role("button",name="Внести вручную")
        manual.press("Enter")
        expect(finish).to_be_visible()
        expect(rows.first.get_by_text("Фактический расход",exact=False).first).to_be_visible()
        rows.first.get_by_role("button",name="Скрыть ввод").click()
        expect(finish).to_have_count(0)
        expect(manual).to_have_attribute("aria-expanded","false")
    elif key=="purchasing":
        info=p.get_by_text("В расчёт вошли",exact=False).first
        expect(info).to_be_hidden()
        p.get_by_text("Как рассчитано",exact=True).first.press("Enter")
        expect(info).to_be_visible()
        expect(p.get_by_text("Придёт позже срока",exact=False).first).to_be_visible()
    elif key=="detail":
        trigger=p.get_by_role("combobox",name="Раздел наряда")
        trigger.click()
        p.get_by_role("option",name="Материалы",exact=True).click()
        expect(p.get_by_role("region",name="Резерв по заданиям")).to_be_visible()
        assert "tab=stock" in p.url
    elif key=="journal":
        row=p.locator(".journal-list li:visible").filter(has_text="К выдаче").first
        expect(row).to_contain_text("Сдано 1 из 2")
        expect(row).not_to_contain_text("Начислено")
        row.get_by_role("link",name="Состав и сумма",exact=False).click()
        calc=p.locator('[data-part="calculation"]')
        expect(calc).to_be_focused()
        expect(calc.get_by_text("Начислено",exact=True)).to_be_visible()
        calc.get_by_role("button",name="Показать изделия",exact=True).click()
        expect(p.locator('[data-part="amount"]')).to_be_focused()
    elif key=="delivery":
        card=p.get_by_role("region",name="Частичная выдача")
        expect(card).to_contain_text("Сдано 1 из 2")
        expect(card).to_contain_text("К выдаче · 1")
        expect(card).to_contain_text(re.compile(r"Текущий долг\s*4\s*500,00"))
        calc=card.locator('[data-part="calculation"]')
        expect(calc.get_by_text("Начислено",exact=True)).to_be_hidden()
        calc.locator("summary").click()
        expect(calc).to_contain_text(re.compile(r"Весь наряд\s*9\s*000,00"))
        expect(calc).to_contain_text(re.compile(r"Начислено\s*4\s*500,00"))
        calc.locator("summary").click()
        card.get_by_role("button",name="Перейти к выдаче").click()
        action=p.locator('[data-part="action"]')
        expect(action).to_be_focused()
        expect(action.get_by_label("Получатель",exact=True)).to_be_in_viewport()
        expect(action).to_contain_text(re.compile(r"Сумма выдачи\s*4\s*500,00"))
        expect(action.get_by_role("button",name="Сдать",exact=True)).to_be_disabled()
    elif key in ("prices","pricelist"):
        expect(p.get_by_role("heading",name="Прайс",exact=True)).to_be_visible()
        expect(p.locator('a[href^="#/catalog/"]')).to_have_count(0)
        pick=p.get_by_role("link",name="В наряд",exact=True)
        if key=="prices":
            expect(pick.first).to_be_visible()
            pick.first.click()
            expect(p.get_by_role("heading",name="Новый наряд",exact=True).first).to_be_visible()
            assert "#/journal/new?work=" in p.url
        else:
            expect(pick).to_have_count(0)
            expect(p.get_by_role("link",name="Новый наряд",exact=True)).to_have_attribute("href","#/orders/new")


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    journal="order" in f
    pages=([
        ("journal","administrator","journal"),("quick","administrator","journal/new?fresh=1"),
        ("delivery","email","journal/"+f["order"]),("billing","email","documents"),
        ("prices","administrator","catalog"),
    ] if journal else [
        ("orders","administrator","orders"),("office","email","orders?status=attention"),
        ("entry","administrator","orders/new"),("detail","email","orders/"+f["normal"]),
        ("technician","technician","production"),("lead","email","production"),
        ("purchasing","purchaser","purchases"),("supplies","email","stock"),
        ("material","email","stock/"+f["material"]),("buyer","email","purchases/"+f["po"]),
        ("pricelist","administrator","catalog"),("ownerprices","email","catalog"),
    ])
    label=os.getenv("DENTAL_REVIEW","audit")
    report={}
    issues=[]
    try:
        for key,role,path in pages:
            if key in ("prices","pricelist"):
                p=visit(role,"journal" if journal else "orders")
                p.get_by_role("button",name="Помощь",exact=True).click()
                panel=p.get_by_role("dialog",name="Где это теперь?")
                field=panel.get_by_role("searchbox")
                field.fill("прайс")
                expect(panel.get_by_role("link").first).to_have_attribute("href","#/catalog")
                field.press("Enter")
                expect(panel).to_be_hidden()
                expect(p.get_by_role("heading",name="Прайс",exact=True)).to_be_visible()
            else:
                p=visit(role,path)
            if path=="catalog":
                expect(p.locator(".price-list tbody tr").first).to_be_visible()
            p.locator("h1").first.wait_for(timeout=15000)
            p.locator('[aria-label="Загрузка"]').first.wait_for(state="hidden")
            if key=="delivery":
                expect(p.get_by_role("region",name="Частичная выдача")).to_be_visible()
            p.evaluate("document.fonts.ready")
            entry=p.locator('script[src*="assets/index-"]').get_attribute("src")
            if not report:
                print("UI",entry,flush=True)
            print("view",key,flush=True)
            for w,h in [(1440,940),(1280,760),(1024,820),(768,1024),(390,844),(320,740)]:
                p.set_viewport_size(dict(width=w,height=h))
                p.evaluate("()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))")
                # The shared buttons animate changes to size across breakpoints.
                p.evaluate("()=>Promise.allSettled(document.getAnimations().filter(a=>a instanceof CSSTransition).map(a=>a.finished))")
                result=p.evaluate(MEASURE)
                report.setdefault(key,[]).append(result)
                if w in (1440,390):
                    p.screenshot(path=folder/f"{label}-{key}-{w}.png",animations="disabled")
                if key=="purchasing" and w==1440:
                    assert "Контрагенты лаборатории" in result["nav"],result["nav"]
                if (result["overflow"]>1 or result["clipped"] or result["smallActions"] or result["splitDates"]
                        or result["cutOffNav"] or result["shortLinks"] or result["smallTargets"] or result["under13"]):
                    issues.append((key,w,result["cutOffNav"],result["shortLinks"],result["smallTargets"],result["under13"]))
            check_help(p,key,folder,label)
            interactions(p,key)
            if key=="buyer":
                check_receipt(p,f,folder,label)
            p.context.close()
        if journal:
            from isolated_browser_client import read_peer
            print(json.dumps({"simulation":"revoke"}),file=peer.stdin,flush=True)
            read_peer(peer)
            p=visit("administrator","journal/"+f["order"]+"?focus=amount")
            summary=p.get_by_role("region",name="Частичная выдача")
            expect(summary.get_by_text("Весь наряд",exact=True)).to_be_visible()
            for text in ("Текущий долг","Переплата","Долга нет","Начислено"):
                expect(summary.get_by_text(text,exact=True)).to_have_count(0)
            expect(p.get_by_label("Сумма оплаты, ₽",exact=True)).to_have_count(0)
            p.context.close()
            print("PASS partial pickup, exact quantities, safe focus, no balance after grant withdrawal",flush=True)
        assert not errors,errors
        assert not issues,issues
        print("PASS",len(pages),"views",len(pages)*6,"measurements",flush=True)
    finally:
        name="journal" if journal else "office"
        (folder/f"{label}-{name}.json").write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding="utf-8")
        browser.close()


if __name__=="__main__":
    launch(run)
