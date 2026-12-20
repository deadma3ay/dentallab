"""CLI peer for the browser checks. Uses a throwaway PG cluster with no TCP listener."""
import json
from pathlib import Path
import signal
import sys
import urllib.error
import urllib.request
from v3_blockers import ORIGIN, temporary_cluster


def send(data):
    print("BROWSER "+json.dumps(data,ensure_ascii=True),flush=True)


def exercise():
    from smoke import ORIGIN as application
    from journal_shift import setup
    from portal_pricing import configure
    from supply_roles import sign_in
    assert application==ORIGIN=="https://dental.invalid"
    routing=sys.argv[2:]==["--routing-scope"]
    waits=sys.argv[2:]==["--journal-waits"]
    row_actions=sys.argv[2:]==["--row-actions"]
    branch_visits=sys.argv[2:]==["--branch-visits"]
    if sys.argv[2:] in (["--clinic-scans"],["--clinic-scans-ordinary"]):
        from clinic_scans import fixture
        from journal_shift import toggle
        users,f=fixture()
        ordinary=sys.argv[2]=="--clinic-scans-ordinary"
        if ordinary:
            toggle(f["lab"],False)
        send({"due":f["due"],"ordinary":ordinary})
    elif sys.argv[2:]==["--stock-count"]:
        from stock_count_browser import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--stock-search"]:
        from stock_search_browser import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--delete-chat"]:
        from delete_chat_browser import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--card-stages"]:
        from card_stages_browser import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--price-register"]:
        from price_register_browser import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--project-stock"]:
        from project_stock import fixture
        users,context=fixture()
        send({"id":context["id"]})
    elif sys.argv[2:]==["--task-scans"]:
        from task_scans import fixture
        users,f=fixture()
        send(f)
    elif sys.argv[2:]==["--office-tags"]:
        from office_tags_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-repeat"]:
        from office_repeat_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-reference"]:
        from office_reference_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--journal-input"]:
        from journal_input_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-samples"]:
        from office_samples_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-tooth"]:
        from office_tooth_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-override"]:
        from office_override_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-pricing"]:
        from office_pricing_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-link"]:
        from office_link_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-input"]:
        from office_input_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-draft"]:
        from office_draft_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-intake"]:
        from office_intake_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-quantity"]:
        from office_quantity_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--ordinary-inquiry"]:
        from ordinary_inquiry import browser_fixture
        users,context=browser_fixture()
        send(context)
    elif sys.argv[2:]==["--mixed-dispatch"]:
        from journal_assignment_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--journal-scan"]:
        from journal_scan_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--scan-replacement"]:
        from scan_replacement_browser import fixture
        users,context=fixture()
        send(context)
    elif branch_visits:
        from branch_visits_browser import fixture,support
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--incoming-scans"]:
        from incoming_scans import fixture
        users,context=fixture()
        send({"ready":True})
    elif sys.argv[2:]==["--journal-request"]:
        from journal_request_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--journal-multi-draft"]:
        from journal_multi_draft_browser import fixture
        users,context=fixture()
        send(context)
    elif row_actions:
        from journal_row_actions_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--receipt-selection"]:
        from receipt_selection_browser import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--contract-work"]:
        from contract_work import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--manufacturing"]:
        from manufacturing import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:] in (["--standard-office"],["--order-entry"],["--office-print"]):
        context={"standard":True}
        from journal_shift import toggle
        f=setup()
        toggle(f["lab"],False)
        users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","technician")}
        owner=users["email"]
        for role in ("email","administrator"):
            assert not users[role].session().get("journal")
            users[role].request("journal",expect=403)
        for index,title in enumerate(["Коронки для теста","Заказ другой клиники"]):
            clinic=owner.request("clinic",dict(name=["Клиника «Орион»","Клиника «Север»"][index]))["id"]
            created=owner.request("new-order",dict(title=title,clinic=clinic,source="digital",priority="normal",
                due_on="2030-01-01",case_code="SYN-00"+str(index+1),doctor="Тестовый врач",
                items=[dict(name="Коронка",teeth="11, 12",material="Цирконий",shade="A2",quantity="2",price="1500.50")]))
            if sys.argv[2:]==["--office-print"]:
                params=dict(id=created["id"],kind="work_order")
                owner.request("document-preview",**params,copy="1",expect=409)
                if index==0:
                    owner.request("status",dict(id=created["id"],status="accepted"))
                    users["technician"].request("document-preview",**params,copy="1",expect=403)
                    preview=owner.request("document-preview",**params)
                    issued=owner.request("issue",dict(params,preview_hash=preview["preview_hash"],instructions="Проверить контактные точки"))
                    from base64 import b64encode
                    with owner.http.open(ORIGIN+"/api.php?action=pdf&id="+issued["id"],timeout=20) as response:
                        assert response.headers["Content-Type"]=="application/pdf"
                        context["pdf"]=b64encode(response.read()).decode("ascii")
                    context["code"]=preview["snapshot"]["case_code"]
                    assert preview["snapshot"]["clinic_reference"]=="SYN-001"
                    paper=owner.request("document-preview",**params,copy="1")
                    selected=[t["tooth"] for arch in paper["paper"]["arches"] for t in arch if t["selected"]]
                    assert sorted(selected)==[11,12] and paper["issued"]["revision"]==1
                    assert preview["snapshot"]["arches"]==paper["paper"]["arches"]
                    assert preview["snapshot"]["tag"]==paper["paper"]["tag"]==context["code"]
                    assert preview==owner.request("document-preview",**params)
        if sys.argv[2:]==["--order-entry"]:
            users["second"]=sign_in(f["email"],f["password"])
            job=owner.request("new-order",dict(title="Коронка для техника",clinic=f["clinic"],branch=f["branch"],source="digital",
                priority="normal",due_on="2030-01-03",doctor_id=f["doctors"][0],
                items=[dict(catalog_id=f["catalog"],teeth="21",shade="A2",quantity="1")]))
            owner.request("status",dict(id=job["id"],status="accepted"))
            owner.request("catalog-item",dict(name="Коронка прессованная",sku="TEST-CER",unit="шт.",price="3000",
                journal_kind="single",material="Керамика из прайса"))
            archived=owner.request("catalog-item",dict(name="Архив",sku="TEST-HIDE",unit="шт.",
                price="100",material="Скрытая проба"))
            owner.request("catalog-active",dict(id=archived["id"],active=False))
        send(context)
    elif sys.argv[2:]==["--reception"]:
        from reception_fixture import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--sample-split"]:
        from sample_split import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--lab-clock"]:
        from lab_clock import fixture
        users=fixture()
        send({"ready":True})
    elif sys.argv[2:]==["--month-selection"]:
        from month_selection import fixture
        users,context=fixture(3)
        send(context)
    elif sys.argv[2:]==["--finance-rights"]:
        from finance_rights import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--invoice-bank"]:
        from invoice_bank import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--owner-start"]:
        from owner_start import empty
        fresh=empty()
        f=setup()
        users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
        users["fresh"]=fresh
        from datetime import datetime
        from zoneinfo import ZoneInfo
        day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
        users["email"].request("journal-rate",dict(clinic=f["clinic"],doctor_id=f["doctors"][1],
            catalog_id=f["catalog"],valid_from=day,price="4200",revision=0))
        send({"ok":True})
    elif sys.argv[2:]==["--independent-handoff"]:
        from partial_handoff import stock_wait_fixture
        users,create=stock_wait_fixture(setup())
        send({"independent":create("self",True)})
    elif waits:
        from journal_waits_fixture import prepare,resolve_stock
        users,context=prepare()
        send({"stock":context["order"],"question":context["question"]})
    elif sys.argv[2:]==["--pickup-reply"]:
        from pickup_receipts import browser_fixture
        users=browser_fixture()
        send({"ok":True})
    elif sys.argv[2:]==["--legacy-lookup"]:
        from legacy_lookup import fixture
        users,context=fixture()
        send(context)
    elif sys.argv[2:] in (["--order-lookup"],["--journal-lookup"]):
        from order_lookup import fixture
        from journal_shift import toggle
        f=setup()
        users,context=fixture(f)
        if sys.argv[2]=="--journal-lookup": toggle(f["lab"],True)
        send(context)
    elif sys.argv[2:]==["--invoice-audit"]:
        from office_debt import fixture
        from datetime import datetime,timedelta
        from zoneinfo import ZoneInfo
        f=setup()
        users,context=fixture(f)
        colleague=sign_in(f["email"],f["password"])
        day=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().replace(day=1)-timedelta(days=1)).isoformat()
        colleague.request("payment",dict(id=context["doc"],amount="8000",reference="Внесено ранее"))
        send(dict(doc=context["doc"],day=day))
    elif sys.argv[2:]==["--office-debt"]:
        from office_debt import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--work-totals"]:
        from work_totals_browser import fixture, bill
        users,context=fixture(setup())
        send({"clinic":context["clinic"]})
    elif sys.argv[2:]==["--worker-history"]:
        from order_lookup import staff_fixture
        users,context=staff_fixture(setup())
        send(context)
    elif sys.argv[2:]==["--worker-lookup"]:
        from production_handover import prepare
        from production_dispatch import create
        from datetime import date, timedelta
        f=setup()
        owner,one,two,cmd=prepare(f)
        soon=create(f,owner,["21"],due=(date.fromisoformat(f["due"])-timedelta(days=1)).isoformat())
        users={"email":owner,"administrator":sign_in(f["administrator"],f["password"])}
        send(dict(current=f["order"],nearest=soon["id"]))
    elif sys.argv[2:]==["--quality-models"]:
        from quality_role import prepare, select
        from time import time
        f=setup()
        owner,admin,tech=prepare(f)
        select(admin,f["member"])
        users={"email":owner,"controller":admin,"technician":tech}
        private=Path("server/private").resolve()
        database=private/"signatures"
        database.mkdir()
        for name in ("main","daily"):
            (database/(name+".cvd")).write_bytes(
                f"ClamAV-VDB:TEST:51:1:90:hash:sig:builder:{int(time())-600}".encode().ljust(512)+b"fixture")
        (private/"cad-scanner.ini").write_text('binary="/usr/bin/true"\n'+
            "".join(f'{key}="{database}"\n' for key in ("certs","library_path","database")))
        send({"order":f["order"],"item":admin.request("quality-queue")["rows"][0]["id"]})
    elif sys.argv[2:]==["--office-inspect"]:
        from office_attention import ready_fixture
        users,context=ready_fixture(setup())
        send({"inspect":context["order"]})
    elif sys.argv[2:]==["--office-attention"]:
        from office_attention import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--legacy-delivery"]:
        from journal_shift import toggle
        from legacy_delivery_browser import fixture
        f=setup()
        toggle(f["lab"],False)
        users,context=fixture(f)
        send(context)
    elif sys.argv[2:]==["--office-readiness"]:
        from datetime import datetime, timedelta
        from zoneinfo import ZoneInfo
        from journal_shift import toggle
        from readiness import seed
        f=setup()
        owner,_=seed(f)
        toggle(f["lab"],False)
        today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()
        owner.request("journal-calendar-save",dict(enabled=True,qc=5,revision=0,roads=[],
            weekly=[dict(tech="",start="09:00",end="17:00",days=list(range(1,8)))],
            closures=[dict(tech="",**{"from":today.isoformat(),"until":today.isoformat()})]))
        material=owner.request("material",dict(name="Блок для коронки",sku="WAIT-M",unit="г",minimum="1",target="3"))["id"]
        supplier=owner.request("supplier",dict(name="Учебный поставщик",email="readiness@example.test"))["id"]
        owner.request("supplier-material",dict(supplier_id=supplier,material_id=material,supplier_sku="WAIT-M",
            preferred=True,unit_price="100"))
        batch=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
        owner.request("purchase-sent",dict(id=batch))
        supply=today+timedelta(days=3)
        owner.request("purchase-arrival",dict(id=batch,revision=0,expected_on=supply.isoformat(),note="Учебное подтверждение"))
        work=owner.request("catalog-item",dict(name="Коронка с поставкой",sku="WAIT-WORK",
            journal_kind="single",price="4500",unit="шт."))["id"]
        owner.request("production-template",dict(id=work,steps=[dict(name="Фрезеровка",minutes=10,
            technician_id=f["tech"],material_id=material,quantity="1")]))
        users={"email":owner,"administrator":sign_in(f["administrator"],f["password"])}
        send({"due":(today+timedelta(days=1)).isoformat(),"supply":supply.strftime("%d.%m.%Y")})
    elif sys.argv[2:]==["--order-removal"]:
        from journal_shift import toggle
        f=setup()
        toggle(f["lab"],False)
        users={role:sign_in(f[role],f["password"]) for role in ("email","administrator")}
        owner=users["email"]
        rows={}
        for key,title in (("mistake","Ошибка при вводе"),("work","Работа в производстве")):
            order=owner.request("new-order",dict(title=title, clinic=f["clinic"], branch=f["branch"],
                doctor_id=f["doctors"][0],source="digital",priority="normal",due_on="2031-02-01",
                items=[dict(catalog_id=f["catalog"],quantity=1,teeth="11",shade="A2")]))
            if key=="work":
                owner.request("status",dict(id=order["id"],status="accepted"))
            else:
                owner.request("order-cancel",dict(id=order["id"],reason="Создали по ошибке"))
            rows[key]=owner.request("order",id=order["id"])["number"]
        send(rows)
    elif sys.argv[2:]==["--last-reserve"]:
        from last_reserve import fixture,advance
        users,context=fixture()
        send(context)
    elif sys.argv[2:]==["--office-supply"]:
        from office_supply_browser import fixture,receive
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--task-help"]:
        from task_help import fixture
        users,context=fixture(setup())
        send(context)
    elif sys.argv[2:]==["--production-tags"]:
        from production_tags import shared_packages
        users,context=shared_packages(setup())
        send(context)
    elif sys.argv[2:]==["--queue-time"]:
        from queue_time import fixture
        f=setup()
        owner,tech,other,cmd=fixture(f)
        users={"email":owner,"technician":tech,"other":other}
        send({"order":f["order"]})
    elif sys.argv[2:]==["--delivery-point"]:
        from delivery_point import fixture
        f=fixture()
        users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
        send({k:f[k] for k in ("due","branch","other")})
    elif sys.argv[2:]==["--work-fields"]:
        from tariff_items import setup_tariff
        f=setup_tariff()
        users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","doctor")}
        send({k:f[k] for k in ("kit","due")})
    elif sys.argv[2:]==["--input-rules"]:
        from input_rules import browser_fixture
        f=browser_fixture()
        users={k:sign_in(f[k],f["password"]) for k in ("email","administrator")}
        send({k:f[k] for k in ("kit","due")})
    elif sys.argv[2:]==["--fdi-entry"]:
        f=configure(setup())
        owner=sign_in(f["email"],f["password"])
        owner.request("journal-rate",dict(clinic=f["clinic"],doctor_id=f["doctors"][1],catalog_id=f["catalog"],
            valid_from=f["day"],price="4200",revision=0))
        users={k:sign_in(f[k],f["password"]) for k in ("administrator","doctor")}
        send({"due":f["due"]})
    elif sys.argv[2:]==["--tariff-items"]:
        from tariff_items import setup_tariff
        f=setup_tariff()
        users={k:sign_in(f[k],f["password"]) for k in ("administrator","doctor")}
        send({"due":f["due"]})
    elif sys.argv[2:]==["--dispatcher"]:
        from dispatcher import setup_dispatcher
        owner,courier,planner,f=setup_dispatcher()
        users={"email":owner,"courier":courier,"planner":planner}
        send(f)
    elif sys.argv[2:]==["--routing-morning"]:
        from routing_morning import setup_morning
        owner,courier,f=setup_morning()
        users={"email":owner,"courier":courier}
        send(f)
    elif sys.argv[2:]==["--route-local"]:
        from route_local import fixture
        users,f=fixture()
        send(f)
    elif sys.argv[2:]==["--routing-load"]:
        from routing_load import setup_load
        owner,courier,f=setup_load()
        users={"email":owner,"courier":courier}
        send(f)
    elif routing:
        from routing_scope import setup_day, simulate
        owner,courier,f=setup_day()
        users={"email":owner,"courier":courier}
        send(f)
    else:
        f=configure(setup())
        users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","doctor")}
        send({k:f[k] for k in ("P-ZR","P-BR","due","clinic","branch","doctors")})
    for line in sys.stdin:
        if line.strip()=="exit":
            return
        signal.alarm(150)
        data=json.loads(line)
        if sys.argv[2:]==["--invoice-audit"] and data.get("simulation")=="pay":
            colleague.request("payment",dict(id=context["doc"],amount="500",reference="Второй сотрудник"))
            send({"paid":True})
            continue
        if sys.argv[2:]==["--work-totals"] and data.get("simulation")=="bill":
            bill(users,context)
            send({"billed":True})
            continue
        if branch_visits and "branch_action" in data:
            send(support(users,data["branch_action"],data["params"]))
            continue
        if row_actions and data.get("simulation") in ("read","finish","issue","revoke"):
            from journal_row_actions_browser import simulate as row_state
            send(row_state(users["email"],context,data["simulation"]))
            continue
        if waits and data.get("simulation")=="receive":
            resolve_stock(users["email"],context)
            send({"ready":True})
            continue
        if sys.argv[2:]==["--last-reserve"] and "simulation" in data:
            send(advance(users,context,data["simulation"]))
            continue
        if sys.argv[2:]==["--office-supply"] and data.get("simulation") in ("part","rest"):
            receive(users,context,data["simulation"])
            send({"ready":True})
            continue
        if routing and data.get("simulation")=="valid":
            simulate(owner,f)
            send({"ready":True})
            continue
        if routing and data.get("simulation") in ("lost","poll"):
            from routing_reconciliation import lose_receipt,result
            if data["simulation"]=="lost":
                lose_receipt(owner,f)
            else:
                job=owner.request("routing-calculation",date=f["date"])["calculation"]
                assert job["state"]=="provider_waiting" and job["usage"]["requests"]==1
                result(job["id"])
            send({"ready":True})
            continue
        user=users[data["user"]]
        from base64 import b64decode, b64encode
        body=b64decode(data["binary"]) if "binary" in data else data["body"].encode() if data.get("body") is not None else None
        headers={k:v for k,v in data["headers"].items()
            if k in ("x-request-id","x-csrf-token","x-dental-workspace","x-dental-clock","content-type")}
        url=ORIGIN+"/api.php?"+data["query"]
        req=urllib.request.Request(url,headers=headers,data=body)
        try:
            response=user.http.open(req,timeout=20)
        except urllib.error.HTTPError as error:
            response=error
        with response:
            if response.status==200 and response.headers.get("Content-Type","").split(";")[0]=="application/zip":
                send(dict(status=200,archive=b64encode(response.read()).decode("ascii")))
                continue
            if response.status==200 and response.headers.get("Content-Type","")=="application/octet-stream":
                send(dict(status=200,mesh=b64encode(response.read()).decode("ascii")))
                continue
            send(dict(status=response.status,body=response.read().decode("utf-8")))


def timeout(*_):
    raise TimeoutError("inactive test")


if __name__=="__main__":
    signal.signal(signal.SIGALRM,timeout)
    with temporary_cluster(Path(sys.argv[1])):
        try:
            signal.alarm(150)
            exercise()
        finally:
            signal.alarm(0)
