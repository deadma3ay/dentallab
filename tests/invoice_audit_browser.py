"""Run against --invoice-audit, which points only at an isolated lab."""
import json,re
from datetime import date
from isolated_browser_client import session,read_peer,button,launch,choose,expect,check_dialog_actions

def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    try:
        p=visit("email","documents/"+f["doc"])
        payments=[]
        p.on("request",lambda req:payments.append(req.post_data_json) if req.url.endswith("?action=payment") else None)
        button(p,"Учесть оплату").click()
        d=p.get_by_role("dialog",name="Оплата счёта")
        amount=d.get_by_label("Сумма оплаты, ₽",exact=True)
        reference=d.get_by_label("Номер или основание",exact=True)
        expect(amount).to_have_value("1000,00")
        amount.fill("1200")
        day=date.fromisoformat(f["day"])
        d.get_by_label("Дата оплаты",exact=True).fill(day.strftime("%d%m%Y"))
        choose(p,"Способ оплаты","Наличные")
        reference.fill("Входящий № 7")
        approval=d.get_by_role("checkbox")
        expect(d).to_contain_text(re.compile(r"Учесть 200,00"))
        approval.check()
        print(json.dumps({"simulation":"pay"}),file=peer.stdin,flush=True)
        assert read_peer(peer)["paid"]
        submit=button(d,"Подтвердить оплату")
        submit.click()
        expect(d).to_contain_text("Платёж не записан")
        expect(submit).to_be_disabled()
        expect(approval).not_to_be_checked()
        expect(amount).to_have_value("1200")
        expect(reference).to_have_value("Входящий № 7")
        expect(d).to_contain_text("переплата 200,00")
        expect(d).to_contain_text("переплата 700,00")
        for width in (1366,390,320):
            p.set_viewport_size(dict(width=width,height=820))
            check_dialog_actions(d)
            d.screenshot(path=folder/f"Dental-UX40-{width}.png",animations="disabled")
        approval.check()
        submit.click()
        expect(d).to_have_count(0)
        expect(p.get_by_text("Входящий № 7",exact=False)).to_contain_text(day.strftime("%d.%m.%Y"))
        expect(p.get_by_text("Наличные",exact=True)).to_be_visible()
        assert [x["confirmed_excess"] for x in payments]==[20000,70000],payments
        assert payments[-1]["received_on"]==f["day"] and payments[-1]["method"]=="cash"
        assert not errors,errors
        print("PASS UX-39/40 date, method, 200→700 conflict, all fields retained, fresh approval, 3 widths")
    finally:
        browser.close()

if __name__=="__main__":
    launch(run)
