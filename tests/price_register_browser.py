"""Price register on the disposable --price-register peer only."""
import re


TITLE="Пробная работа"
PRICE="3210.50"


def fixture(f):
    from journal_shift import toggle
    from supply_roles import sign_in

    toggle(f["lab"],False)
    users={role:sign_in(f[role],f["password"]) for role in ("email","administrator")}
    owner,admin=users["email"],users["administrator"]
    shapes=("single","bridge","model","kit","repair","ask")
    items={}
    for n in range(1,35):
        body=dict(name=f"{TITLE} {n:02}",sku=f"REG-{n:02}",unit="шт.",
                  price=PRICE if n==1 else "3210.49" if n==2 else str(5000+n),
                  material="Керамика" if n<=2 else "Архивный сплав" if n==34 else "Диоксид циркония",
                  journal_kind=shapes[(n-1)%len(shapes)])
        items[n]=owner.request("catalog-item",body)["id"]
    owner.request("production-template",dict(id=items[1],steps=[dict(name="Обжиг",minutes=15)]))
    owner.request("catalog-active",dict(id=items[34],active=False))

    def register(actor=owner,**filters):
        return actor.request("catalog",register="1",**filters)
    def ids(result):
        return {row["id"] for row in result["rows"]}

    # setup() also created one active item with a template, outside this search.
    all_items=register()
    assert all_items["count"]==all_items["total"]==35
    assert "шт." in all_items["units"]
    assert {"Керамика","Диоксид циркония","Архивный сплав"}<=set(all_items["materials"])
    first=register(q=TITLE,availability="all",plan="all")
    last=register(q=TITLE,page=2)
    assert first["count"]==last["count"]==34 and first["total"]==35
    assert len(first["rows"])==30 and len(last["rows"])==4
    assert ids(first).isdisjoint(ids(last)) and (ids(first)|ids(last))==set(items.values())
    assert register(q=TITLE,availability="active")["count"]==33
    assert ids(register(availability="archive"))=={items[34]}
    assert ids(register(q="reg-02"))=={items[2]}
    assert ids(register(q="керамика"))=={items[1],items[2]}
    assert ids(register(q=TITLE,material="Керамика",unit="шт.",plan="manual"))=={items[2]}
    auto=register(q=TITLE,material="Керамика",unit="шт.",plan="auto",shape="single",
                  min_price=PRICE,max_price=PRICE)
    assert ids(auto)=={items[1]} and auto["rows"][0]["price"]==321050
    assert register(q=TITLE,plan="manual",min_price=PRICE,max_price=PRICE)["count"]==0
    assert ids(register(q=TITLE,max_price="3210.49"))=={items[2]}
    for i,shape in enumerate(shapes):
        expected={key for n,key in items.items() if (n-1)%len(shapes)==i}
        assert ids(register(q=TITLE,shape=shape))==expected,shape
    allowed=register(admin)
    assert allowed["total"]==allowed["count"]==34
    assert "Архивный сплав" not in allowed["materials"]
    assert register(admin,q="REG-34",availability="all")["count"]==0
    admin.request("catalog",register="1",availability="archive",expect=403)
    print("PASS price register: roles, archive, paging, shapes, plan, exact material and kopeck boundaries",flush=True)
    return users,dict(total=all_items["total"])


def run(pw,peer,folder):
    from isolated_browser_client import button,expect,session
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("email","catalog")
        search=p.get_by_role("searchbox",name="Поиск в каталоге",exact=True)
        table=p.locator("table").filter(has_text="Артикул")
        rows=table.locator("tbody tr")
        columns=p.get_by_role("dialog",name="Столбцы таблицы")
        def tab(label):
            return p.get_by_role("tab",name=label,exact=True)
        def show(label):
            tab(label).click()
            expect(tab(label)).to_have_attribute("aria-selected","true")
        def capture(width):
            p.set_viewport_size(dict(width=width,height=890))
            p.evaluate("()=>document.fonts.ready")
            expect(search).to_be_visible()
            expect(table).to_be_visible()
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),width
            assert table.evaluate("t=>t.parentElement.scrollWidth<=t.parentElement.clientWidth+1"),width
            p.screenshot(path=folder/f"Dental-price-register-{width}.png",animations="disabled")
            button(p,"Столбцы").click()
            expect(columns).to_be_visible()
            assert columns.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),width
            for title in ("Работа","Артикул","Материал","Ед.","План","Цена"):
                expect(columns.get_by_role("checkbox",name=title,exact=True)).to_be_checked()
            p.screenshot(path=folder/f"Dental-price-columns-{width}.png",animations="disabled")
            button(columns,"Готово").click()
            expect(columns).to_have_count(0)
        expect(tab("Все")).to_have_attribute("aria-selected","true")
        expect(rows).to_have_count(30)
        search.fill("reg-02")
        expect(rows).to_have_count(1)
        expect(rows).to_contain_text(TITLE+" 02")
        search.fill("керамика")
        expect(rows).to_have_count(2)
        expect(rows.filter(has_text="REG-01")).to_be_visible()
        expect(rows.filter(has_text="REG-02")).to_be_visible()
        for width in (320,390,1366):
            capture(width)

        button(p,"Столбцы").click()
        ceramic=rows.filter(has_text="REG-01").get_by_text("Керамика",exact=True)
        expect(ceramic).to_be_visible()
        columns.get_by_role("checkbox",name="Материал",exact=True).click()
        material=table.locator("thead th").filter(has_text="Материал")
        expect(material).to_be_hidden()
        expect(ceramic).to_be_hidden()
        width=columns.get_by_label("Ширина · Работа",exact=True)
        width.fill("270")
        width.press("Enter")
        button(columns,"Готово").click()
        work=table.locator("thead th").filter(has_text="Работа")
        assert abs(work.bounding_box()["width"]-270)<1
        button(p,"Столбцы").click()
        button(columns,"Сбросить").click()
        button(columns,"Готово").click()
        expect(material).to_be_visible()
        expect(ceramic).to_be_visible()

        search.fill(TITLE)
        expect(rows).to_have_count(30)
        button(p,"Следующая страница").click()
        expect(rows).to_have_count(4)
        expect(button(p,"Следующая страница")).to_be_disabled()
        expect(search).to_have_value(TITLE)
        button(p,"Предыдущая страница").click()
        expect(rows).to_have_count(30)
        expect(button(p,"Предыдущая страница")).to_be_disabled()

        button(p,"Фильтры").click()
        sheet=p.get_by_role("dialog",name="Фильтры",exact=True)
        plan=sheet.get_by_role("group",name="План производства",exact=True)
        plan.get_by_text("Вручную",exact=True).click()
        expect(button(sheet,"Показать · 33")).to_be_visible()
        sheet.get_by_label("Цена от, ₽",exact=True).fill(PRICE)
        sheet.get_by_label("Цена до, ₽",exact=True).fill(PRICE)
        expect(button(sheet,"Показать · 0")).to_be_visible()
        plan.get_by_text("Автоматически",exact=True).click()
        expect(button(sheet,"Показать · 1")).to_be_enabled()
        p.screenshot(path=folder/"Dental-price-register-filters.png",animations="disabled")
        button(sheet,"Показать · 1").click()
        expect(rows).to_have_count(1)
        expect(rows).to_contain_text("REG-01")
        expect(rows).to_contain_text(re.compile(r"3\s*210,50"))
        button(p,"Сбросить фильтры").click()
        expect(search).to_have_value("")
        expect(rows).to_have_count(30)
        show("Архив")
        expect(rows).to_have_count(1)
        expect(rows).to_contain_text("REG-34")
        show("Действующие")
        expect(rows).to_have_count(30)
        button(p,"Следующая страница").click()
        expect(rows).to_have_count(f["total"]-1-30)
        expect(rows.filter(has_text="REG-34")).to_have_count(0)
        show("Все")
        expect(rows).to_have_count(30)
        expect(button(p,"Предыдущая страница")).to_be_disabled()
        button(p,"Следующая страница").click()
        expect(rows).to_have_count(f["total"]-30)
        expect(rows.filter(has_text="REG-34")).to_be_visible()
        assert not errors and not saved,(errors,saved)
        print("PASS price register: one owner visit, search, columns, live counts, reset, tabs and 320/390/1366",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
