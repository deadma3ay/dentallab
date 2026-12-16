"""Run against the isolated --standard-office or --queue-time API. All requests stay in the temporary cluster."""
import json
import os
import uuid
from datetime import datetime, timedelta, timezone
from urllib.parse import urlencode

from isolated_browser_client import button, choose, expect, launch, read_peer, session
from smoke import ready_one_off


class Fixture:
    def __init__(self, peer, role):
        self.peer=peer
        self.role=role
        response=self.request("session")
        self.csrf=response["csrf"]
        self.user=response["user"]

    def request(self, action, body=None, expect=200, **params):
        headers={} if body is None else {"content-type":"application/json","x-request-id":str(uuid.uuid4()),
            "x-csrf-token":self.csrf,"x-dental-workspace":self.user["id"],"x-dental-clock":str(self.user["zone_revision"])}
        args=dict(user=self.role,headers=headers,query=urlencode(dict(action=action,**params)),
            body=json.dumps(body) if body is not None else None)
        print(json.dumps(args),file=self.peer.stdin,flush=True)
        data=read_peer(self.peer)
        assert data["status"]==expect,(action,data["status"],data["body"][:180])
        return json.loads(data["body"])


def run(pw, peer, folder):
    fixture, visit, _, errors, browser = session(pw, peer)
    try:
        today=datetime.now(timezone(timedelta(hours=5))).date()
        dates={"from":str(today),"to":str(today)}
        owner=Fixture(peer,"email")
        technician=Fixture(peer,"technician")
        if not fixture.get("standard"):
            job=fixture["order"]
            task,=technician.request("production-queue",order=job)
            technician.request("production-finish",dict(id=task["id"],order_id=job))
            owner.request("production-quality",dict(order_id=job,checked=True))
            card=owner.request("journal",id=job)
            handoff=dict(id=job,item_ids=[i["id"] for i in card["items"]],recipient="Представитель",handed_on=str(today))
            owner.request("journal-handoff",handoff)
            owner.request("journal-payment",dict(id=job,amount="1000",received_on=str(today),reference="Оплата наряда"))
            initial=owner.request("analytics",**dates)
            assert initial["totals"]["charged"]==450000 and initial["totals"]["linked"]==100000
            details=dict(order=job,clinic=initial["rows"][0]["id"],received_on=str(today),amount="500",method="bank",
                         reference="Платёж клиники",note="",auto=True,lines=[],expected_balance=350000)
            plan=owner.request("receipt-plan",details)
            owner.request("receipt-confirm",dict(details,version=plan["version"]))
            data=owner.request("analytics",**dates)
            assert data["totals"]["invoices"]==0 and data["cash"]==150000 and data["totals"]["profit"] is None
            for line in (data["totals"],data["rows"][0],data["staff"][0],data["works"][0]):
                assert (line["charged"],line["linked"],line["revenue"])==(450000,150000,0),line
            assert data["staff"][0]["orders"]==data["works"][0]["charged_units"]==1
            assert sum(day["charged"] for day in data["daily"])==450000
            page=visit("email","analytics")
            expect(page.get_by_text("Начислено за работы",exact=True).first).to_be_visible()
            expect(page.locator(".analytics-top li")).to_have_count(1)
            button(page,"Техники").click()
            table=page.get_by_role("table",name="Техники")
            expect(table).to_contain_text(technician.user["name"])
            text="".join(table.inner_text().split())
            assert "4500₽" in text and "1500₽" in text,text
            for width in (1440,1024,390,320):
                page.set_viewport_size(dict(width=width,height=950))
                assert page.evaluate("document.documentElement.scrollWidth <= innerWidth+1"),width
                if width in (1440,390):
                    page.screenshot(path=folder/f"Dental-journal-analytics-{width}.png",full_page=True,animations="disabled")
            assert not errors,errors
            print("PASS analytics journal direct and allocated cash before invoices",flush=True)
            return
        assert fixture["standard"]
        technician.request("analytics",expect=403,**dates)
        Fixture(peer,"administrator").request("analytics",expect=403,**dates)
        owner.request("analytics",expect=422,**{"from":str(today),"to":str(today-timedelta(days=1))})
        before=owner.request("analytics",**dates)
        print("PASS analytics roles and period",flush=True)
        clinic=owner.request("clinic",dict(name="Северная клиника"))["id"]
        job=owner.request("new-order",dict(title="Коронки для отчёта",clinic=clinic,source="digital",priority="normal",
            due_on="2031-02-01",items=[dict(name="Цирконий",teeth="21",price="2500.50",quantity=2)]))["id"]
        ready_one_off(owner,job,[dict(name="Моделирование",minutes=20,technician_id=technician.user["id"],
            labor_cost_hour="600",equipment_cost_hour="300")])
        owner.request("order-cost-add",dict(id=job,category="contractor",name="Обжиг",actual="5100"))
        preview=owner.request("document-preview",id=job)
        bill=owner.request("issue",dict(id=job,kind="invoice",preview_hash=preview["preview_hash"]))["id"]
        owner.request("payment",dict(id=bill,amount="1500.50",reference="Платёж"))
        owner.request("payment-refund",dict(id=bill,amount="20.01",reference="Возврат",reason="Уточнение"))
        data=owner.request("analytics",clinic=clinic,**dates)
        t=data["totals"]
        assert t["revenue"]==500100 and data["cash"]==148049,t
        assert t["actual"]==525000 and t["profit"]==-24900 and t["loss"]==24900,t
        assert data["works"][0]["revenue"]==data["staff"][0]["revenue"]==t["revenue"] and not data["unassigned"]
        assert data["works"][0]["profit"]==-24900 and data["works"][0]["actual"]==525000
        assert t["linked"]==data["works"][0]["linked"]==data["staff"][0]["linked"]==150050,t
        assert t["active_orders"]==data["staff"][0]["orders"]==1
        assert data["staff"][0]["tasks"]==1 and data["staff"][0]["minutes"]==10,data["staff"]
        assert data["attention"][0]["id"]==job and len(data["daily"])==1
        assert owner.request("analytics",**dates)["totals"]["revenue"]==before["totals"]["revenue"]+500100
        print("PASS analytics invoice costs technician cash refund loss",flush=True)
        monthly=owner.request("clinic",dict(name="Сводный расчёт"))["id"]
        owner.request("clinic-billing",dict(id=monthly,mode="monthly"))
        jobs=[]
        for i in range(2):
            items=[dict(name="Коронка",price="250",quantity=2),dict(name="Винир",price="500",quantity=1)]
            job2=owner.request("new-order",dict(title="Сводный расчёт",clinic=monthly,source="digital",
                priority="normal",due_on="2031-02-01",items=items))["id"]
            steps=[dict(name="Моделирование",minutes=10,technician_id=technician.user["id"]),
                dict(name="Обработка",minutes=30,assignee="Исполнитель без профиля")]
            ready_one_off(owner,job2,steps)
            jobs.append(job2)
        period=dict(clinic=monthly,period=str(today)[:7],orders=",".join(jobs))
        preview=owner.request("period-document-preview",**period)
        invoice=owner.request("period-document-issue",dict(period,preview_hash=preview["preview_hash"]))["id"]
        owner.request("invoice-correction",dict(id=invoice,order_id=jobs[1],direction="decrease",
            amount="50.03",reason="Уточнение цены"))
        grouped=owner.request("analytics",clinic=monthly,**dates)
        base=owner.request("profitability",clinic=monthly,**dates)
        assert grouped["totals"]["invoices"]==1 and grouped["totals"]["orders"]==2
        assert grouped["totals"]["revenue"]==int(base["totals"]["revenue"])==194997
        assert grouped["totals"]["profit"] is None and grouped["totals"]["incomplete"]==2
        assert sum(r["revenue"] for r in grouped["works"])==194997
        contribution=grouped["staff"][0]["revenue"]
        assert abs(contribution-194997/4)<2 and contribution+grouped["unassigned"]==194997,grouped["staff"]
        print("PASS analytics shared invoice correction allocation and incomplete costs",flush=True)
        if os.getenv("DENTAL_ANALYTICS_API_ONLY"):
            return
        page=visit("email","analytics")
        expect(page.get_by_role("heading",name="Аналитика",exact=True)).to_be_visible()
        expect(page.get_by_role("link",name="Аналитика",exact=True).first).to_be_visible()
        panel=page.locator(".analytics-filter")
        periods=panel.get_by_role("group",name="Быстрый выбор периода")
        expect(periods.get_by_role("button")).to_have_text(["7 дней","30 дней","Этот месяц","Полгода","Год"])
        expect(periods.locator("[aria-pressed=true]")).to_have_text(["Этот месяц"])
        expect(button(panel,"Открыть календарь")).to_have_count(2)
        choose(page,"Клиника","Северная клиника")
        button(periods,"30 дней").click()
        expect(periods.locator("[aria-pressed=true]")).to_have_text(["30 дней"])
        expect(panel.get_by_role("combobox",name="Клиника")).to_have_value("Северная клиника")
        expect(panel.locator("input[name=clinic]")).to_have_value(str(clinic))
        expect(page.get_by_role("table",name="Клиники")).to_contain_text("Северная клиника")
        expect(page.get_by_role("region",name="Итоги за период")).to_contain_text("249")
        for width in (1920,1440,1024,390,320):
            page.set_viewport_size(dict(width=width,height=950))
            page.evaluate("()=>document.fonts.ready")
            assert page.evaluate("document.documentElement.scrollWidth <= innerWidth+1"),width
            expect(panel.get_by_role("link",name="Как считаем")).to_be_visible()
            assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),width
            panel.screenshot(path=folder/f"Dental-analytics-panel-{width}.png",animations="disabled")
            if width==390:
                assert periods.evaluate("el=>new Set(Array.from(el.children,b=>b.offsetTop)).size===1")
            if width==1920:
                assert panel.evaluate("""el=>{
                    const controls = el.querySelectorAll('.periods,[data-slot=input],button[type=submit],a')
                    const boxes = Array.from(controls,c=>c.getBoundingClientRect())
                    return boxes.length===6 && boxes.every((b,i)=>Math.abs(b.top-boxes[0].top)<1 &&
                        Math.abs(b.height-boxes[0].height)<1 && (!i||b.left>=boxes[i-1].right))
                }""")
            if width in (1440,390):
                page.screenshot(path=folder/f"Dental-analytics-{width}.png",full_page=True,animations="disabled")
        page.set_viewport_size(dict(width=1440,height=950))
        for tab, value in (("Техники",technician.user["name"]),("Работы","Цирконий"),("Потери и проверка","Северная клиника")):
            button(page,tab).click()
            expect(page.get_by_role("table",name=tab)).to_contain_text(value)
        page.get_by_role("table",name="Потери и проверка").get_by_role("link").first.click()
        expect(page.get_by_role("heading",name="Заказ №",exact=False).first).to_be_visible()
        page.get_by_role("link",name="Назад",exact=True).first.click()
        expect(page.get_by_role("table",name="Потери и проверка")).to_be_visible()
        button(page,"7 дней").click()
        expect(page.get_by_role("table",name="Потери и проверка")).to_be_visible()
        expect(page.locator(".analytics-bar")).to_have_count(7)
        page.get_by_label("С",exact=True).fill("01.01.2012")
        page.get_by_label("По",exact=True).fill("31.01.2012")
        expect(periods.locator("[aria-pressed=true]")).to_have_count(0)
        button(page,"Показать").click()
        expect(page.get_by_text("За этот период данных нет")).to_be_visible()
        button(periods,"Год").click()
        expect(page.get_by_role("table",name="Потери и проверка")).to_be_visible()
        for end,label,start in (("2024-12-16","Полгода","2024-06-17"),("2024-12-16","Год","2023-12-17"),
                                ("2024-08-31","Полгода","2024-03-01"),("2024-02-29","Год","2023-03-01"),
                                ("2024-04-07","7 дней","2024-04-01")):
            page.clock.set_fixed_time(datetime.fromisoformat(end+"T10:00:00+00:00"))
            page.reload()
            button(periods,label).click()
            expect(periods.locator("[aria-pressed=true]")).to_have_text([label])
            expect(panel.locator("input[name=from]")).to_have_value(start)
            expect(panel.locator("input[name=to]")).to_have_value(end)
            expect(panel.get_by_role("combobox",name="Клиника")).to_have_value("Северная клиника")
        assert not errors,errors
        print("PASS analytics browser",flush=True)
    finally:
        browser.close()


if __name__=="__main__":
    launch(run)
