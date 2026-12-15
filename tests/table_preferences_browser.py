"""Shared column controls on synthetic --stock-search data."""
from isolated_browser_client import button, expect, session, launch


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("email","stock")
    try:
        table=p.locator("table.stock-register")
        sku=table.locator('tbody td[data-label="Артикул"]').filter(has_text="SYN-ZR")
        name=table.locator("thead th").filter(has_text="Материал")
        stock=table.locator("thead th").filter(has_text="На складе")
        rest=["В резерве","Заблокировано","Доступно","Минимум"]
        original=["Материал","Артикул","На складе",*rest]
        reordered=["На складе","Материал",*rest]
        def size(): return name.bounding_box()["width"]
        def geometry(expected):
            # CSS may move cells without changing the order of the DOM nodes.
            head,body=table.evaluate("""table=>{
                const cells=row=>Array.from(row.cells,cell=>{
                    const label=cell.dataset.label || (cell.querySelector('a.table-link')?'Материал':cell.textContent.trim())
                    const {x,width}=cell.getBoundingClientRect()
                    return {label,x,width}
                }).filter(c=>c.width>0).sort((a,b)=>a.x-b.x)
                return [cells(table.querySelector('thead tr')),Array.from(table.querySelectorAll('tbody tr'),cells)]
            }""")
            assert len(body)==3,body
            assert [c["label"] for c in head]==expected,head
            for row in body:
                assert [c["label"] for c in row]==expected,row
                for cell,heading in zip(row,head):
                    assert all(abs(cell[k]-heading[k])<1 for k in ("x","width")),(cell,heading)
            if expected==reordered:
                assert abs(size()-325)<1,size()
        def menu():
            button(p,"Столбцы").click()
            panel=p.get_by_role("dialog",name="Столбцы таблицы")
            expect(panel).to_be_visible()
            return panel
        expect(sku).to_be_visible()
        geometry(original)
        panel=menu()
        panel.get_by_role("checkbox",name="Артикул",exact=True).click()
        expect(sku).to_be_hidden()
        width=panel.get_by_label("Ширина · Материал",exact=True)
        width.fill("270")
        width.press("Enter")
        assert abs(size()-270)<1,size()
        p.screenshot(path=folder/"Dental-columns-options.png",animations="disabled")
        button(panel,"Готово").click()
        grip=p.get_by_role("separator",name="Ширина · Материал",exact=True)
        b=grip.bounding_box()
        x,y=b["x"]+b["width"]/2,b["y"]+b["height"]/2
        p.mouse.move(x,y)
        p.mouse.down()
        p.mouse.move(x+55,y,steps=6)
        p.mouse.up()
        assert abs(size()-325)<1,size()
        geometry(["Материал","На складе",*rest])
        source,target=name.bounding_box(),stock.bounding_box()
        p.mouse.move(source["x"]+source["width"]/2,source["y"]+source["height"]/2)
        p.mouse.down()
        p.mouse.move(target["x"]+target["width"]*0.7,target["y"]+target["height"]/2,steps=16)
        p.mouse.up()
        expect(sku).to_be_hidden()
        geometry(reordered)
        p.reload()
        expect(name).to_be_visible()
        expect(sku).to_be_hidden()
        geometry(reordered)
        button(p,"Столбцы").click()
        panel=p.get_by_role("dialog",name="Столбцы таблицы")
        expect(panel.get_by_label("Ширина · Материал",exact=True)).to_have_value("325")
        button(panel,"Готово").click()
        p.emulate_media(media="print")
        expect(sku).to_be_visible()
        geometry(original)
        p.emulate_media(media="screen")
        expect(sku).to_be_hidden()
        geometry(reordered)
        for w in (390,320,1280):
            p.set_viewport_size(dict(width=w,height=850))
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            panel=menu()
            if w==320:p.screenshot(path=folder/"Dental-columns-phone.png",animations="disabled")
            assert panel.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),w
            if w==1280:button(panel,"Сбросить").click()
            button(panel,"Готово").click()
        expect(sku).to_be_visible()
        geometry(original)
        assert not p.evaluate("Object.keys(localStorage).some(k=>k.startsWith('dental:columns:'))")
        assert not errors,errors
        print("PASS table preferences: hide, typed width, resize, reorder headers and rows, reload, print, mobile, reset",flush=True)
    except Exception:
        print("UI error",errors,p.locator("body").inner_text()[-700:],flush=True)
        p.screenshot(path=folder/"Dental-columns-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
