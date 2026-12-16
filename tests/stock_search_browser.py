"""UX-50, only against the disposable --stock-search peer."""
from datetime import datetime
import re
from urllib.parse import parse_qs, urlsplit
from zoneinfo import ZoneInfo


def fixture(f,include_foreign=False):
    from supply_roles import sign_in,invite
    from journal_shift import toggle,setup
    from production_lots import receive
    owner=sign_in(f["email"],f["password"])
    tech=sign_in(f["technician"],f["password"])
    store,_=invite(owner,"storekeeper",f["password"],"stock")
    buyer,_=invite(owner,"purchaser",f["password"],"stock")
    def add(name,sku,minimum,unit="г"):
        return owner.request("material",dict(name=name,sku=sku,unit=unit,minimum=minimum,target="20"))["id"]
    zr=add("Заготовка ZrO₂","SYN-ZR","6")
    receive(owner,zr,"A","8","120")
    receive(owner,zr,"B","2","125")
    def hold(mid):
        lot=next(l for l in owner.request("material",id=mid)["lots"] if l["label"]=="B")
        owner.request("stock-lot-quarantine",dict(material=mid,lot_id=lot["id"],quarantined=True,revision=0,reason="Проверка"))
    hold(zr)
    item=owner.request("catalog-item",dict(name="Коронка",sku="C-01",unit="шт.",price="4500"))["id"]
    owner.request("production-template",dict(id=item,steps=[dict(name="Фрезеровка",minutes=10,
        technician_id=tech.session()["id"],material_id=zr,quantity="3")]))
    scope=dict(clinic=f["clinic"],catalog_id=item,doctor_id=f["doctors"][0])
    quote=owner.request("journal-quote",**scope)
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner.request("journal-create",dict(scope,version=quote["version"],kind="single",teeth=["11"],
        branch=f["branch"],shade="A2",due_on=day,handover_mode="self",input_kinds=["digital"]))
    exp=add("Гипс","SYN-G","0")
    receive(owner,exp,"B","1","13","2020-01-01")
    hold(exp)
    owner.request("stock-expiry-policy",dict(material=exp,block_expired=True))
    other=add("Заготовка ПММА","ZZ-PMM","1","шт.")
    receive(owner,other,"M","1","20")
    owner.request("supplier",dict(name="Тестовая керамика",inn="7712345678",contact="Ильина"))
    owner.request("supplier",dict(name="Склад материалов"))
    for actor in [owner,buyer,store]:
        materials=actor.request("stock")
        assert len(materials)==3
        assert {m["sku"]:int(m["blocked_quantity"]) for m in materials}=={"SYN-ZR":2000,"SYN-G":1000,"ZZ-PMM":0}
        assert next(m for m in materials if m["id"]==zr)["reserved"]==3000
    store.request("suppliers",expect=403)
    tech.request("stock",expect=403)
    second=setup()
    foreign=sign_in(second["email"],second["password"])
    assert foreign.request("stock")==[]
    toggle(f["lab"],False)
    print("PASS isolated lab, roles, expiry/quarantine intersection and reserve",flush=True)
    users=dict(email=owner,store=store,buyer=buyer)
    if include_foreign: users["foreign"]=foreign
    return users,dict(zr=zr)


def run(pw,peer,folder):
    from isolated_browser_client import session,expect,button
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("email","stock")
        def table():
            return p.get_by_role("table",name="Материалы на складе")
        def tab(label):return p.get_by_role("tab",name=label,exact=True)
        def search():return p.get_by_role("searchbox",name="Найти материал")
        def rows():return table().locator("tbody tr")
        def switch():return p.get_by_role("navigation",name="Разделы склада")
        def segment(label):return switch().get_by_role("link",name=label,exact=True)
        def selected(label):
            expect(switch().locator('[aria-current="page"]')).to_have_text(label)
            expect(p.locator(".page-heading").get_by_role("navigation",name="Разделы склада")).to_be_visible()
            assert switch().evaluate("e=>e.scrollWidth<=e.clientWidth+1")
        selected("Склад")
        expect(switch().get_by_role("link")).to_have_text(["Склад","Поставщики","Закупки"])
        expect(p.locator(".page-heading").get_by_role("button",name="Добавить материал")).to_have_count(0)
        expect(rows()).to_have_count(3)
        # visit() already navigated, so use completed responses for the initial preload.
        p.wait_for_function("""()=>{
            const loaded=new Set()
            for (const entry of performance.getEntriesByType('resource')) {
                if (entry.initiatorType!=='fetch'||entry.responseStatus!==200) continue
                const url=new URL(entry.name)
                if (url.pathname!=='/api.php') continue
                const action=url.searchParams.get('action')
                if (action!=='purchase-workspace'||url.searchParams.get('view')==='register') loaded.add(action)
            }
            return ['stock','suppliers','purchase-workspace'].every(action=>loaded.has(action))
        }""")
        expect(p.get_by_role("button",name=re.compile("Рабочее место"))).to_have_count(0)
        button(p,"Управление").click()
        expect(p.get_by_role("menuitem",name="Настройки",exact=True)).to_be_visible()
        p.keyboard.press("Escape")
        r=rows().filter(has_text="SYN-ZR")
        expect(r).to_contain_text("Карантин")
        assert [x.split()[0] for x in r.locator("td").all_inner_texts()[2:7]]==["10","3","2","5","6"]
        expect(r.locator('td[data-label="Статус"]')).to_have_text("Дефицит")
        expect(r.locator('td[data-label="Доступно"]')).to_have_text("5 г")
        assert r.locator("td[data-label=Запас] progress").evaluate("e=>e.value") == 0.25
        assert r.evaluate("e=>getComputedStyle(e).backgroundColor")=="rgb(255, 243, 243)"
        for width in [1920,1440,1280,1024,768,390,320]:
            p.set_viewport_size(dict(width=width,height=870))
            p.evaluate("()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))")
            if width in (1920,390,320,1280,1024):
                p.screenshot(path=folder/f"Dental-stock-search-{width}.png",animations="disabled")
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            selected("Склад")
            assert table().evaluate("e=>e.parentElement.scrollWidth<=e.parentElement.clientWidth+1"),width
            if width>=1280:
                assert abs(button(p,"Корзина").bounding_box()["y"]-button(p,"Добавить материал").bounding_box()["y"])<1,width
                assert rows().filter(has_text="ZZ-PMM").evaluate("e=>e.offsetHeight<=50"),width
        expect(button(p,"Столбцы")).to_be_visible()
        expect(p.locator(".registry-tools").get_by_role("button",name="Добавить материал")).to_be_visible()
        for width in (320,390,1440):
            p.set_viewport_size(dict(width=width,height=810))
            button(p,"Фильтры").click()
            menu=p.get_by_role("dialog",name="Фильтры")
            expect(menu).to_be_in_viewport()
            expect(menu.locator(".filter-buttons").get_by_role("button").last).to_be_in_viewport()
            assert menu.evaluate("e=>e.scrollWidth<=e.clientWidth+1&&getComputedStyle(e).backgroundColor==='rgb(255, 255, 255)'")
            if width==1440:
                assert menu.bounding_box()["height"]<500
                assert abs(menu.bounding_box()["y"]-button(p,"Фильтры").bounding_box()["y"]-button(p,"Фильтры").bounding_box()["height"])<14
            p.screenshot(path=folder/f"Dental-stock-filter-{width}.png",animations="disabled")
            p.keyboard.press("Escape")
            expect(menu).to_be_hidden()
        previous=p.locator('.stock-tools [data-slot="input-group"]').bounding_box()
        for label in ("Фильтры","Столбцы","Корзина","Внести остатки","Добавить материал"):
            current=button(p,label).bounding_box()
            assert 0<current["x"]-previous["x"]-previous["width"]<=12 and abs(current["y"]-previous["y"])<1 and current["height"]==previous["height"],(label,previous,current)
            previous=current
        p.locator(".stock-tools").screenshot(path=folder/"Dental-stock-tools.png")
        button(p,"Добавить материал").click()
        expect(p.get_by_role("dialog",name="Новый материал")).to_be_visible()
        p.keyboard.press("Escape")
        expect(p.get_by_role("dialog")).to_have_count(0)
        search().fill("заготовка")
        expect(rows()).to_have_count(2)
        expect(tab("Дефицит")).to_have_count(0)
        def apply_stock(label):
            button(p,"Фильтры").click()
            menu=p.get_by_role("dialog",name="Фильтры")
            expect(menu).to_have_attribute("data-slot","popover-content")
            menu.get_by_text(label,exact=True).click()
            expect(menu.get_by_role("button",name=re.compile("Показать"))).to_be_in_viewport()
            menu.get_by_role("button",name=re.compile("Показать")).click()
        apply_stock("Дефицит")
        expect(rows()).to_have_count(1)
        search().fill("sYnzr")
        expect(r).to_be_visible()
        search().fill("zro2")
        expect(r).to_be_visible()
        button(p,"Фильтры").click()
        sheet=p.get_by_role("dialog")
        sheet.get_by_text("Карантин",exact=True).click()
        sheet.get_by_text("шт.",exact=True).click()
        expect(button(sheet,"Показать · 0")).to_be_visible()
        sheet.get_by_text("г",exact=True).click()
        button(sheet,"Показать · 1").click()
        heading=p.locator(".page-heading").element_handle()
        nav=switch().element_handle()
        history_length=p.evaluate("history.length")
        repeated=[]
        def watch_register(request):
            url=urlsplit(request.url)
            if request.method!="GET" or url.path!="/api.php": return
            query=parse_qs(url.query)
            action=query.get("action",[""])[0]
            if action in ("stock","suppliers") or (action=="purchase-workspace" and query.get("view")==["register"]):
                repeated.append(url.query)
        p.on("request",watch_register)
        timings=[]
        def change_register(label):
            link=segment(label)
            target=link.evaluate("e=>e.href")
            # Start on the browser's own click event, excluding Playwright actionability checks.
            link.evaluate("""e=>e.addEventListener('click',()=>{
                window.switchTime=null
                const started=performance.now()
                requestAnimationFrame(function measure(){
                    if (!e.hasAttribute('aria-current') && performance.now()-started<2000) return requestAnimationFrame(measure)
                    window.switchTime={ms:Math.round(performance.now()-started),
                        ready:!!document.querySelector('.stock-register,.supplier-register,[aria-label="Закупочные листы"]') &&
                            !document.querySelector('.workspace-content [aria-label="Загрузка"]')}
                })
            },{once:true})""")
            link.click()
            selected(label)
            assert p.url==target and p.evaluate("history.length")==history_length,(label,p.url,target)
            assert p.locator(".page-heading").evaluate("(e,old)=>e===old",heading),label
            assert switch().evaluate("(e,old)=>e===old",nav),label
            timing=p.wait_for_function("()=>window.switchTime").json_value()
            assert timing["ready"],(label,timing)
            timings.append(timing["ms"])
        change_register("Поставщики")
        term=p.get_by_role("searchbox",name="Найти поставщика")
        term.fill("Ильина")
        change_register("Закупки")
        expect(p.get_by_role("region",name="Закупочные листы")).to_be_visible()
        change_register("Склад")
        expect(search()).to_have_value("zro2")
        expect(rows()).to_have_count(1)
        expect(p.locator(".registry-results")).to_contain_text("Карантин")
        change_register("Поставщики")
        expect(term).to_have_value("Ильина")
        change_register("Склад")
        expect(rows()).to_have_count(1)
        p.remove_listener("request",watch_register)
        assert not repeated,repeated
        print("PASS preloaded tabs, stable heading and history, no new requests, click to frame (ms)",timings,flush=True)
        print("PASS stock switch, preserved searches and filters, toolbar alignment",flush=True)
        r.locator('[data-label="Доступно"]').click()
        expect(tab("Партии")).to_be_visible()
        expect(p.locator(".lot-actions [data-register-columns] button")).to_be_visible()
        expect(p.locator(".lot-actions .register-create")).to_have_text("Зарегистрировать приход")
        button(p,"Зарегистрировать приход").click()
        expect(p.get_by_role("dialog",name="Приход материала")).to_be_visible()
        p.keyboard.press("Escape")
        back=p.get_by_role("link",name="Назад",exact=True)
        expect(back).to_have_count(1)
        expect(back).to_have_attribute("data-variant","outline")
        for width in (1440,1024,390,320):
            p.set_viewport_size(dict(width=width,height=910))
            button(p,"Бирки").evaluate("e=>Promise.allSettled(e.parentElement.getAnimations({subtree:true}).map(a=>a.finished))")
            left=button(p,"Бирки").bounding_box()
            right=button(p,"Блокировать просроченные партии").bounding_box()
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            if width>=1024:
                assert 0<right["x"]-left["width"]-left["x"]<=10 and abs(right["height"]-left["height"])<1,(width,left,right)
            assert back.bounding_box()["y"]+back.bounding_box()["height"]<=p.locator("h1").bounding_box()["y"]+1
            if width!=1024:p.screenshot(path=folder/f"Dental-stock-lots-{width}.png",animations="disabled")
        tab("Движения").click()
        expect(p.get_by_role("table",name="Журнал движений")).to_be_visible()
        tab("Поставщики").click()
        expect(p.get_by_label("Артикул поставщика")).to_be_visible()
        back.click()
        expect(search()).to_have_value("zro2")
        expect(p.locator(".registry-results")).to_contain_text("Дефицит")
        expect(rows()).to_have_count(1)
        p.reload()
        expect(search()).to_have_value("zro2")
        search().fill("пусто")
        expect(p.get_by_text("Материалы не найдены")).to_be_visible()
        button(p,"Сбросить фильтры").click()
        expect(rows()).to_have_count(3)
        for label,sku in [("Нет доступных","SYN-G"),("В резерве","SYN-ZR")]:
            apply_stock(label)
            expect(rows()).to_have_count(1)
            expect(rows()).to_contain_text(sku)
        for role in ["store","buyer"]:
            p.context.close()
            p=visit(role,"stock")
            selected("Склад")
            expect(segment("Поставщики")).to_have_count(int(role=="buyer"))
            segment("Закупки").click()
            selected("Закупки")
            expect(segment("Поставщики")).to_have_count(int(role=="buyer"))
            segment("Склад").click()
            search().fill("zr")
            expect(rows()).to_have_count(1)
            expect(button(p,"Добавить материал")).to_have_count(int(role=="store"))
        p.goto(p.url.split("#")[0]+"#/suppliers")
        term=p.get_by_role("searchbox",name="Найти поставщика")
        headings=p.locator("table.supplier-register thead th")
        labels=["Поставщик","Контакт","ИНН","Автоотправка"]
        expect(headings).to_have_text(labels)
        for width in (1440,390,320):
            p.set_viewport_size(dict(width=width,height=820))
            expect(button(p,"Столбцы")).to_be_visible()
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            p.screenshot(path=folder/f"Dental-suppliers-{width}.png",animations="disabled")
        p.set_viewport_size(dict(width=1440,height=900))
        term.fill("Склад материалов")
        expect(p.get_by_role("link",name="Тестовая керамика")).to_have_count(0)
        expect(headings).to_have_text(labels)
        term.fill("7712 345 678")
        expect(p.get_by_role("link",name="Тестовая керамика")).to_be_visible()
        expect(p.get_by_role("link",name="Склад материалов")).to_have_count(0)
        term.fill("Ильина")
        p.locator("table.supplier-register tbody tr").filter(has_text="Тестовая керамика").locator('[data-label="Контакт"]').click()
        p.get_by_role("link",name="Назад",exact=True).click()
        expect(term).to_have_value("Ильина")
        assert not errors and not saved,(errors,saved)
        print("PASS UX-50 stock roles, supplier INN, 10-3-2=5, 7 widths, back/reset, lot actions",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
