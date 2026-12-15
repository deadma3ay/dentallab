"""One disposable browser, no outbound visits or paid API calls."""
from isolated_browser_client import launch, session, expect, button, choose


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    p=visit("planner","logistics/routes?date="+f["date"]+"&courier="+f["courier"])
    try:
        p.set_default_timeout(40000)
        p.set_viewport_size(dict(width=1440,height=900))
        button(p,"Добавить забор").click()
        modal=p.get_by_role("dialog")
        choose(p,"Клиника и филиал","Учебная клиника · Центральный · Учебная улица, 4")
        expect(modal.get_by_label("Адрес",exact=True)).to_have_value("Учебная улица, 4")
        modal.get_by_label("Забрать с",exact=True).fill("09:20")
        modal.get_by_label("До",exact=True).fill("09:55")
        submit=button(modal,"Добавить и пересчитать")
        expect(submit).to_be_disabled()
        modal.get_by_role("checkbox").click()
        for w in [390,320,1366]:
            p.set_viewport_size(dict(width=w,height=850))
            assert modal.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),w
            if w!=320:p.screenshot(path=folder/f"Dental-pickup-{w}.png",animations="disabled")
        submit.click()
        expect(modal).to_have_count(0)
        expect(p.get_by_text("Новая точка",exact=True)).to_be_visible()
        expect(p.get_by_text("Предложенный маршрут",exact=False)).to_be_visible()
        expect(p.get_by_text("2. Учебная клиника · Забор",exact=True)).to_be_visible()
        expect(p.get_by_text("1. Северная клиника · Забор",exact=True)).to_be_visible()
        publish=button(p,"Опубликовать маршрут")
        for w in [390,1366]:
            p.set_viewport_size(dict(width=w,height=850))
            publish.evaluate("e=>e.scrollIntoView({block:'start'})")
            assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
            p.screenshot(path=folder/f"Dental-route-{w}.png",animations="disabled")
        publish.click()
        expect(p.get_by_text("Опубликована версия 2",exact=True)).to_be_visible()
        button(p,"Рассчитать маршрут").click()
        expect(p.get_by_text("Предложение готово.",exact=True)).to_be_visible()
        assert len([r for r in saved if r[1]=="courier-publish"])==1 and not errors,errors
        print("PASS local route dispatcher, prefill, pickup in transit, new order, publish v2, local schedule, phone widths",flush=True)
    except Exception:
        print("UI error",errors,p.locator("body").inner_text()[-1050:],flush=True)
        p.screenshot(path=folder/"Dental-route-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
