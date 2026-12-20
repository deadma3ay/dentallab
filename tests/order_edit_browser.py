"""Use --order-entry. All reads and writes go to the disposable CGI peer."""
import json
import re
from urllib.parse import urlsplit

from analytics_browser import Fixture
from isolated_browser_client import button, expect, launch, read_peer, session
from smoke import ready_one_off


def form(card, reason, **changes):
    rows = []
    for line in card["items"]:
        if line.get("canceled_at"):
            continue
        fields = {k: line.get(k) or "" for k in ("name", "teeth", "material", "shade", "implant_system", "work_content")}
        cents = int(line["unit_price"])
        rows.append(dict(fields, id=line["id"], quantity=str(line["quantity"]), price=f"{cents//100}.{cents%100:02d}"))
    data = {k: card.get(k) or "" for k in ("id", "doctor_id", "doctor", "title", "due_on", "priority")}
    if data["doctor_id"]:
        data["doctor"] = ""
    return dict(data, items=rows, version=card["edit"]["version"], reason=reason, confirmed=False) | changes


def replay(peer, response):
    # Keep the original request body byte for byte, including Cyrillic and key order.
    req = response.request
    names = ("content-type", "x-request-id", "x-csrf-token", "x-dental-workspace", "x-dental-clock")
    args = dict(user="email", headers={k: req.headers[k] for k in names if k in req.headers},
                query=urlsplit(req.url).query, body=req.post_data)
    print(json.dumps(args), file=peer.stdin, flush=True)
    result = read_peer(peer)
    assert result["status"] == 200 and json.loads(result["body"]) == response.json(), result


def test_card(page, folder, peer, owner, tech, original):
    start = page.url
    order_id = original["id"]
    action = button(page, "Действия с нарядом")
    title = page.get_by_role("heading", name=re.compile("^Редактировать наряд"))
    modal = page.locator("form").filter(has=page.get_by_label("Причина изменения", exact=True))
    reason = "Врач уточнил оттенок и срок"
    shade = modal.get_by_label("Оттенок", exact=True)
    due = modal.get_by_label("Срок", exact=True)

    def open_form():
        action.click()
        page.get_by_role("menuitem", name="Редактировать наряд", exact=True).click()
        expect(title).to_be_visible()
        expect(page.get_by_role("dialog")).to_have_count(0)
        button(modal, "Редактировать позицию 1").click()
        expect(shade).to_have_value("A2")
        expect(due).to_have_value("01.01.2030")

    open_form()
    due.fill("12022031")
    due.press("Tab")
    button(modal, "Отмена").click()
    discard = page.get_by_role("dialog", name="Выйти без сохранения?", exact=True)
    button(discard, "Выйти без сохранения").click()
    expect(modal).to_be_hidden()
    assert owner.request("order", id=order_id)["edit"]["version"] == original["edit"]["version"]
    open_form()
    for width in (320, 390, 1440):
        page.set_viewport_size(dict(width=width, height=890))
        page.evaluate("document.fonts.ready")
        assert modal.evaluate("el=>el.scrollWidth <= el.clientWidth + 1"), width
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth+1"), width
        if width in (1440, 390):
            modal.screenshot(path=folder/f"Dental-edit-{width}.png", animations="disabled")
    due.fill("12022031")
    due.press("Tab")
    expect(due).to_have_value("12.02.2031")
    shade.fill("A3")
    modal.get_by_label("Причина изменения", exact=True).fill(reason)
    expect(shade).to_have_value("A3")
    with page.expect_response(lambda r: "action=order-edit" in r.url and r.request.method == "POST") as response:
        button(modal, "Сохранить изменения").click()
    result = response.value
    assert result.ok and result.json()["id"] == order_id, result.text()
    expect(modal).to_be_hidden()
    expect(page).to_have_url(start)
    expect(page.get_by_text("A3", exact=True).first).to_be_visible()
    page.reload()
    expect(page.get_by_text("A3", exact=True).first).to_be_visible()
    expect(page.get_by_text("12.02.2031", exact=True).first).to_be_visible()
    page.get_by_role("tab", name="История", exact=True).click()
    history = page.get_by_role("region", name="Изменения наряда", exact=True)
    for value in (reason, "A2", "A3"):
        expect(history).to_contain_text(value)
    history.screenshot(path=folder/"Dental-edit-history.png", animations="disabled")
    replay(peer, result)
    stale = dict(result.request.post_data_json, title="Устаревшее окно")
    owner.request("order-edit", stale, expect=409)
    card = owner.request("order", id=order_id)
    assert card["due_on"] == "2031-02-12" and card["items"][0]["shade"] == "A3"
    assert card["items"][0]["id"] == original["items"][0]["id"] and card["total"] == original["total"]
    assert card["number"] == original["number"] and card["title"] == original["title"]
    change, = card["edit_history"]
    assert change["reason"] == reason and change["author"] == owner.user["name"]
    assert any(str(c["before"]) == "A2" and str(c["after"]) == "A3" for c in change["changes"])
    tech.request("order-edit", form(card, "Техник", priority="urgent"), expect=403)
    print("PASS cancel, responsive editor, same order, reason, audit, reload, replay, stale version and technician scope", flush=True)
    return card


def test_items(owner, card):
    order_id = card["id"]
    update = form(card, "Добавлена отдельная коронка")
    update["items"].append(dict(name="Коронка временная", teeth="21", material="ПММА", shade="B1",
                                price="200,25", quantity="1", unit_mode="single", implant_system="", work_content=""))
    owner.request("order-edit", update)
    added = owner.request("order", id=order_id)
    assert int(added["total"]) == int(card["total"]) + 20025
    first, new = added["items"]
    assert first["id"] == card["items"][0]["id"] and new["teeth"] == "21"
    remove = form(added, "Вторую коронку сняли")
    remove["items"] = [remove["items"][0]]
    owner.request("order-edit", remove)
    after = owner.request("order", id=order_id)
    assert after["total"] == card["total"]
    assert [i["id"] for i in after["items"] if not i["canceled_at"]] == [first["id"]]
    assert len(after["edit_history"]) == 3
    print("PASS add and remove line, totals to the kopeck, original item preserved", flush=True)


def test_accepted(owner, admin, tech, order_id):
    card = admin.request("order", id=order_id)
    assert card["status"] == "accepted" and card["edit"]["allowed"]
    task, = tech.request("production-queue", order=order_id)
    update = form(card, "Уточнение до начала производства")
    update["items"][0]["shade"] = "B2"
    admin.request("order-edit", update)
    after, = tech.request("production-queue", order=order_id)
    assert after["id"] == task["id"] and after["item_shade"] == "B2"
    notifications = tech.request("notifications")["rows"]
    notice, = [n for n in notifications if n["type"] == "order_edited" and n["reference_id"] == order_id]
    assert notice["target"] == "production" and not notice["read_at"]
    owner.request("production-source", dict(order_id=order_id, reference="QA-EDIT"))
    tech.request("production-start", dict(order_id=order_id, id=task["id"]))
    working = owner.request("order", id=order_id)
    assert working["status"] in ("production", "modeling") and working["edit"]["confirm"]
    update = form(working, "Перенос по просьбе врача", due_on="2031-02-19")
    owner.request("order-edit", update, expect=409)
    owner.request("order-edit", dict(update, confirmed=True))
    changed = owner.request("order", id=order_id)
    assert changed["status"] == working["status"] and changed["due_on"] == "2031-02-19"
    assert changed["tasks"][0]["started_at"] == working["tasks"][0]["started_at"]
    assert changed["tasks"][0]["id"] == task["id"] and len(changed["edit_history"]) == 2
    print("PASS accepted job edited by administrator, task retained, technician notified, running task and confirmation", flush=True)


def test_ready(owner, admin, order_id):
    ready_one_off(owner, order_id)
    card = owner.request("order", id=order_id)
    assert card["edit"]["confirm"] and card["edit"]["allowed"]
    update = form(card, "Уточнено название", title="Корректное название наряда")
    owner.request("order-edit", update, expect=409)
    update["confirmed"] = True
    admin.request("order-edit", update, expect=403)
    owner.request("order-edit", update)
    saved = owner.request("order", id=order_id)
    assert saved["title"] == update["title"] and saved["status"] == "ready"
    assert saved["tasks"][0]["finished_at"] == card["tasks"][0]["finished_at"]
    print("PASS ready owner confirmation, administrator cannot edit, completed work retained", flush=True)


def test_reservations(owner, tech, clinic):
    mats = [owner.request("material", dict(name="Материал " + suffix, sku="EDIT-" + suffix, unit="г"))["id"]
            for suffix in ("BASE", "EXTRA")]

    def receive(label, quantity):
        for material in mats:
            owner.request("stock-receipt", dict(material=material, quantity=quantity, lot=label,
                                                unit_cost="100", note="Проверка правок наряда"))

    def check_stock(quantity, reserved):
        for material, held in zip(mats, reserved):
            balance = owner.request("material", id=material)
            assert (int(balance["stock"]), int(balance["reserved"])) == (quantity, held), balance

    receive("Первая партия", "10")
    bridge = owner.request("catalog-item", dict(name="Мост", sku="EDIT-BRIDGE", journal_kind="bridge",
                                                unit="шт.", price="1200", material="Цирконий"))["id"]
    step = dict(name="Обработка моста", technician_id=tech.user["id"], minutes=8,
                material_id=mats[0], quantity="2", extra_materials=[dict(material_id=mats[1], quantity="0.5")])
    owner.request("production-template", dict(id=bridge, steps=[step]))
    product, = owner.request("catalog", clinic=clinic, active="1", q="EDIT-BRIDGE")["rows"]
    lines = [dict(name="Коронка", unit_mode="single", teeth="31", material="ПММА", shade="A1", price="500", quantity="1")]
    job = owner.request("new-order", dict(title="Проверка резервов", clinic=clinic, source="digital", priority="normal",
                                          due_on="2031-02-20", entry_units=True, items=lines))["id"]
    add = form(owner.request("order", id=job), "По просьбе врача добавляем мост")
    add["items"].append(dict(catalog_id=bridge, catalog_price=product["price"], entry_revision=product["entry_revision"],
                             name=product["name"], material=product["material"], unit_mode="bridge", teeth="14 31",
                             shade="A2", implant_system="", work_content="", quantity="2", price="1200.00"))
    owner.request("order-edit", add)
    owner.request("status", dict(id=job, status="accepted"))
    card = owner.request("order", id=job)
    task, = card["tasks"]
    check_stock(10000, [4000, 1000])
    increase = form(card, "Третье звено моста")
    assert card["edit"]["items"][str(card["items"][1]["id"])]["name_reason"]
    increase["items"][1].update(quantity="3", teeth="14 15 16")
    owner.request("order-edit", increase)
    grown = owner.request("order", id=job)
    changed, = grown["tasks"]
    assert changed["id"] == task["id"] and int(changed["planned_minutes"]) == 24
    assert int(grown["total"]) == 410000
    check_stock(10000, [6000, 1500])
    remove = form(grown, "Снят мост, осталась коронка")
    remove["items"].pop(1)
    owner.request("order-edit", remove)
    check_stock(10000, [0, 0])
    receive("Новая партия", "1")
    check_stock(11000, [0, 0])
    remaining = owner.request("order", id=job)
    assert not remaining["tasks"] and int(remaining["total"]) == 50000
    assert not tech.request("production-queue", order=job)
    tech.request("production-start", dict(order_id=job, id=task["id"]), expect=404)
    print("PASS resize without duplicate tasks, both reserves reconciled, removal releases stock and closes old task", flush=True)


def run(pw, peer, folder):
    fixture, visit, _, errors, browser = session(pw, peer)
    p = None
    try:
        assert fixture["standard"]
        owner, admin, tech = [Fixture(peer, role) for role in ("email", "administrator", "technician")]
        orders = {o["title"]: o["id"] for o in owner.request("orders")["rows"]}
        card = owner.request("order", id=orders["Коронки для теста"])
        p = visit("email", "orders/" + card["id"])
        print("UI", p.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
        saved = test_card(p, folder, peer, owner, tech, card)
        assert not errors, errors
        p.close()
        test_items(owner, saved)
        test_accepted(owner, admin, tech, orders["Коронка для техника"])
        test_ready(owner, admin, orders["Заказ другой клиники"])
        test_reservations(owner, tech, card["clinic_id"])
    except Exception:
        if p is not None and not p.is_closed():
            p.screenshot(path=folder/"Dental-edit-error.png", animations="disabled")
        raise
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
