"""Exercise the actual row menu and its portalled items in the office register."""
import re
from playwright.sync_api import expect


def order_row(page, order_id):
    return page.locator("tbody tr").filter(has=page.locator(f'[data-order-link="{order_id}"]'))


def order_step(page, label, *, row=None, order_id=None, select=False, missing=(), href=None):
    if order_id is not None:
        row=order_row(page,order_id)
    scope=page if row is None else row
    trigger=scope.get_by_role("button",name=re.compile(r"^Действия заказа № "))
    expect(trigger).to_have_count(1)
    if label:
        expect(scope.get_by_role("link",name=label,exact=True)).to_have_count(0)
        expect(scope.get_by_role("button",name=label,exact=True)).to_have_count(0)
    trigger.click()
    menu=page.get_by_role("menu")
    expect(menu).to_be_visible()
    for text in missing:
        expect(menu.get_by_role("menuitem",name=text,exact=True)).to_have_count(0)
    if label:
        item=menu.get_by_role("menuitem",name=label,exact=True)
        expect(item).to_be_enabled()
        expect(menu.get_by_role("menuitem").first).to_have_accessible_name(label)
        expect(item.locator("svg")).to_have_count(1)
        if href:
            expect(item).to_have_attribute("href",href)
        if select:
            item.click()
            return
    page.keyboard.press("Escape")
    expect(menu).to_have_count(0)
