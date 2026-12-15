from isolated_browser_client import button, check_dialog_actions, expect, launch, session


def run(pw, peer, folder):
    rows, visit, _, errors, browser = session(pw, peer)
    try:
        p = visit("administrator", "orders?status=canceled")
        print("UI", p.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
        button(p, f'Действия заказа № {rows["mistake"]}').click()
        expect(p.get_by_role("menuitem",name="Отменить наряд")).to_have_count(0)
        item=p.get_by_role("menuitem",name="Удалить наряд")
        expect(item).to_have_css("color","rgb(186, 39, 45)")
        expect(item.locator(".lucide-trash-2")).to_be_visible()
        item.click()
        dialog = p.get_by_role("dialog")
        confirm=button(dialog,"Удалить наряд")
        expect(confirm.locator(".lucide-trash-2")).to_be_visible()
        expect(confirm).to_have_css("background-color","rgb(186, 39, 45)")
        for width in (1440,390,320):
            p.set_viewport_size(dict(width=width,height=760))
            dialog.screenshot(path=folder/f"Dental-delete-{width}.png",animations="disabled")
            check_dialog_actions(dialog)
        p.set_viewport_size(dict(width=1440,height=950))
        print("PASS left aligned deletion at 1440, 390, 320",flush=True)
        button(dialog,"Вернуться").click()
        expect(p.get_by_text("Ошибка при вводе",exact=False)).to_be_visible()
        button(p, f'Действия заказа № {rows["mistake"]}').click()
        p.get_by_role("menuitem",name="Удалить наряд").click()
        button(dialog,"Удалить наряд").click()
        expect(p.get_by_text("Ошибка при вводе",exact=False)).to_have_count(0)
        p.context.close()
        p = visit("email","orders")
        button(p,f'Действия заказа № {rows["work"]}').click()
        expect(p.get_by_role("menuitem",name="Удалить наряд")).to_have_count(0)
        p.get_by_role("menuitem",name="Отменить наряд").click()
        dialog = p.get_by_role("dialog")
        expect(button(dialog,"Отменить наряд")).to_be_disabled()
        dialog.get_by_label("Причина отмены").fill("Дубликат")
        check_dialog_actions(dialog)
        button(dialog,"Отменить наряд").click()
        expect(dialog).to_have_count(0)
        expect(p.get_by_text("Работа в производстве",exact=False)).to_have_count(0)
        assert not errors
        print("PASS list actions, confirmation, required reason, refreshed register",flush=True)
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
