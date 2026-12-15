"""Clinic order totals on existing disposable peers. No changes to the fixtures."""
import sys
from isolated_browser_client import button,check,expect,launch,session


def expected():
    command=" ".join(sys.argv[1:])
    if "--work-totals" in command:
        # Two handoffs, one completed order. Payment and unused credit do not change its value.
        return {"Белая линия":("0","1","9 000,00 ₽")}
    if "--worker-history" in command:
        # Two active orders with several tasks plus one canceled order.
        return {"Белая линия":("2","0","9 000,00 ₽")}
    if "--office-debt" in command:
        # Ready orders remain active. Related documents and a grouped bill must not multiply them.
        return {"Белая линия":("3","0","18 000,00 ₽")}
    assert "--standard-office" in command or "--office-print" in command
    return {"Белая линия":("0","0","0,00 ₽"),"Клиника «Орион»":("1","0","3 001,00 ₽"),
            "Клиника «Север»":("1","0","3 001,00 ₽")}


def run(pw,peer,folder):
    values=expected()
    _,visit,saved,errors,browser=session(pw,peer)
    try:
        for role in ("email","administrator"):
            p=visit(role,"clinics")
            panel=p.get_by_role("region",name="Реестр клиник")
            rows=panel.locator("tbody tr")
            expect(rows).to_have_count(len(values))
            expect(panel.locator("thead th")).to_have_text(
                ["Клиника","Контакты","В работе","Выполнено","Сумма заказов","Действия"])
            def clinic(name):
                return rows.filter(has=p.get_by_role("link",name=name,exact=True))
            for name,metrics in values.items():
                expect(clinic(name).locator("td.clinic-metric")).to_have_text(list(metrics))
                expect(button(clinic(name),"Действия: "+name)).to_be_visible()
            check(p,panel,folder,role,"clinic-orders")
            primary=clinic("Белая линия")
            # A matching branch address still finds the clinic and keeps all its orders.
            panel.get_by_label("Найти клинику",exact=True).fill("Тестовая")
            expect(primary.get_by_role("link",name="Филиал · Центральный · Тестовая, 1",exact=True)).to_be_visible()
            expect(rows).to_have_count(1)
            expect(primary.locator("td.clinic-metric")).to_have_text(list(values["Белая линия"]))
            primary.get_by_role("link",name="Белая линия",exact=True).click()
            nav=p.get_by_role("navigation",name="Карточка клиники")
            expect(nav.get_by_role("link",name="Документы",exact=True)).to_be_visible()
            expect(nav.get_by_role("link",name="Финансы",exact=True)).to_have_count(int(role=="email"))
            p.context.close()
        assert not errors and not saved,(errors,saved)
        print("PASS clinic orders, totals, address search and both roles",values,flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
