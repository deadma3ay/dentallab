"""Stock stages for resume_browser.py, using resume_order.prepare(f, opening=True)."""
from playwright.sync_api import expect
from smoke import ORIGIN


def button(root, name):
    return root.get_by_role("button", name=name, exact=True)


def stock_region(p):
    p.goto(ORIGIN+"/#/settings/import")
    return p.get_by_role("region", name="Начальные остатки склада")


def material(p, f):
    result = p.context.request.get(ORIGIN+"/api.php?action=material&id="+f["supply"])
    assert result.ok
    return result.json()


def stage_stock(p, f, folder):
    region = stock_region(p)
    record = p.context.request.get(ORIGIN+"/api.php?action=trial-stock&batch="+str(f["batch"])).json()
    if record["snapshot"]:
        return
    for fmt in ("csv", "xlsx"):
        with p.expect_download() as job:
            button(region,"Склад "+fmt.upper()).click()
        job.value.save_as(folder/("Dental-stock."+fmt))
    region.locator('input[type="file"]').set_input_files(folder/"Dental-stock.xlsx")
    button(region,"Проверить ведомость").click()
    expect(region).to_contain_text("5,25 г")
    expect(region).to_contain_text("0,75 г")
    expect(region).to_contain_text("2,25 г")
    button(region,"Сохранить ведомость в копии").click()
    button(region,"Сверить со складом").click()
    expect(region).to_contain_text("Сначала перенесите в журнал наряд O-02")
    expect(button(region,"Перенести остатки на склад")).to_have_count(0)
    assert not material(p,f)["stock"] and not material(p,f)["lots"]
    print("Both templates, XLSX, blocking missing work and zero live effects OK")


def confirm_stock(p, f, folder):
    region = stock_region(p)
    record = p.context.request.get(ORIGIN+"/api.php?action=trial-stock&batch="+str(f["batch"])).json()
    if not record["decision"]:
        button(region,"Сверить со складом").click()
        expect(region).to_contain_text("прежний резерв 1,5 г")
        expect(region).to_contain_text("Ожидаем от поставщика 2,25 г")
        confirm=button(region,"Перенести остатки на склад")
        expect(confirm).to_be_disabled()
        p.set_viewport_size(dict(width=390,height=844))
        expect(region).to_contain_text("Итоговый резерв")
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
        region.get_by_role("region",name="Распределение запаса").screenshot(path=str(folder/"Dental-stock-mobile.png"))
        p.set_viewport_size(dict(width=1366,height=975))
        region.get_by_label("Основание ввода остатков").fill("Тестовая инвентаризация № 47")
        expect(confirm).to_be_disabled()
        region.get_by_role("checkbox").check()
        expect(confirm).to_be_enabled()
        region.screenshot(path=str(folder/"Dental-stock-preview.png"))
        confirm.click()
    expect(region).to_contain_text("Остатки перенесены")
    expect(button(region,"Сверить со складом")).to_have_count(0)
    expect(button(region,"Перенести остатки на склад")).to_have_count(0)
    region.locator("summary").filter(has_text="QA-ZR").click()
    region.screenshot(path=str(folder/"Dental-stock-imported.png"))
    region.get_by_role("link",name="Карточка материала").click()
    p.get_by_role("tab",name="Движения",exact=True).click()
    expect(p.get_by_role("table",name="Журнал движений")).to_contain_text("Начальный остаток")
    p.get_by_role("tab",name="Партии",exact=True).click()
    expect(p.get_by_role("table",name="Партии материала")).to_contain_text("ZR-A")
    expect(p.get_by_role("table",name="Партии материала")).to_contain_text("Карантин")
    row=material(p,f)
    assert (row["stock"],row["reserved"],int(row["blocked_quantity"]))==(5250,1500,750)
    assert len(row["lots"])==2 and len(row["movements"])==3
    rows=p.context.request.get(ORIGIN+"/api.php?action=purchases").json()
    purchase,=[r for r in rows if r["material_id"]==f["supply"] and r["status"]=="ordered"]
    assert purchase["legacy_reference"]=="З-013" and purchase["quantity"]-purchase["received"]==2250
    p.screenshot(path=str(folder/"Dental-stock-card.png"))
    print("Opening applied. 5250, 750 quarantine, 1500 reserve, 3000 available, 2250 due and 3 movements.")
