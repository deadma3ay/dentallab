"""Embedded register, one visit per isolated peer: --office-debt or --row-actions."""
import json
import re
from urllib.parse import quote

from isolated_browser_client import button, expect, launch, read_peer, session


def register(page):
    panel=page.get_by_role("region",name="Реестр документов",exact=True)
    table=panel.get_by_role("table",name="Выпущенные документы",exact=True)
    expect(table).to_be_visible()
    return panel,table


def filters(page,panel):
    button(panel,"Фильтры").click()
    sheet=page.get_by_role("dialog",name="Фильтры",exact=True)
    expect(sheet.locator('[aria-label="Тип документа"]')).to_be_visible()
    expect(sheet.locator('[aria-label="Дата создания"]')).to_be_visible()
    return sheet


def grouped(page,f,folder):
    # b belongs to a's invoice. The unrelated single order has the same total and clinic.
    path="#/orders/"+f["b"]+"?tab=docs"
    panel,table=register(page)
    rows=table.locator("tbody tr")
    tabs=panel.get_by_role("tablist",name="Тип документа")
    search=panel.get_by_role("searchbox",name="Найти документ",exact=True)
    expect(search).to_be_visible()
    expect(tabs.get_by_role("tab")).to_have_text(["Все","Счета","Акты","Детализация","Заказ-наряды"])
    expect(table.locator("thead th")).to_have_text(["Документ","Контрагент","Дата создания","Сумма","Остаток","Действия"])
    expect(rows).to_have_count(3)

    def row(kind):
        return rows.filter(has=page.get_by_role("button",name=re.compile("^"+kind+" № ")))

    invoice=row("Счёт")
    title=invoice.get_by_role("button",name=re.compile("^Счёт № "))
    expect(title).to_be_visible()
    name=title.inner_text()
    actions=button(invoice,"Действия: "+name)
    expect(invoice.locator("td").nth(1)).to_contain_text("Белая линия")
    expect(invoice.get_by_text("Не оплачен",exact=True)).to_be_visible()
    # The register shows the invoice balance, not b's individual share (5,000).
    expect(invoice.locator("td").nth(3)).to_have_text("9 000,00 ₽")
    expect(invoice.locator("td").nth(4)).to_have_text("9 000,00 ₽")
    for kind in ("Акт","Детализация"):
        expect(row(kind).locator("td").nth(4)).to_have_text("—")
    expect(invoice.locator("td").last.get_by_role("button")).to_have_count(1)
    expect(invoice.get_by_role("link")).to_have_count(0)
    actions.click()
    menu=page.get_by_role("menu")
    expect(menu.get_by_role("menuitem",name="Предпросмотр",exact=True)).to_be_visible()
    pdf="/api.php?action=pdf&id="+f["bill"]
    expect(menu.get_by_role("menuitem",name="Скачать PDF",exact=True)).to_have_attribute("href",pdf)
    expect(menu.get_by_role("menuitem",name="Открыть документ",exact=True)).to_have_attribute(
        "href","#/documents/"+f["bill"]+"?from="+quote(path,safe=""))
    page.keyboard.press("Escape")
    expect(menu).to_be_hidden()

    title.click()
    dialog=page.get_by_role("dialog",name=name,exact=True)
    expect(dialog.get_by_role("link",name="Скачать PDF",exact=True)).to_have_attribute("href",pdf)
    expect(dialog.get_by_text("Не оплачен",exact=True)).to_be_visible()
    expect(dialog.locator('a[href="#/orders/'+f["a"]+'"]')).to_be_visible()
    expect(dialog.locator('a[href="#/orders/'+f["b"]+'"]')).to_have_count(0)
    expect(dialog.locator(".doc-kind-icon[data-kind=act]")).to_be_visible()
    expect(dialog.locator(".doc-kind-icon[data-kind=detail]")).to_be_visible()
    positions=dialog.get_by_role("table",name="Позиции документа")
    expect(positions).to_be_visible()
    for width in (1440,390,320,1440):
        page.set_viewport_size(dict(width=width,height=950))
        page.evaluate("()=>document.fonts.ready")
        buttons=dialog.locator('[data-slot=dialog-footer] > :is(button,a)')
        sizes=buttons.evaluate_all("bs=>bs.map(b=>[b.offsetWidth,b.offsetHeight])")
        assert len(sizes)==3 and len({h for w,h in sizes})==1 and sizes[-1][0]==sizes[-1][1],(width,sizes)
        assert dialog.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),width
        page.wait_for_function("""()=>{const t=document.querySelector('table.preview-lines')
            return t.parentElement.scrollWidth<=t.parentElement.clientWidth+1}""",timeout=3500)
        if width==320:
            assert positions.locator("tbody td").nth(2).evaluate("e=>getComputedStyle(e,'::before').content") in ("none","normal")
        print("PASS document buttons",width,sizes,flush=True)
        if width==390: page.screenshot(path=folder/"Dental-positions-mobile.png",animations="disabled")
    expect(dialog.locator('a[href="#/orders/'+f["single"]+'"]')).to_have_count(0)
    expect(dialog.locator('a[href*="'+f["doc"]+'"]')).to_have_count(0)
    page.screenshot(path=folder/"Dental-order-documents-preview.png",animations="disabled")
    page.keyboard.press("Escape")
    expect(dialog).to_be_hidden()

    for tab,kind in (("Счета","Счёт"),("Акты","Акт"),("Детализация","Детализация")):
        tabs.get_by_role("tab",name=tab,exact=True).click()
        expect(rows).to_have_count(1)
        expect(row(kind)).to_be_visible()
    tabs.get_by_role("tab",name="Заказ-наряды",exact=True).click()
    expect(panel.get_by_text("Документы не найдены",exact=True)).to_be_visible()
    tabs.get_by_role("tab",name="Все",exact=True).click()
    expect(rows).to_have_count(3)

    search.fill("Отдельная работа")
    expect(panel.get_by_text("Найдено: 0 из 3",exact=True)).to_be_visible()
    expect(rows).to_have_count(0)
    search.fill("Вторая работа")
    expect(panel.get_by_text("Найдено: 3 из 3",exact=True)).to_be_visible()
    expect(rows).to_have_count(3)
    button(panel,"Сбросить фильтры").click()
    expect(search).to_have_value("")
    expect(button(panel,"Сбросить фильтры")).to_be_hidden()

    sheet=filters(page,panel)
    sheet.get_by_text("Этот год",exact=True).click()
    sheet.locator('[aria-label="Статус счёта"]').get_by_text("Не оплачен",exact=True).click()
    button(sheet,"Показать · 1").click()
    expect(panel.get_by_text("Найдено: 1 из 3",exact=True)).to_be_visible()
    expect(rows).to_have_count(1)
    expect(title).to_have_text(name)
    sheet=filters(page,panel)
    button(sheet,"Сбросить").click()
    button(sheet,"Показать · 3").click()
    expect(rows).to_have_count(3)
    expect(button(panel,"Сбросить фильтры")).to_be_hidden()
    assert page.url.endswith(path),page.url

    for width,height in ((1440,950),(390,844)):
        page.set_viewport_size(dict(width=width,height=height))
        page.evaluate("()=>document.fonts.ready")
        expect(title).to_be_visible()
        expect(actions).to_be_visible()
        expect(invoice.locator("td").nth(4)).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),width
        assert table.evaluate("el=>el.parentElement.scrollWidth<=el.parentElement.clientWidth+1"),width
        panel.screenshot(path=folder/f"Dental-order-documents-{width}.png",animations="disabled")


def restricted(page,folder):
    panel,table=register(page)
    expect(table.locator("thead th")).to_have_text(["Документ","Контрагент","Дата создания","Сумма","Действия"])
    expect(table.get_by_role("button",name=re.compile("^Акт № "))).to_be_visible()
    expect(table.locator('td[data-label="Остаток"]')).to_have_count(0)
    panel.screenshot(path=folder/"Dental-order-documents-restricted.png",animations="disabled")
    sheet=filters(page,panel)
    expect(sheet.locator('[aria-label="Статус счёта"]')).to_have_count(0)
    expect(sheet.get_by_text("Не оплачен",exact=True)).to_have_count(0)


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        if "bill" in f:
            grouped(visit("email","orders/"+f["b"]+"?tab=docs"),f,folder)
            profile="--office-debt, grouped invoice, balance, search, filters, preview, 1440/390"
        else:
            # --row-actions already supports a handoff act and withdrawal of receipt access.
            assert {"order","handoff","last"}<=f.keys(),f.keys()
            for step in ("issue","revoke"):
                print(json.dumps({"simulation":step}),file=peer.stdin,flush=True)
                state=read_peer(peer)
                assert "act" in state["documents"],state
            restricted(visit("administrator","orders/"+f["order"]+"?tab=docs"),folder)
            profile="--row-actions, handoff act without receipt access or payment filters"
        assert not errors and not saved,(errors,saved)
        print("PASS order register: "+profile,flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
