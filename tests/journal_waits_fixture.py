"""Two real pending cases in the isolated browser test database."""
import os
import subprocess
import uuid
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo
from clarifications import prepare as ask
from journal_shift import setup
from production_lots import receive
from smoke import ORIGIN
from supply_roles import sign_in,invite


def prepare():
    assert ORIGIN=="https://dental.invalid"
    assert str(Path.cwd()).startswith("/tmp/dental-check-") and Path(os.environ["PGHOST"])==Path.cwd()/"socket"
    f=ask(setup())
    users={k:sign_in(f[k],f["password"]) for k in ("email","administrator","doctor","technician")}
    owner,admin,doctor=users["email"],users["administrator"],users["doctor"]
    _,store=invite(owner,"storekeeper",f["password"],uuid.uuid4().hex[:8])
    rule=dict(backup_id=owner.session()["id"],enabled=True,revision=0)
    owner.request("order-wait-rule",dict(rule,lead_id=admin.session()["id"],kind="question",minutes=60))
    owner.request("order-wait-rule",dict(rule,lead_id=store["id"],kind="stock",minutes=15))
    version=admin.request("journal",id=f["order"])["intake"]["version"]
    admin.request("order-clarify",dict(id=f["order"],recipient_id=doctor.session()["id"],
        question="Уточните, пожалуйста, параметры.",intake_version=version))
    material=owner.request("material",dict(name="Цирконий",sku="Z-20",unit="г"))["id"]
    step=dict(name="Обработка",technician_id=users["technician"].session()["id"],minutes=8,material_id=material,quantity="2.5")
    owner.request("production-template",dict(id=f["catalog"],steps=[step],
        production_revision=owner.request("catalog",id=f["catalog"])["production_revision"]))
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][1],catalog_id=f["catalog"])
    quote=owner.request("journal-quote",**scope)
    order=admin.request("journal-create",dict(scope,version=quote["version"],kind="single",branch=f["branch"],
        shade="A2",teeth=["12"],due_on=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat(),
        handover_mode="self",input_kinds=["digital"]))["id"]
    owner.request("production-source",dict(order_id=order,reference="SCAN-12"))
    receive(owner,material,"Первая","1","20")
    # Advance only the stock episode in this private, single-lab fixture.
    subprocess.run(["psql","-X","-q","-v","ON_ERROR_STOP=1","-d","baseline","-c","""
      UPDATE users SET name=CASE role WHEN 'owner' THEN 'Елена' WHEN 'administrator' THEN 'Анна' WHEN 'storekeeper' THEN 'Олег' ELSE name END;
      UPDATE order_waits SET opened_at=now()-interval '25 minutes',deadline=now()-interval '10 minutes'
          WHERE kind='stock' AND closed_at IS NULL;
      UPDATE notifications n SET deliver_at=w.deadline FROM order_waits w WHERE n.wait_id=w.id AND n.type='wait_backup_stock';
    """],check=True)
    assert owner.request("journal",wait="active")["count"]==2
    assert owner.request("journal",wait="mine")["rows"][0]["id"]==order
    return users,dict(order=order,question=f["order"],material=material)


def resolve_stock(owner,context):
    receive(owner,context["material"],"Вторая","1.5","20")
    assert not owner.request("journal",wait="mine")["count"]
