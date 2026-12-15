"""Reorder sortable office headings on --order-lookup without changing the order data."""
from isolated_browser_client import button, expect, session, launch


def run(pw,peer,folder):
    _,visit,_,errors,browser=session(pw,peer)
    p=visit("administrator","orders")
    try:
        p.set_viewport_size(dict(width=1536,height=930))
        table=p.locator("table.office-orders")
        labels=table.locator("thead th")
        def heading(label):return labels.filter(has_text=label)
        due=heading("Срок")
        sort=button(due,"Срок")
        clinic=heading("Клиника")
        expect(clinic).to_be_visible()
        expect(heading("Работа")).to_be_visible()
        expect(due).to_have_attribute("draggable","true")
        def names():return [s.strip() for s in labels.all_text_contents()]
        def aligned():
            assert table.evaluate("""table=>{
              const source=row=>Array.from(row.cells,cell=>cell.dataset.columnSource).join()
              return Array.from(table.tBodies[0].rows).every(row=>source(row)===source(table.tHead.rows[0]))
            }""")
        before=names()
        original_sort=due.get_attribute("aria-sort")
        changed=before.copy()
        changed.remove("Срок")
        changed.insert(changed.index("Клиника"),"Срок")
        def drag(source,target,cancel=False):
            a,b=source.bounding_box(),target.bounding_box()
            p.mouse.move(a["x"]+a["width"]/2,a["y"]+a["height"]/2)
            p.mouse.down()
            p.mouse.move(b["x"]+b["width"]*.22,b["y"]+b["height"]/2,steps=14)
            expect(target).to_have_attribute("data-column-drop","before")
            if cancel:p.keyboard.press("Escape")
            p.mouse.up()
            expect(table.locator("[data-column-drop],[data-column-dragging]")).to_have_count(0)
        drag(sort,clinic,cancel=True)
        assert before==names()
        drag(sort,clinic)
        expect(labels).to_have_text(changed)
        assert due.get_attribute("aria-sort")==original_sort
        aligned()
        sort.click()
        if original_sort:expect(due).not_to_have_attribute("aria-sort",original_sort)
        else:expect(due).to_have_attribute("aria-sort","ascending")
        expect(labels).to_have_text(changed)
        aligned()
        p.reload()
        expect(labels).to_have_text(changed)
        aligned()
        clinic.focus()
        p.keyboard.press("Alt+ArrowLeft")
        moved=changed.copy()
        i=moved.index("Клиника")
        moved[i-1],moved[i]=moved[i],moved[i-1]
        expect(labels).to_have_text(moved)
        aligned()
        p.screenshot(path=folder/"Dental-reordered-orders.png",animations="disabled")
        p.set_viewport_size(dict(width=390,height=844))
        expect(table.locator("thead")).to_be_hidden()
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        p.set_viewport_size(dict(width=1536,height=930))
        expect(labels).to_have_text(moved)
        aligned()
        button(p,"Столбцы").click()
        panel=p.get_by_role("dialog",name="Столбцы таблицы")
        button(panel,"Сбросить").click()
        button(panel,"Готово").click()
        expect(labels).to_have_text(before)
        aligned()
        assert not errors,errors
        print("PASS sortable header drag, Escape, sort click, reload, keyboard, cards and reset",flush=True)
    except Exception:
        print("UI error",errors,p.locator("body").inner_text()[:460],flush=True)
        p.screenshot(path=folder/"Dental-order-drag-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
