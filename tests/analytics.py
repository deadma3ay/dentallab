"""Owner analytics on isolated local PostgreSQL/CGI fixtures only."""
import os
import uuid
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo

from journal_shift import toggle
from smoke import Client, ORIGIN, owner_token, plan_one_off, ready_one_off
from supply_roles import invite


def new_lab(name,secret):
    owner=Client()
    owner.register(name,owner_token(),secret)
    owner.fixture_bank()
    return owner


def technician(owner,name,secret):
    user=Client()
    user.register(name,owner.request("invite-technician",{})["token"],secret)
    return user


def order(owner,clinic,*items):
    return owner.request("new-order",dict(clinic=clinic,title="Работа для отчёта",source="digital",
        priority="normal",due_on="2031-02-02",items=list(items)))["id"]


def issue(owner,job):
    preview=owner.request("document-preview",id=job)
    return owner.request("issue",dict(id=job,kind="invoice",preview_hash=preview["preview_hash"]))["id"]


def by_name(rows):
    names={r["name"]:int(r["revenue"]) for r in rows}
    assert len(names)==len(rows),rows
    return names


def report(owner,dates,**scope):
    data=owner.request("analytics",**dates,**scope)
    base=owner.request("profitability",**dates,**scope)
    for metric,value in base["totals"].items():
        assert data["totals"][metric]==(int(value) if isinstance(value,str) else value),(metric,data["totals"],base["totals"])
    for original in base["rows"]:
        row=next(r for r in data["rows"] if r["id"]==original["id"])
        for key in ("revenue","orders","invoices","actual","profit","margin","incomplete"):
            value=original[key]
            assert row[key]==(int(value) if isinstance(value,str) else value),(key,row,original)
    revenue=int(data["totals"]["revenue"])
    assert sum(int(r["revenue"]) for r in data["rows"])==revenue
    assert sum(by_name(data["staff"]).values())+int(data["unassigned"])==revenue
    assert sum(by_name(data["works"]).values())==revenue
    days=[r["day"] for r in data["daily"]]
    assert days==sorted(set(days)) and all(dates["from"]<=day<=dates["to"] for day in days),days
    assert sum(int(r["revenue"]) for r in data["daily"])==revenue
    return data


def shared_operation(owner,clinic,secret,dates):
    # Different rates make a split by fee distinguishable from the actual 75/25 shares.
    toggle(owner.session()["lab_id"],True)
    a,b=[technician(owner,name,secret).session()["id"] for name in ("Техник А","Техник Б")]
    code=owner.request("piecework-code",dict(code="CAD",title="Моделирование",basis="item",dispatch="assign"))["id"]
    for tech,rate in ((a,100),(b,200)):
        owner.request("piecework-rate",dict(technician_id=tech,work_code_id=code,allowed=True,
            amount=rate,category="Основная",valid_from=dates["to"]))
    job=order(owner,clinic,dict(name="Накладка",quantity=1,price="800"))
    task,=plan_one_off(owner,job,[dict(name="Моделирование",minutes=10,technician_id=a,work_code_id=code)])
    owner.request("production-finish",dict(order_id=job,id=task["id"],start_version=task["start_version"],
        minutes=10,contributors=[dict(technician_id=b,percent="25")]))
    owner.request("production-quality",dict(order_id=job,checked=True))
    invoice=issue(owner,job)
    owner.request("payment",dict(id=invoice,amount="10.02",reference="Платёж второй лаборатории"))
    data=report(owner,dates)
    assert data["cash"]==1002
    assert by_name(data["staff"])=={"Техник А":60000,"Техник Б":20000},data
    assert by_name(data["works"])=={"Накладка":80000} and data["unassigned"]==0


def main():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
    day=today.isoformat()
    yesterday=(today-timedelta(days=1)).isoformat()
    dates={"from":day,"to":day}
    secret=uuid.uuid4().hex
    owner=new_lab("Аналитика",secret)
    clinic=owner.request("clinic",dict(name="Белая линия"))["id"]
    unknown=owner.request("clinic",dict(name="Без ставок"))["id"]
    buyer=Client()
    buyer.register("Клиника",owner.request("invite",dict(id=clinic))["token"],secret)
    tech=technician(owner,"Техник А",secret)
    other=technician(owner,"Техник Б",secret)
    admin,_=invite(owner,"administrator",secret,uuid.uuid4().hex[:8])
    book,_=invite(owner,"accountant",secret,uuid.uuid4().hex[:8])
    for user in (buyer,tech,admin,book):
        user.request("analytics",**dates,expect=403)
    for invalid in ({},{"from":day},{"from":"2026-02-30","to":day},{"from":day,"to":yesterday},
                    {"from":day,"to":str(today+timedelta(days=1))}):
        owner.request("analytics",**invalid,expect=422)

    owner.request("clinic-billing",dict(id=clinic,mode="monthly"))
    first=order(owner,clinic,dict(name="Коронка",quantity=2,price="200"),dict(name="Винир",quantity=1,price="600"))
    rates=dict(labor_cost_hour="0",equipment_cost_hour="0")
    # Actual minutes are equal. Planned 10/30 must still split each item's revenue 1:3.
    ready_one_off(owner,first,[dict(name="Моделирование",technician_id=tech.session()["id"],minutes=10,**rates),
        dict(name="Обработка",technician_id=other.session()["id"],minutes=30,**rates)])
    owner.request("order-cost-add",dict(id=first,category="contractor",name="Обжиг",actual="125"))
    second=order(owner,clinic,dict(name="Вкладка",quantity=1,price="700"))
    ready_one_off(owner,second,[dict(name="Обработка",assignee="Вне штата",minutes=10,**rates)])
    unbilled=order(owner,clinic,dict(name="Без счёта",quantity=1,price="999"))
    ready_one_off(owner,unbilled)
    period=dict(clinic=clinic,period=day[:7],orders=first+","+second)
    preview=owner.request("period-document-preview",**period)
    bill=owner.request("period-document-issue",dict(period,preview_hash=preview["preview_hash"]))["id"]
    owner.request("invoice-correction",dict(id=bill,order_id=second,direction="decrease",
        amount="50.03",reason="Уточнение цены"))
    before=report(owner,dates,clinic=clinic)
    totals=before["totals"]
    assert totals["orders"]==2 and totals["invoices"]==1 and totals["revenue"]==164997,totals
    assert totals["actual"]==12500 and totals["incomplete"]==0 and totals["profit"]==152497,totals
    assert by_name(before["works"])=={"Коронка":40000,"Винир":60000,"Вкладка":64997},before
    assert by_name(before["staff"])=={"Техник А":25000,"Техник Б":75000} and before["unassigned"]==64997,before
    assert before["cash"]==0 and before["previous"]["revenue"]==0
    owner.request("payment",dict(id=bill,amount="500.50",reference="Платёж за месяц"))
    owner.request("payment-refund",dict(id=bill,amount="20.01",reference="Возврат",reason="Частичный возврат"))
    after=report(owner,dates,clinic=clinic)
    assert after["cash"]==48049 and after["totals"]["profit"]==totals["profit"],after

    job=order(owner,unknown,dict(name="Коронка",quantity=1,price="100.01"))
    ready_one_off(owner,job)
    issue(owner,job)
    missing=report(owner,dates,clinic=unknown)
    assert missing["cash"]==0 and missing["unassigned"]==10001
    for row in (missing["totals"],*missing["rows"]):
        assert int(row["incomplete"])==1 and row["actual"] is None and row["profit"] is None and row["margin"] is None,row

    peer=new_lab("Вторая лаборатория",secret)
    foreign=peer.request("clinic",dict(name="Белая линия"))["id"]
    shared_operation(peer,foreign,secret,dates)
    peer.request("analytics",**dates,clinic=clinic,expect=404)
    owner.request("analytics",**dates,clinic=foreign,expect=404)
    overall=report(owner,{"from":yesterday,"to":day})
    assert {r["id"] for r in overall["rows"]}=={clinic,unknown}
    assert overall["totals"]["revenue"]==174998 and overall["cash"]==48049
    assert overall["totals"]["profit"] is None and overall["totals"]["margin"] is None
    assert by_name(overall["works"])=={"Коронка":50001,"Винир":60000,"Вкладка":64997}
    assert [(r["day"],int(r["revenue"])) for r in overall["daily"] if int(r["revenue"])]==[(day,174998)]
    empty=report(owner,{"from":yesterday,"to":yesterday})
    assert not empty["rows"] and empty["totals"]["actual"] is None and empty["cash"]==0
    print("PASS analytics: owner only, tenant and clinic scope, period, corrections, net receipts, missing costs, work and staff shares",flush=True)


if __name__=="__main__":
    main()
