"""First-run settings and practice quotes, only in the disposable v3 cluster."""
from datetime import datetime
import os
import secrets
import subprocess
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from smoke import Client, ORIGIN, owner_token
from supply_roles import sign_in


def empty():
    assert ORIGIN=="https://dental.invalid" and os.environ["PGHOST"].startswith("/tmp/dental-check-")
    owner=Client()
    owner.register("Лаборатория Урал",owner_token(),secrets.token_urlsafe(24))
    lab=owner.session()["lab_id"]
    owner.request("journal-start",expect=403)
    toggle(lab,True)
    owner.session()
    state=owner.request("journal-start")
    assert state["clinics"]==[] and state["catalog_id"] is None and state["timezone"]=="Asia/Yekaterinburg"
    assert owner.request("journal")["first_order"]
    return owner


def snapshot():
    return subprocess.check_output(["php8.5","-r",'''
        $cfg=require "server/private/database.php";
        if (!str_contains($cfg["dsn"],"/tmp/dental-check-")) exit(2);
        $db=new PDO($cfg["dsn"],$cfg["user"],$cfg["password"]);
        foreach(explode(" ","labs orders order_items order_events journal_drafts requests stock_lots materials stock_movements stock_reservations purchase_orders production_tasks notifications logistics_requests documents order_charges payments") as $table)
            echo $table," ",$db->query("SELECT md5(coalesce(string_agg(t::text,',' ORDER BY t::text),'')) FROM $table t")->fetchColumn(),"\n";
    '''])


def exercise():
    other=empty()
    f=setup()
    owner,admin,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","technician")]
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner.request("settings",dict(bank_details="Тестовый банк"))
    owner.request("settings",dict(name="Новая лаборатория"))
    assert owner.request("settings")["bank_details"]=="Тестовый банк"
    item=f["catalog"]
    clinic=f["clinic"]
    state=owner.request("journal-start")
    assert state["name"]=="Новая лаборатория" and state["catalog_id"]==item
    assert len(state["clinics"])==1 and state["clinics"][0]["id"]==clinic
    assert state["clinics"][0]["doctor"] and state["clinics"][0]["branch"]
    assert other.request("journal-start")["clinics"]==[]
    new=owner.request("clinic",dict(name="Филиал на Севере"))["id"]
    wrong=owner.request("clinic-branch",dict(clinic=new,name="Север",address="Тестовая, 7"))["id"]
    assert not next(c for c in owner.request("journal-start")["clinics"] if c["id"]==new)["doctor"]
    assert "first_order" not in admin.request("journal")
    for actor in (admin,tech):
        actor.request("journal-start",expect=403)
        actor.request("journal-practice",{},expect=403)
    material=owner.request("material",dict(name="Цирконий",sku="ZRO",unit="г",minimum="0",target="0"))["id"]
    owner.request("stock-receipt",dict(material=material,quantity="1.25",unit_cost="100",note="Для проверки"))
    scope=dict(clinic=clinic,doctor_id=f["doctors"][0])
    quote=lambda: owner.request("journal-quote",**scope,catalog_id=item)
    old=quote()
    owner.request("production-template",dict(id=item,steps=[dict(name="Фрезеровка",minutes=12,material_id=material,quantity="0.5")]))
    work=dict(catalog_id=item,teeth=["11","12"],kind="single",input_kinds=["digital","digital"],shade="A2",version=old["version"])
    data=dict(**scope,branch=f["branch"],works=[work])
    owner.request("journal-practice",data,expect=409)
    work["version"]=quote()["version"]
    owner.request("journal-practice",dict(data,branch=wrong),expect=404)
    other.request("journal-practice",data,expect=404)
    owner.request("journal-practice",dict(data,works=[dict(work,teeth=["11","11"])]),expect=422)
    draft=owner.request("journal-draft-save",dict(body=dict(clinic=clinic,note="Рабочий черновик")))
    before=snapshot()
    preview=owner.request("journal-practice",dict(data,draft_revision=draft["revision"],price=1))
    assert preview==owner.request("journal-practice",data)
    assert preview["total"]==900000 and len(preview["tasks"])==2 and preview["minutes"]==24
    assert preview["materials"]==[dict(name="Цирконий",sku="ZRO",unit="г",required=1000,free=1250)]
    assert snapshot()==before and owner.request("journal-draft")["body"]["note"]=="Рабочий черновик"
    owner.request("journal-rate",dict(**scope,catalog_id=item,price="4200",valid_from=day,revision=0))
    owner.request("journal-practice",data,expect=409)
    work["version"]=quote()["version"]
    trial=owner.request("journal-practice",data)
    assert trial["total"]==840000 and all(line["source"]=="doctor" for line in trial["lines"])
    created=owner.request("journal-create",dict(data,handover_mode="self",due_on=day))
    assert created["total"]==trial["total"] and int(owner.request("journal",id=created["id"])["number"])==1
    assert "first_order" not in owner.request("journal")
    bridge=dict(work,kind="bridge",teeth=["14","15","16"],input_kinds=["physical"])
    preview=owner.request("journal-practice",dict(data,works=[bridge]))
    assert len(preview["tasks"])==1 and preview["minutes"]==36 and preview["total"]==1260000
    assert preview["materials"][0]["free"]==250 and preview["materials"][0]["required"]==1500
    print("PASS owner: 17 tables unchanged, draft preserved, first actual order #1, 9000 -> 8400, bridge 36 min")


if __name__=="__main__":
    exercise()
