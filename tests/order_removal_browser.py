from isolated_browser_client import button, expect, launch, session


def run(pw, peer, folder):
    rows, visit, _, errors, browser = session(pw, peer)
    try:
        p = visit("administrator", "orders?status=canceled")
        print("UI", p.locator('script[src*="assets/index-"]').get_attribute("src"), flush=True)
        button(p, f'Действия заказа № {rows["mistake"]}').click()
        expect(p.get_by_role("menuitem",name="Отменить наряд")).to_have_count(0)
        p.get_by_role("menuitem",name="Удалить наряд").click()
        dialog = p.get_by_role("dialog")
        footer = dialog.locator('[data-slot="dialog-footer"]')
        assert abs(footer.bounding_box()["x"] - button(dialog,"Вернуться").bounding_box()["x"]) < 1
        button(dialog,"Вернуться").click()
        expect(p.get_by_text("Ошибка при вводе",exact=False)).to_be_visible()
        button(p, f'Действия заказа № {rows["mistake"]}').click()
        p.get_by_role("menuitem",name="Удалить наряд").click()
        button(dialog,"Удалить наряд").click()
        expect(p.get_by_text("Ошибка при вводе",exact=False)).to_have_count(0)
        p = visit("email","orders")
        button(p,f'Действия заказа № {rows["work"]}').click()
        expect(p.get_by_role("menuitem",name="Удалить наряд")).to_have_count(0)
        p.get_by_role("menuitem",name="Отменить наряд").click()
        dialog = p.get_by_role("dialog")
        expect(button(dialog,"Отменить наряд")).to_be_disabled()
        dialog.get_by_label("Причина отмены").fill("Дубликат")
        button(dialog,"Отменить наряд").click()
        expect(dialog).to_have_count(0)
        expect(p.get_by_text("Работа в производстве",exact=False)).to_have_count(0)
        assert not errors
        print("PASS list actions, confirmation, required reason, refreshed register",flush=True)
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
