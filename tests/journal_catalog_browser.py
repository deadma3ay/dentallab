"""UX-02: additions and replacements in one synthetic --fdi-entry draft."""
import re
from isolated_browser_client import add, button, check_dialog_actions, expect, launch, session


def run(pw, peer, folder):
    f, visit, saved, errors, browser = session(pw, peer)
    try:
        p = visit("administrator", "catalog")
        row = p.get_by_role("row").filter(has_text="ZR-CROWN")
        expect(row).to_be_visible()
        expect(row.get_by_text("В наряд", exact=True)).to_have_count(0)
        pick = p.get_by_role("menuitem", name="В наряд", exact=True)
        for width in (1366, 390):
            p.set_viewport_size(dict(width=width, height=850))
            button(row, "Действия ZR-CROWN").click()
            expect(p.get_by_role("menuitem")).to_have_text(["В наряд"])
            expect(pick.locator("svg.lucide-plus")).to_be_visible()
            expect(pick).to_have_attribute("href", re.compile(r"^#/journal/new\?work="))
            expect(pick).to_be_in_viewport()
            if width==1366:
                p.keyboard.press("Escape")
        pick.click()
        expect(p.get_by_text("Коронка ZrO₂",exact=False).first).to_be_visible()
        p.context.close()
        print("PASS price menu, plus icon, restricted actions and prefilled work",flush=True)
        p = visit("administrator", "journal/new?fresh=1")
        p.set_viewport_size(dict(width=1366, height=850))
        clinic = p.get_by_label("Клиника", exact=True)
        clinic.fill("Смирнова")
        expect(p.get_by_role("option")).to_have_count(1)
        clinic.press("Enter")
        p.get_by_label("Срок", exact=True).fill(f["due"])
        crown, bridge = "Коронка ZrO₂", "Мост"
        teeth = p.get_by_label("Зубы FDI", exact=True)
        shade = p.get_by_label("Оттенок", exact=True)
        note = p.get_by_label("Комментарий для техника", exact=True)
        comment = "Согласовать перед отправкой"
        rows = p.locator('[aria-label="Состав наряда"]')
        calc = p.locator('[aria-label="Расчёт по работам"]')
        add(p, crown, "Выбрать")
        expect(rows).to_have_count(0)
        teeth.fill("11 12")
        shade.fill("A2")
        note.fill(comment)
        expect(calc).to_contain_text(re.compile(r"9\s*000,00"))
        # Add directly, without activating the optional blank line first.
        add(p, bridge, "Выбрать")
        expect(rows).to_contain_text("1. "+crown)
        expect(rows).to_contain_text("2. "+bridge)
        teeth.fill("14 15 16")
        shade.fill("A3")
        add(p, crown, "Выбрать")
        teeth.fill("21")
        shade.fill("B1")
        expect(rows).to_contain_text("3. "+crown)
        expect(p.get_by_text(re.compile(r"25\s*500,00")).first).to_be_visible()
        expect(p.get_by_text(re.compile("Черновик сохранён")).first).to_be_visible()
        p.reload()
        expect(rows).to_contain_text("3. "+crown)
        button(p, "Изменить работу 1").click()

        def verify_first():
            expect(teeth).to_have_value("11 12")
            expect(shade).to_have_value("A2")
            expect(note).to_have_value(comment)
            expect(calc).to_contain_text(re.compile(r"9\s*000,00"))
            expect(p.get_by_text(re.compile(r"25\s*500,00")).first).to_be_visible()

        verify_first()
        dialog = p.get_by_role("dialog", name="Заменить работу?")
        def propose():
            button(p, "Заменить работу").click()
            p.get_by_role("checkbox", name="Выбрать "+bridge, exact=True).click()
            button(p, "Выбрать · 1").click()
            for value in (crown, bridge, "11, 12", "A2", "комментарий"):
                expect(dialog).to_contain_text(value)
        for width in (1366, 390):
            p.set_viewport_size(dict(width=width, height=850))
            assert p.evaluate("document.documentElement.scrollWidth <= innerWidth+1")
            rows.screenshot(path=folder/f"Dental-UX02-rows-{width}.png", animations="disabled")
            propose()
            check_dialog_actions(dialog)
            dialog.screenshot(path=folder/f"Dental-UX02-replace-{width}.png", animations="disabled")
            button(dialog, "Вернуться").click()
            expect(dialog).to_have_count(0)
            verify_first()
        propose()
        button(dialog, "Заменить").click()
        expect(rows).to_contain_text("1. "+bridge)
        expect(rows).to_contain_text("14, 15, 16")
        expect(rows).to_contain_text("21 · B1")
        expect(note).to_have_value("")
        assert not errors and not saved, (errors, saved)
        print("PASS UX-02 add twice, reload, price and fields after cancel, explicit replacement, 1366/390")
    finally:
        browser.close()


if __name__ == "__main__":
    launch(run)
