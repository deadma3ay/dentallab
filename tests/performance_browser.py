import json
import os
import sys
import uuid
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

from performance import SAMPLES, stats
from smoke import ORIGIN


fixture = json.load(sys.stdin)
host = urlsplit(ORIGIN).hostname
address = os.environ.get("DENTAL_TEST_ADDRESS")
launch_options = {"headless": True}
if channel := os.environ.get("DENTAL_BROWSER_CHANNEL"):
    launch_options["channel"] = channel
if address:
    launch_options["args"] = [f"--host-resolver-rules=MAP {host} {address}"]

ORDERS_READY = """
(() => {
    const observer = new MutationObserver(() => {
        const row = document.querySelector('table[aria-label="Заказы"] tbody tr')
        if (!row?.getClientRects().length) return
        observer.disconnect()
        requestAnimationFrame(() => { window.benchmarkOrdersReady = performance.now() })
    })
    observer.observe(document, { childList: true, subtree: true })
})()
"""

SEARCH_READY = """
({ code, title }) => {
    window.benchmarkSearchReady = null
    const listener = event => {
        if (event.target.value !== code) return
        document.removeEventListener('input', listener, true)
        const startedAt = performance.now()
        const observer = new MutationObserver(() => {
            const links = document.querySelectorAll('table[aria-label="Заказы"] tbody a')
            const found = [...links].find(link => link.textContent.includes(title) && link.getClientRects().length)
            if (!found) return
            observer.disconnect()
            requestAnimationFrame(() => { window.benchmarkSearchReady = performance.now() - startedAt })
        })
        observer.observe(document, { childList: true, subtree: true, characterData: true })
    }
    document.addEventListener('input', listener, true)
}
"""

def open_time(page):
    return page.wait_for_function("() => window.benchmarkOrdersReady").json_value()

def navigation_trace(page, ready):
    return page.evaluate("""ready => {
        const nav = performance.getEntriesByType('navigation')[0]
        const assets = performance.getEntriesByType('resource')
        const bundle = assets.find(entry => new URL(entry.name).pathname.endsWith('.js'))
        const api = action => assets.find(entry => new URL(entry.name).searchParams.get('action') === action)
        const span = entry => entry && [Math.round(entry.startTime), Math.round(entry.responseEnd)]
        return { ready: Math.round(ready), html_ttfb: Math.round(nav.responseStart), bundle: span(bundle),
            session: span(api('session')), orders: span(api('orders')) }
    }""", ready)


with sync_playwright() as playwright:
    browser = playwright.chromium.launch(**launch_options)
    account = browser.new_context()
    request = account.request
    session = request.get(ORIGIN + "/api.php?action=session").json()
    login = request.post(ORIGIN + "/api.php?action=login", data=dict(email=fixture["email"], password=fixture["password"]),
                        headers={"X-CSRF-Token": session["csrf"], "X-Request-Id": str(uuid.uuid4())})
    assert login.ok
    storage = account.storage_state()
    cold, warm, search, cold_traces = [], [], [], []
    for _ in range(SAMPLES):
        context = browser.new_context(storage_state=storage)
        page = context.new_page()
        page.add_init_script(ORDERS_READY)
        page.goto(ORIGIN + "/#/orders", wait_until="commit")
        ready = open_time(page)
        cold.append(ready)
        cold_traces.append(navigation_trace(page, ready))
        context.close()

    page = account.new_page()
    page.add_init_script(ORDERS_READY)
    page.goto(ORIGIN + "/#/orders", wait_until="domcontentloaded")
    table = page.get_by_role("table", name="Заказы", exact=True)
    expect(table).to_be_visible()
    for _ in range(SAMPLES):
        page.reload(wait_until="commit")
        warm.append(open_time(page))
    box = page.get_by_placeholder("Номер, клиника, врач или код случая")
    for index in range(SAMPLES):
        code = f"{(400+index):04}"
        term = "BENCH-" + code
        page.evaluate(SEARCH_READY, {"code": term, "title": "QA стенд " + code})
        box.fill(term)
        search.append(page.wait_for_function("() => window.benchmarkSearchReady").json_value())
    result = dict(browser=browser.version, cold_orders_ms=stats(cold), warm_orders_ms=stats(warm),
                  debounced_search_ms=stats(search),
                  slowest_cold=sorted(cold_traces, key=lambda row: row["ready"], reverse=True)[:3])
    browser.close()

print(json.dumps(result))
