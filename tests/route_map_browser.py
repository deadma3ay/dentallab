"""--route-local fixture. Intercept every tile, never contact navigation providers."""
from urllib.parse import urlsplit, parse_qs
from isolated_browser_client import button, expect, session, launch


def run(pw,peer,folder):
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        for role in ("planner","courier"):
            path="logistics/routes?date="+f["date"]+"&courier="+f["courier"] if role=="planner" else "courier?date="+f["date"]
            p=visit(role,path)
            calls=[]
            def tile(r):
                calls.append(r.request)
                r.fulfill(content_type="image/svg+xml",body='<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256"><rect width="100%" height="100%" fill="#edf3ee"/></svg>')
            p.route("https://tile.openstreetmap.org/**",tile)
            toggle=button(p,"Карта маршрута")
            expect(toggle).to_be_visible(timeout=25000)
            assert not calls
            toggle.click()
            pins=p.locator("[data-stop]")
            expect(pins).to_have_count(2)
            pins.nth(1).click()
            expect(pins.nth(1)).to_have_attribute("aria-pressed","true")
            road=p.get_by_role("link",name="Маршрут по дорогам")
            url=urlsplit(road.get_attribute("href"))
            query=parse_qs(url.query)
            ends=query["rtext"][0].split("~")
            assert url.netloc=="yandex.ru" and query["rtt"]==["auto"] and len(ends)==3 and not ends[0]
            assert all(len([float(k) for k in end.split(",")])==2 for end in ends[1:]),ends
            assert not road.get_attribute("target")
            nav=toggle.locator("xpath=ancestor::section[1]").get_by_role("link",name="Навигатор")
            assert parse_qs(urlsplit(nav.get_attribute("href")).query)["rtext"]==["~"+ends[2]]
            assert calls and all(r.headers.get("referer","").rstrip("/")==p.url.split("/#")[0] for r in calls),[r.headers.get("referer") for r in calls[:2]]
            button(p,"Увеличить масштаб").click()
            button(p,"Весь маршрут").click()
            for w in (1366,390,320):
                p.set_viewport_size(dict(width=w,height=880))
                toggle.evaluate("e=>e.scrollIntoView({block:'start'})")
                expect(pins).to_have_count(2)
                assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),w
                if w!=320:p.screenshot(path=folder/f"Dental-map-{role}-{w}.png",animations="disabled")
            button(p,"К визиту").click()
            expect(p.locator("#route-stop-2")).to_be_in_viewport()
            toggle.click()
            expect(pins).to_have_count(0)
            p.context.close()
        assert not errors,errors
        print("PASS route map dispatcher and courier: synthetic tiles, stops, zoom, links, 320px",flush=True)
    except Exception:
        print("UI error",errors,p.locator("body").inner_text()[-800:],flush=True)
        p.screenshot(path=folder/"Dental-map-error.png",animations="disabled")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
