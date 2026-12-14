import base64
import http.cookiejar
import json
import os
import re
import secrets
import socket
import struct
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zlib
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo


ORIGIN = os.environ.get("DENTAL_TEST_ORIGIN", "https://dental.localhost")

if os.environ.get("DENTAL_TEST_ADDRESS"):
    hostname = urllib.parse.urlsplit(ORIGIN).hostname
    resolve = socket.getaddrinfo

    def test_address(host, *args, **kwargs):
        return resolve(os.environ["DENTAL_TEST_ADDRESS"] if host == hostname else host, *args, **kwargs)

    socket.getaddrinfo = test_address


class Client:
    def __init__(self):
        self.http = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())
        )
        self.csrf = None

    def request(self, action, body=None, expect=200, key=None, **params):
        path = "/api.php?" + urllib.parse.urlencode(dict(action=action, **params))
        headers = {}
        payload = None
        if body is not None:
            headers = {
                "Content-Type": "application/json",
                "X-CSRF-Token": self.csrf or "",
                "X-Request-Id": key or str(uuid.uuid4()),
            }
            payload = json.dumps(body).encode()
        try:
            response = self.http.open(
                urllib.request.Request(ORIGIN + path, data=payload, headers=headers), timeout=12
            )
        except urllib.error.HTTPError as error:
            response = error
        with response:
            body = response.read()
            try:
                result = json.loads(body)
            except json.JSONDecodeError as error:
                raise AssertionError((action, response.status, response.headers.get("Content-Type"), body[:300])) from error
            assert response.status == expect, (action, expect, response.status, result)
            return result

    def session(self):
        session = self.request("session")
        self.csrf = session["csrf"]
        return session["user"]

    def fixture_bank(self):
        # Only call on a newly registered synthetic lab.
        assert self.session()["email"].endswith("@example.test")
        self.request("settings",dict(bank_name="Учебный банк",bik="000000000",
            bank_account="0"*19+"1",correspondent_account="0"*19+"2"))

    def register(self, label, token, password):
        assert self.session() is None
        email = f"synthetic-{secrets.token_hex(5)}@example.test"
        self.request("register", dict(token=token, email=email, password=password,
                                      lab=label, name=label))
        assert self.session()["email"] == email
        return email


def owner_token():
    return subprocess.check_output(["php8.5", "server/admin.php", "invite"], text=True).strip()


def check_money(actual, expected):
    assert int(actual) == expected, (actual, expected)


def has_notification(client, kind, reference):
    page = 1
    while True:
        notices = client.request("notifications", page=page)
        if any(row["type"] == kind and row["reference_id"] == reference for row in notices["rows"]):
            return True
        if page * 25 >= notices["total"]:
            return False
        page += 1


def sample_photo():
    def chunk(kind,data):
        return struct.pack(">I",len(data))+kind+data+struct.pack(">I",zlib.crc32(kind+data))
    return (b"\x89PNG\r\n\x1a\n"+chunk(b"IHDR",struct.pack(">IIBBBBB",2,1,8,2,0,0,0))+
            chunk(b"tEXt",b"Comment\x00fixture metadata")+chunk(b"IDAT",zlib.compress(b"\x00\x40\x80\xff\xff\x80\x40"))+
            chunk(b"IEND",b""))


def mesh_upload(client, order, name, contents, expect=200, series="", incoming_revision=None, draft_upload=None, clinic_upload=None):
    boundary="DentalBoundary"+uuid.uuid4().hex
    fields={"order":order}
    action="cad-upload"
    if draft_upload:
        action="office-draft-upload"
        fields={"draft_id":order,**draft_upload}
    if clinic_upload:
        action="clinic-scan-upload"
        fields={"draft_id":order,**clinic_upload}
    if incoming_revision:
        action="journal-scan-upload"
        fields={"incoming":order,"revision":incoming_revision}
    if series:
        fields["series"]=series
    body=b"".join((f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n').encode()
                  for key,value in fields.items())
    body+=(f'--{boundary}\r\nContent-Disposition: form-data; name="mesh"; filename="{name}"\r\n'
           'Content-Type: application/octet-stream\r\n\r\n').encode()+contents+f"\r\n--{boundary}--\r\n".encode()
    request=urllib.request.Request(ORIGIN+"/api.php?action="+action,data=body,headers={
        "Content-Type":"multipart/form-data; boundary="+boundary,"X-CSRF-Token":client.csrf})
    try:
        response=client.http.open(request,timeout=60)
    except urllib.error.HTTPError as error:
        response=error
    with response:
        result=json.load(response)
        assert response.status==expect, (response.status,expect,result)
        return result


def plan_one_off(client, order, steps=None):
    """Use the ordinary acceptance path for digital work without saved templates."""
    client.request("status",dict(id=order,status="accepted"))
    job=client.request("order",id=order)
    assert job["planned_production"] and all(i["production_state"]=="unplanned" for i in job["items"])
    client.request("production-source",dict(order_id=order,reference="QA-ORDINARY"))
    if steps is None:
        steps=[dict(name="Изготовление",assignee="QA техник",minutes=10)]
    for item in job["items"]:
        client.request("production-plan-position",dict(order_id=order,item_id=str(item["id"]),steps=steps))
    return client.request("order",id=order)["tasks"]


def ready_one_off(client, order, steps=None):
    for task in plan_one_off(client,order,steps):
        client.request("production-finish",dict(order_id=order,id=task["id"],minutes=10))
    client.request("production-quality",dict(order_id=order,checked=True))
    assert client.request("order",id=order)["status"]=="ready"


def deliver_ready_job(client, order, day):
    delivery=client.request("logistics-new",dict(order_id=order,kind="delivery",visit_date=day,
        window_from="10:00",window_to="11:00",address="Тестовая улица, 73",contact="QA получатель"))["id"]
    client.request("logistics-status",dict(id=delivery,status="scheduled",courier="QA курьер"))
    client.request("logistics-status",dict(id=delivery,status="on_way"))
    assert client.request("order",id=order)["status"]=="transferred"
    client.request("logistics-status",dict(id=delivery,status="completed"))
    assert client.request("order",id=order)["status"]=="delivered"


def verify_production_cycle(owner, clinic_user, due_on="2031-02-01"):
    suffix=uuid.uuid4().hex[:8]
    material=owner.request("material",dict(name="QA материал",sku="CYCLE-M-"+suffix,unit="г",minimum="0",target="0"))["id"]
    supplier=owner.request("supplier",dict(name="QA поставщик "+suffix,email="qa@example.test"))["id"]
    owner.request("supplier-material",dict(supplier_id=supplier,material_id=material,supplier_sku="CYCLE-"+suffix,preferred=True,unit_price="10"))
    items=[]
    for label in ("Моделирование","Фрезеровка"):
        catalog=owner.request("catalog-item",dict(name=label,sku=f"CYCLE-{len(items)}-{suffix}",unit="шт.",price="120",active=True))["id"]
        price=clinic_user.request("catalog",q=f"CYCLE-{len(items)}-{suffix}")["rows"][0]["price"]
        items.append(dict(catalog_id=catalog,catalog_price=price,quantity=1))
    operation=dict(name="QA операция",assignee="QA техник",minutes="10")
    owner.request("production-template",dict(id=items[0]["catalog_id"],steps=[operation]))
    order=clinic_user.request("new-order",dict(title="QA позиции "+suffix,source="digital",due_on=due_on,
        priority="urgent",items=items))["id"]
    visit=dict(order_id=order,kind="delivery",visit_date=due_on,window_from="10:00",window_to="11:00",
               address="Проверочная улица, 73",contact="QA получатель")
    legacy_visit=owner.request("logistics-new",visit)["id"]
    owner.request("status",dict(id=order,status="accepted"))
    unplanned=next(row for row in owner.request("production-unplanned") if row["id"]==order)
    assert int(unplanned["missing_templates"])==int(unplanned["unplanned_count"])==1
    owner.request("production-plan",dict(order_id=order),expect=409)
    owner.request("production-source",dict(order_id=order,reference="QA-"+suffix))
    plan=owner.request("order",id=order)
    assert plan["planned_production"] and plan["items"][1]["production_state"]=="unplanned"
    first,=plan["tasks"]
    first_id,second_id=str(first["item_id"]),str(plan["items"][1]["id"])
    first_quality=dict(order_id=order,item_id=first["item_id"],checked=True)
    second_quality=dict(order_id=order,item_id=second_id,checked=True)
    owner.request("production-quality",first_quality,expect=409)
    owner.request("production-finish",dict(order_id=order,id=first["id"],minutes=8))
    owner.request("production-quality",first_quality)
    owner.request("production-quality",first_quality,expect=409)
    owner.request("production-quality",second_quality,expect=409)
    progress=clinic_user.request("order",id=order)
    assert progress["status"]=="production"
    assert [item["production_state"] for item in progress["items"]]==["ready","unplanned"]
    assert order in {row["id"] for row in owner.request("production-unplanned")}
    snapshot=owner.request("order",id=order)
    assert snapshot["delivery_draft"] and [item["id"] for item in snapshot["delivery_positions"]]==[first_id]
    owner.request("logistics-new",visit,expect=409)
    owner.request("logistics-new",dict(visit,item_ids=[second_id]),expect=409)
    owner.request("logistics-new",dict(visit,item_ids=[first_id,first_id]),expect=409)
    clinic_user.request("logistics-new",dict(visit,item_ids=[first_id]),expect=403)
    delivery=owner.request("logistics-new",dict(visit,item_ids=[first_id]))["id"]
    assert [item["teeth"] for item in owner.request("logistics-item",id=delivery)["positions"]]==[snapshot["items"][0]["teeth"]]
    queued=clinic_user.request("order",id=order)
    assert queued["items"][0]["production_state"]=="delivery_scheduled" and "delivery_positions" not in queued
    owner.request("logistics-new",dict(visit,item_ids=[first_id]),expect=409)
    owner.request("logistics-status",dict(id=delivery,status="canceled"))
    assert owner.request("order",id=order)["delivery_draft"]["address"]==visit["address"]
    delivery=owner.request("logistics-new",dict(visit,item_ids=[first_id]))["id"]
    owner.request("logistics-status",dict(id=delivery,status="scheduled",courier="QA курьер"))
    owner.request("logistics-status",dict(id=delivery,status="on_way"))
    in_way=clinic_user.request("order",id=order)
    assert in_way["status"]=="production" and in_way["items"][0]["production_state"]=="transferred"
    owner.request("status",dict(id=order,status="canceled"),expect=409)
    owner.request("logistics-status",dict(id=delivery,status="completed"))
    received=clinic_user.request("order",id=order)
    assert received["status"]=="production" and received["items"][0]["production_state"]=="delivered"
    owner.request("document-preview",id=order,expect=409)
    custom_plan=dict(order_id=order,item_id=second_id,steps=[dict(operation,material_id=material,quantity="2")])
    clinic_user.request("production-plan-position",custom_plan,expect=403)
    owner.request("production-plan-position",dict(custom_plan,item_id=first_id),expect=409)
    owner.request("production-plan-position",custom_plan)
    owner.request("production-plan-position",custom_plan,expect=409)
    planned=owner.request("order",id=order)
    assert [item["production_state"] for item in planned["items"]]==["delivered","blocked"]
    assert planned["tasks"][0]["id"]==first["id"] and planned["tasks"][0]["finished_at"]
    second=planned["tasks"][1]
    assert order not in {row["id"] for row in owner.request("production-unplanned")}
    batch=owner.request("purchase-prepare",dict(supplier_id=supplier))["id"]
    purchase=owner.request("purchase-batch",id=batch)
    assert {row["id"]:int(row["missing"]) for row in purchase["waiting_orders"]}=={order:2000}
    line=purchase["items"][0]["id"]
    owner.request("purchase-sent",dict(id=batch))
    owner.request("supplier-invoice",dict(id=batch,invoice_number=suffix,invoice_date="2026-12-01",invoice_amount="20"))
    owner.request("purchase-paid",dict(id=batch,paid_on="2026-12-02",payment_reference=suffix))
    receipt=dict(id=batch,checked=True,quantities={line:"1"})
    owner.request("purchase-check",receipt)
    partial=owner.request("purchase-batch",id=batch)
    assert partial["status"]=="partial" and int(partial["waiting_orders"][0]["missing"])==1000
    allocation={"id":order,"number":int(snapshot["number"]),"quantity":1000}
    assert partial["receipts"][0]["lines"][0]["allocations"]==[allocation]
    owner.request("production-start",dict(order_id=order,id=second["id"]),expect=409)
    owner.request("purchase-check",receipt)
    completed=owner.request("purchase-batch",id=batch)
    assert completed["waiting_orders"]==[]
    assert len(completed["receipts"])==2
    assert all(part["lines"][0]["allocations"]==[allocation] for part in completed["receipts"])
    owner.request("production-start",dict(order_id=order,id=second["id"]))
    owner.request("production-finish",dict(order_id=order,id=second["id"],minutes=11,quantity="2"))
    assert owner.request("order",id=order)["status"]=="quality"
    owner.request("production-quality",second_quality)
    ready=owner.request("order",id=order)
    assert ready["status"]=="ready" and all(item["quality_checked_at"] for item in ready["items"])
    assert ready["delivery_draft"] and [item["id"] for item in ready["delivery_positions"]]==[second_id]
    assert [item["production_state"] for item in ready["items"]]==["delivered","ready"]
    owner.request("logistics-status",dict(id=legacy_visit,status="scheduled",courier="QA курьер"))
    owner.request("logistics-status",dict(id=legacy_visit,status="on_way"),expect=409)
    owner.request("logistics-status",dict(id=legacy_visit,status="canceled"))
    owner.request("logistics-new",dict(visit,item_ids=[first_id]),expect=409)
    final=owner.request("logistics-new",visit)["id"]
    owner.request("logistics-status",dict(id=final,status="scheduled",courier="QA курьер"))
    owner.request("logistics-status",dict(id=final,status="on_way"))
    assert owner.request("order",id=order)["status"]=="transferred"
    owner.request("logistics-status",dict(id=final,status="completed"))
    delivered=clinic_user.request("order",id=order)
    assert delivered["status"]=="delivered" and all(item["production_state"]=="delivered" for item in delivered["items"])
    print("OK: mixed production plans, per-position QA, checked partial receipts, separate shipments and final delivery")


def verify_accountant(owner,clinic_user,other,invoice,password):
    email=f"qa-accounting-{uuid.uuid4().hex[:12]}@example.test"
    original=owner.request("document",id=invoice)
    related=original["related"][0]["id"]
    clinic_user.request("invite-accountant",dict(email=email),expect=403)
    old=owner.request("invite-accountant",dict(email=email))["token"]
    pending=next(row for row in owner.request("accounting-staff")["invitations"] if row["email"]==email)
    assert "token" not in pending and "token_hash" not in pending
    other.request("accountant-invite-revoke",dict(id=pending["id"]),expect=404)
    owner.request("accountant-invite-revoke",dict(id=pending["id"]))

    accountant=Client()
    accountant.session()
    registration=dict(email=email,password=password,name="Проверочный бухгалтер")
    accountant.request("register",dict(registration,token=old),expect=403)
    token=owner.request("invite-accountant",dict(email=email.upper()))["token"]
    accountant.request("register",dict(registration,token=token,email="wrong-"+email),expect=403)
    accountant.request("register",dict(registration,token=token))
    account=accountant.session()
    assert account["role"]=="accountant" and account["clinic_id"] is None
    assert email not in {row["email"] for row in owner.request("accounting-staff")["invitations"]}
    assert all(row["kind"]=="invoice" for row in accountant.request("documents",finance="0",kind="act")["rows"])
    row=accountant.request("document",id=invoice)
    assert row["kind"]=="invoice" and row["related"]==[] and "doctor" not in row["snapshot"]
    with accountant.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="pdf",id=invoice)),timeout=15) as result:
        assert result.headers["Content-Type"]=="application/pdf" and result.read().startswith(b"%PDF-")
    accountant.request("document",id=related,expect=404)
    accountant.request("pdf",id=related,expect=404)
    for action in ("orders","clinics","settings","accounting-staff","billing-preparations","clinic-chat","purchase-workspace"):
        accountant.request(action,expect=403)
    for action in ("issue","document-revise","invite-accountant","supplier-paid"):
        accountant.request(action,{},expect=403)
    assert original["clinic_id"] in {row["id"] for row in accountant.request("finance-clinics")}
    today=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    assert accountant.request("reconciliation",**{"clinic":original["clinic_id"],"from":today,"to":today})["count"]>=1
    accountant.request("payment",dict(id=related,amount="1.00",reference="QA-OTHER-KIND"),expect=404)
    payment=dict(id=invoice,amount="1.00",reference="QA-ACCOUNT-"+uuid.uuid4().hex[:8])
    accountant.request("payment",payment)
    accountant.request("payment",payment)
    stored=[entry for entry in owner.request("document",id=invoice)["payments"] if entry["reference"]==payment["reference"]]
    assert len(stored)==1 and int(stored[0]["amount"])==100
    assert has_notification(owner,"payment",invoice)

    other.request("accountant-access",dict(id=account["id"],enabled=False),expect=404)
    owner.request("accountant-access",dict(id=account["id"],enabled=False))
    accountant.request("documents",expect=401)
    denied=Client()
    denied.session()
    denied.request("login",dict(email=email,password=password),expect=401)
    owner.request("accountant-access",dict(id=account["id"],enabled=True))
    accountant.request("documents",expect=401)
    assert accountant.session() is None
    accountant.request("login",dict(email=email,password=password))
    assert accountant.session()["role"]=="accountant"
    accountant.request("documents")
    print("OK: accountant invitation, restricted finance access, payment, revocation and new sign-in")


def main():
    password = secrets.token_urlsafe(27)
    owner = Client()
    assert owner.request("health") == {"ok": True}
    owner.request("orders", expect=401)
    owner.request("login", {"email": "unused@example.test", "password": "unsubmitted test string"}, expect=403)
    email = owner.register("Проверочная лаборатория", owner_token(), password)
    other = Client()
    other.register("Изолированная лаборатория", owner_token(), password)

    clinic_details = dict(name="Клиника «Орион»", inn="7712345678", kpp="770101001", ogrn="1234567890123",
                          address="Тестовая улица, 1", mailing_address="Тестовая улица, 2", email="clinic@example.test",
                          bank_name="Банк клиента", bik="044525225", bank_account="40702810000000000001",
                          correspondent_account="30101810000000000001", signer_name="Проверочный подписант")
    clinic = owner.request("clinic", clinic_details)["id"]
    owner.request("clinic", {"id":clinic, "phone":"+7 900 000-00-00"})
    assert next(row for row in owner.request("clinics") if row["id"] == clinic)["kpp"] == clinic_details["kpp"]
    clinic2 = owner.request("clinic", {"name": "Клиника «Север»"})["id"]
    other.request("clinic", {"id": clinic, "name": "Чужая карточка"}, expect=404)
    clinic_token = owner.request("invite", {"id": clinic})["token"]
    clinic_user = Client()
    clinic_email = clinic_user.register("Администратор Орион", clinic_token, password)
    clinic_user.request("clinics", expect=403)
    used = Client()
    used.session()
    used.request("register", dict(token=clinic_token, email="repeat@example.test",
                                  password=password, name="Повтор"), expect=403)

    doctor_data=dict(clinic=clinic,name="Врач тестового заказа",specialty="Ортопед")
    doctor=owner.request("clinic-doctor",doctor_data)["id"]
    another_doctor=owner.request("clinic-doctor",dict(doctor_data,clinic=clinic2))["id"]
    clinic_user.request("clinic-doctor",doctor_data,expect=403)
    clinic_user.request("clinic-doctors",clinic=clinic2,expect=404)
    other.request("clinic-doctors",clinic=clinic,expect=404)
    assert clinic_user.request("clinic-doctors")[0]["id"]==doctor

    draft = dict(title="Коронки для теста", clinic=clinic2, source="digital", priority="normal",
                 due_on="2030-01-01", case_code="SYN-001", doctor="Тестовый врач",
                 items=[dict(name="Коронка", teeth="11, 12", material="Цирконий", shade="A2", quantity="2", price="1500.50")])
    key = str(uuid.uuid4())
    order_draft=dict(draft,doctor_id=doctor)
    clinic_user.request("new-order",dict(draft,doctor_id=another_doctor),expect=404)
    order_id = clinic_user.request("new-order", order_draft, key=key)["id"]
    assert clinic_user.request("new-order", order_draft, key=key)["id"] == order_id
    clinic_user.request("new-order", dict(order_draft, title="Повтор с изменением"), key=key, expect=409)
    order = owner.request("order", id=order_id)
    assert order["clinic_id"] == clinic
    assert order["doctor"] == doctor_data["name"] and order["doctor_id"] == doctor
    owner.request("clinic-doctor",dict(doctor_data,id=doctor,name="Исправленное имя врача"))
    assert [row["id"] for row in clinic_user.request("orders",doctor_id=doctor)["rows"]]==[order_id]
    assert clinic_user.request("order",id=order_id)["doctor"]==doctor_data["name"]
    review=owner.request("clinic-doctor-review",clinic=clinic,id=doctor)
    owner.request("clinic-doctor-active",dict(clinic=clinic,id=doctor,active=False,review_work=True,version=review["version"]))
    assert clinic_user.request("clinic-doctors",all="1")==[]
    clinic_user.request("new-order",order_draft,expect=404)
    assert owner.request("clinic-doctors",clinic=clinic,all="1")[0]["active"] is False
    owner.request("clinic-doctor-active",dict(clinic=clinic,id=doctor,active=True))
    check_money(order["total"], 0)
    other.request("order", id=order_id, expect=404)
    secret_order = owner.request("new-order", dict(draft, title="Заказ другой клиники"))["id"]
    clinic_user.request("order", id=secret_order, expect=404)
    assert [row["id"] for row in clinic_user.request("orders")["rows"]] == [order_id]
    assert [row["id"] for row in owner.request("orders",clinic=clinic2)["rows"]]==[secret_order]
    clinic_user.request("orders",clinic=clinic2,expect=404)
    owner.request("message",dict(id=secret_order,body="Синтетическое сообщение второй клиники"))
    assert [row["id"] for row in owner.request("inbox",clinic=clinic2)]==[secret_order]
    assert owner.request("inbox",clinic=clinic)==[]
    clinic_user.request("inbox",clinic=clinic2,expect=404)
    other.request("clinic-overview",clinic=clinic,expect=404)
    clinic_user.request("clinic-overview",clinic=clinic,expect=403)
    clinic_user.request("documents",clinic=clinic2,expect=404)
    thread=dict(clinic=clinic,body="QA общий чат по работе лаборатории",order_number=order["number"])
    owner.request("clinic-chat-send",dict(thread,order_number=owner.request("order",id=secret_order)["number"]),expect=404)
    chat_key=str(uuid.uuid4())
    sent=owner.request("clinic-chat-send",thread,key=chat_key)
    assert owner.request("clinic-chat-send",thread,key=chat_key)==sent
    clinic_user.request("clinic-chat",clinic=clinic2,expect=404)
    other.request("clinic-chat",clinic=clinic,expect=404)
    thread_view=clinic_user.request("clinic-chat",q="лаборатории")
    assert len(thread_view["rows"])==1 and thread_view["unread"]==1
    assert thread_view["rows"][0]["order_id"]==order_id
    assert has_notification(clinic_user,"clinic_message",clinic)
    clinic_user.request("clinic-chat-read",dict(message_id=sent["id"]))
    assert clinic_user.request("clinic-chat")["unread"]==0
    clinic_user.request("notification-settings",dict(messages=False))
    owner.request("clinic-chat-send",dict(clinic=clinic,body="QA сообщение без уведомления"))
    assert clinic_user.request("clinic-chat")["unread"]==1
    assert not any(row["type"]=="clinic_message" for row in clinic_user.request("notifications",unread="1")["rows"])
    clinic_user.request("notification-settings",dict(messages=True))
    attachment=base64.b64encode(sample_photo()).decode()
    clinic_user.request("clinic-chat-send",dict(body="",photos=[]),expect=422)
    owner.request("clinic-chat-send",dict(clinic=clinic,body="QA некорректное фото",photos=["not base64"]),expect=422)
    attachment_message=owner.request("clinic-chat-send",dict(clinic=clinic,body="",photos=[attachment]))["id"]
    attachment_row=next(row for row in clinic_user.request("clinic-chat")["rows"] if row["id"]==attachment_message)
    chat_photo=attachment_row["photos"][0]
    assert attachment_row["body"]==""
    other.request("chat-photo",id=chat_photo,expect=404)
    with clinic_user.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="chat-photo",id=chat_photo)),timeout=15) as result:
        image=result.read()
        assert result.headers["Content-Type"]=="image/jpeg" and image.startswith(b"\xff\xd8") and b"fixture metadata" not in image
    owner.request("message",dict(id=secret_order,body="",photos=[attachment]))
    foreign_photo=owner.request("order",id=secret_order)["messages"][0]["photos"][0]
    clinic_user.request("chat-photo",id=foreign_photo,expect=404)

    price_data = dict(name="Каталожная коронка", sku="CAT-CROWN", unit="шт.", price="730.40", material="Цирконий")
    item = owner.request("catalog-item", price_data)["id"]
    assert clinic_user.request("catalog", q="cat-crown")["count"] == 1
    assert other.request("catalog", q="cat-crown")["count"] == 0
    linked_line = dict(catalog_id=item, catalog_price=73040, quantity=2, price="0.01")
    linked_order = clinic_user.request("new-order", dict(draft, title="Проверка каталога", case_code="CAT-001", items=[linked_line]))["id"]
    check_money(owner.request("order", id=linked_order)["total"], 146080)
    owner.request("catalog-item", dict(price_data, id=item, price="750.00"))
    clinic_user.request("order-catalog", dict(id=linked_order, items=[linked_line]), expect=409)
    clinic_user.request("order-catalog", dict(id=linked_order, items=[dict(linked_line, catalog_price=75000, quantity=1)]))
    owner.request("quote", dict(id=linked_order, prices=["1","1"]))
    check_money(owner.request("order", id=linked_order)["total"], 221080)
    owner.request("catalog-active", dict(id=item, active=False))
    assert clinic_user.request("catalog", q="cat-crown")["count"] == 0

    pickup = dict(kind="pickup", order_id=order_id, address="Тестовая улица, 1", contact="Тестовый контакт",
                  visit_date="2030-01-01", window_from="09:00", window_to="12:00")
    clinic_user.request("logistics-new", dict(pickup, window_to="08:00"), expect=422)
    dispatch = clinic_user.request("logistics-new", pickup)["id"]
    other.request("logistics-item", id=dispatch, expect=404)
    owner.request("logistics-status", dict(id=dispatch,status="scheduled",courier="Тестовый курьер"))
    owner.request("logistics-status", dict(id=dispatch,status="on_way"))
    owner.request("logistics-status", dict(id=dispatch,status="completed"), expect=409)
    owner.request("logistics-status", dict(id=dispatch,status="picked_up"))
    owner.request("logistics-status", dict(id=dispatch,status="completed"))
    assert len(clinic_user.request("logistics-item", id=dispatch)["events"]) == 5

    material_data = dict(name="Цирконий (тест)", sku="SYN-ZR", unit="г", minimum="2", target="4")
    assert ["г","Грамм (г)"] in owner.request("stock-units")
    owner.request("material", dict(material_data, unit=""), expect=422)
    owner.request("material", dict(material_data, unit="неизвестная единица"), expect=422)
    material = owner.request("material", material_data)["id"]
    assert owner.request("material", id=material)["unit"] == "г"
    clinic_user.request("stock", expect=403)
    other.request("material", id=material, expect=404)
    purchase = next(row for row in owner.request("purchases") if row["status"] == "draft")
    owner.request("purchase-order", dict(id=purchase["id"],supplier="Тестовый поставщик"))
    owner.request("purchase-receive", dict(id=purchase["id"],quantity="2.500"))
    owner.request("purchase-receive", dict(id=purchase["id"],quantity="1.501"), expect=409)
    owner.request("purchase-receive", dict(id=purchase["id"],quantity="1.500"))

    managed = owner.request("material", dict(material_data, sku="SYN-BATCH"))["id"]
    supplier = owner.request("supplier", dict(name="Проверочный поставщик", email="test@example.test"))["id"]
    owner.request("supplier-material", dict(supplier_id=supplier, material_id=managed,
                  supplier_sku="SYN-04", preferred=True, unit_price="15.50"))
    assert managed in {row["id"] for row in owner.request("purchase-workspace")["alerts"]}
    batch = owner.request("purchase-prepare", dict(supplier_id=supplier))["id"]
    owner.request("purchase-prepare", dict(supplier_id=supplier), expect=409)
    other.request("purchase-batch", id=batch, expect=404)
    clinic_user.request("purchase-batch", id=batch, expect=403)
    other.request("purchase-pdf",id=batch,expect=404)
    clinic_user.request("purchase-pdf",id=batch,expect=403)
    with owner.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="purchase-pdf",id=batch)),timeout=15) as result:
        assert result.headers["Content-Type"]=="application/pdf" and result.headers["Cache-Control"]=="no-store"
        assert re.search(r'dental-purchase-\d+-\d{4}-\d{2}-\d{2}\.pdf',result.headers["Content-Disposition"])
        purchase_pdf=result.read()
        assert purchase_pdf.startswith(b"%PDF-")
    prepared = owner.request("purchase-batch", id=batch)
    assert prepared["status"] == "prepared" and "SYN-04" in prepared["message"]
    check_money(prepared["amount"], 6200)
    line = prepared["items"][0]["id"]
    receive = dict(id=batch, checked=True, quantities={line:"1.25"},lots={line:dict(lot="Поставка A",expires_on="2030-07-01")})
    owner.request("purchase-check", receive, expect=409)
    owner.request("purchase-sent", dict(id=batch))
    supplier_invoice=dict(id=batch,invoice_number="TEST-4",invoice_date="2026-12-01",invoice_amount="62.00",
                          invoice_source="Тестовый счёт")
    attachment=dict(name="Счёт TEST-4.pdf",base64=base64.b64encode(purchase_pdf).decode("ascii"))
    owner.request("supplier-invoice",dict(supplier_invoice,attachment=dict(attachment,base64="YWJj")),expect=415)
    assert owner.request("purchase-batch",id=batch)["status"]=="sent"
    invoice_key=str(uuid.uuid4())
    owner.request("supplier-invoice",dict(supplier_invoice,attachment=attachment),key=invoice_key)
    owner.request("supplier-invoice",dict(supplier_invoice,attachment=attachment),key=invoice_key)
    assert owner.request("purchase-batch",id=batch)["invoice_file"]["original_name"]==attachment["name"]
    clinic_user.request("supplier-invoice-pdf",id=batch,expect=403)
    other.request("supplier-invoice-pdf",id=batch,expect=404)
    owner.request("supplier-invoice-attachment",dict(id=batch,attachment=attachment),expect=409)
    with owner.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="supplier-invoice-pdf",id=batch)),timeout=15) as result:
        assert result.headers["Content-Type"]=="application/pdf" and result.headers["Cache-Control"]=="no-store"
        assert re.search(r'dental-supplier-invoice-\d+-2026-12-01\.pdf',result.headers["Content-Disposition"])
        assert result.read()==purchase_pdf
    owner.request("purchase-paid", dict(id=batch, paid_on="2026-12-02", payment_reference="TEST-4"))
    owner.request("purchase-check", dict(receive, checked=False), expect=422)
    owner.request("purchase-check", receive)
    partial = owner.request("purchase-batch", id=batch)
    assert partial["status"] == "partial" and "2,75" in partial["discrepancy"]["body"]
    assert int(owner.request("material", id=managed)["stock"]) == 1250
    owner.request("purchase-check", dict(receive, quantities={line:"2.751"}), expect=409)
    final_receipt = dict(receive, quantities={line:"2.75"},lots={line:dict(lot="Поставка B",unit_cost="16.25")})
    receipt_key = str(uuid.uuid4())
    owner.request("purchase-check", final_receipt, key=receipt_key)
    owner.request("purchase-check", final_receipt, key=receipt_key)
    complete = owner.request("purchase-batch", id=batch)
    assert complete["status"] == "received" and len(complete["receipts"]) == 2
    batches=owner.request("material", id=managed)
    assert int(batches["stock"]) == 4000
    assert {row["label"]:(int(row["quantity"]),int(row["unit_cost"]),row["batch_id"]) for row in batches["lots"]} == {
        "Поставка A":(1250,1550,batch),"Поставка B":(2750,1625,batch),
    }
    lot = next(row for row in batches["lots"] if row["label"]=="Поставка A")
    audit = dict(material=managed,lot_id=lot["id"],expected_remaining=1250,kind="count",quantity="1.50",reason="Пересчёт")
    clinic_user.request("stock-lot-audit",audit,expect=403)
    other.request("stock-lot-audit",audit,expect=404)
    audit_key=str(uuid.uuid4())
    added=owner.request("stock-lot-audit",audit,key=audit_key)
    assert owner.request("stock-lot-audit",audit,key=audit_key)==added
    owner.request("stock-lot-audit",audit,expect=409)
    reverse=dict(audit,kind="reverse",audit_id=added["id"],expected_remaining=1500,reason="Исправление пересчёта")
    owner.request("stock-lot-audit",reverse)
    claim=dict(audit,kind="supplier_return",quantity="0.25",reason="Возврат по претензии")
    owner.request("stock-lot-audit",claim,expect=422)
    current=next(v for v in owner.request("material",id=managed)["lots"] if v["id"]==lot["id"])
    returned=owner.request("stock-lot-audit",dict(claim,return_number="ТВ-4",expected_movement=current["last_movement"]))
    supplier_return=owner.request("material",id=managed)["lot_audits"][0]
    assert supplier_return["supplier_id"]==supplier and int(supplier_return["after_quantity"])==1000
    pending_return,=owner.request("purchase-batch",id=batch)["returns"]
    assert pending_return["return_number"]=="ТВ-4" and pending_return["status"]=="pending"
    assert pending_return["waybill_number"] is None
    owner.request("stock-lot-audit",dict(reverse,audit_id=returned["id"],expected_remaining=1000))
    assert owner.request("purchase-batch",id=batch)["returns"][0]["status"]=="reversed"
    count_same=owner.request("stock-lot-audit",dict(audit,quantity="1.25"))
    assert count_same["movement_id"] is None
    assert int(owner.request("material",id=managed)["stock"])==4000

    owner.request("status", {"id":order_id, "status":"ready"}, expect=409)
    clinic_user.request("status", {"id":order_id, "status":"accepted"}, expect=403)
    owner.request("quote", {"id":order_id, "prices":["1500.50"]})
    steps=[dict(name="CAD",minutes=10,assignee="QA техник",billing_included=False,billing_unit="minute",
                billing_rate="30",material_id=material,quantity="2"),
           dict(name="Финишная обработка",minutes=1,assignee="QA техник")]
    def reserve(order):
        return plan_one_off(owner,order,steps)
    with ThreadPoolExecutor(max_workers=2) as pool:
        list(pool.map(reserve, (order_id, secret_order)))
    assert sorted(int(owner.request("order",id=j)["tasks"][0]["reserved_quantity"])
                  for j in (order_id,secret_order))==[0,4000]
    owner.request("status", {"id":secret_order, "status":"canceled"})
    cad,final=owner.request("order",id=order_id)["tasks"]
    assert int(cad["reserved_quantity"])==4000
    owner.request("stock-reserve",dict(id=order_id,material=material,quantity="4"),expect=409)
    owner.request("quote", {"id":order_id, "prices":["1"]}, expect=409)
    key = str(uuid.uuid4())
    consumption = dict(order_id=order_id,id=cad["id"],minutes=20,quantity="0.250")
    owner.request("production-finish",consumption,key=key)
    owner.request("production-finish",consumption,key=key)
    timer=dict(order_id=order_id,id=final["id"])
    timer_key=str(uuid.uuid4())
    owner.request("production-start",timer,key=timer_key)
    started=owner.request("order",id=order_id)["tasks"][1]["started_at"]
    owner.request("production-start",timer,key=timer_key)
    assert started and owner.request("order",id=order_id)["tasks"][1]["started_at"]==started
    owner.request("production-quality",dict(order_id=order_id,checked=True),expect=409)
    owner.request("status", {"id":order_id, "status":"ready"}, expect=409)
    owner.request("production-finish",timer)
    assert owner.request("order",id=order_id)["tasks"][1]["finished_at"]
    owner.request("production-quality",dict(order_id=order_id,checked=True))
    stock = owner.request("material", id=material)
    assert int(stock["stock"]) == 3750 and int(stock["reserved"]) == 0
    consume = [row for row in stock["movements"] if row["kind"] == "consume"]
    assert len(consume) == 1 and consume[0]["order_id"] == order_id and consume[0]["clinic"] == "Клиника «Орион»"
    assert consume[0]["order_title"] == "Коронки для теста" and consume[0]["note"] == "CAD"
    clinic_user.request("message", {"id":order_id,"body":"Проверка общей переписки"})
    assert owner.request("inbox")[0]["id"] == order_id and clinic_user.request("inbox")[0]["id"] == order_id
    assert not other.request("inbox")
    order = owner.request("order", id=order_id)
    check_money(order["total"], 360100)
    assert len(order["operations"]) == 2 and order["messages"][0]["body"]
    assert [event["status"] for event in order["history"]]==["ready","quality","production","accepted","new"]
    assert owner.request("orders", q="sYn-001", status="ready")["count"] == 1

    lab_details = dict(name="Проверочная лаборатория", legal_name="ООО «Проверочная лаборатория»", inn="6600000000",
                       kpp="660001001", ogrn="1111111111111", address="Тестовый адрес лаборатории",
                       bank_name="Банк лаборатории", bank_account="40702810000000000002", bik="044525226",
                       correspondent_account="30101810000000000002", signer_name="Тестовый директор",
                       signer_position="Директор", signer_authority="Устав")
    owner.request("settings", lab_details)
    assert owner.request("settings")["bank_account"] == lab_details["bank_account"]
    preview = owner.request("document-preview", id=order_id)
    check_money(preview["total"], 360100)
    assert len(preview["preview_hash"]) == 64
    assert preview["snapshot"]["seller"]["correspondent_account"] == lab_details["correspondent_account"]
    assert preview["snapshot"]["client"]["kpp"] == clinic_details["kpp"]
    clinic_user.request("document-preview", id=order_id, expect=403)
    issue = dict(id=order_id, kind="invoice", with_act=True, with_detail=True,
                 preview_hash=preview["preview_hash"], pay_due_on="2030-01-01")
    owner.request("settings", {"name":"Проверочная лаборатория","legal_name":"Временные реквизиты"})
    owner.request("issue", issue, expect=409)
    owner.request("settings", lab_details)
    issued = owner.request("issue", issue)
    invoice = issued["id"]
    assert owner.request("issue", issue) == issued
    for kind, document_id in issued["documents"].items():
        assert owner.request("issue", dict(id=order_id,kind=kind))["id"] == document_id
        check_money(clinic_user.request("document", id=document_id)["total"], 360100)
        assert len(clinic_user.request("document", id=document_id)["related"]) == 2
    assert owner.request("document", id=invoice)["pay_due_on"] == "2030-01-01"
    other.request("document", id=invoice, expect=404)
    owner.request("settings", {"name":"Проверочная лаборатория","legal_name":"Новые реквизиты"})
    saved_snapshot = owner.request("document", id=invoice)["snapshot"]
    assert saved_snapshot["seller"]["legal_name"] == lab_details["legal_name"]
    assert saved_snapshot["seller"]["signer_authority"] == "Устав"
    assert saved_snapshot["client"]["mailing_address"] == clinic_details["mailing_address"]

    payment = dict(id=invoice, amount="1100.00", reference="TEST-001")
    clinic_user.request("payment", payment, expect=403)
    owner.request("payment", payment)
    owner.request("payment", payment)
    owner.request("payment", dict(payment, amount="1.00"), expect=409)
    owner.request("payment", dict(payment, amount="2501.01", reference="TEST-002"), expect=422)
    payments = owner.request("document", id=invoice)["payments"]
    assert len(payments) == 1
    check_money(payments[0]["amount"], 110000)
    totals = owner.request("documents", finance="1")["totals"]
    check_money(totals["total"], 360100)
    check_money(totals["paid"], 110000)
    assert owner.request("documents", kind="invoice", payment="partial", period="year", q="3601.00")["count"] == 1
    assert owner.request("documents", kind="invoice", payment="paid")["count"] == 0
    assert owner.request("documents", kind="act", payment="none")["count"] == 1
    assert owner.request("documents", to="2000-01-01")["count"] == 0
    with clinic_user.http.open(ORIGIN + "/api.php?" + urllib.parse.urlencode(dict(action="pdf", id=invoice)), timeout=12) as response:
        pdf = response.read()
        assert response.headers["Content-Type"] == "application/pdf" and pdf.startswith(b"%PDF-")
        assert 'filename="dental-invoice-' in response.headers["Content-Disposition"]
    other.request("pdf", id=invoice, expect=404)
    original = owner.request("document", id=invoice)
    lines = [dict(original_index=index, name=row["name"], sku=row.get("sku",""), unit=row["unit"],
                  price=f'{row["unit_price"]/100:.2f}', quantity=row["quantity"])
             for index,row in enumerate(original["snapshot"]["items"])]
    revision = dict(id=invoice, revision=original["revision"], items=lines, delivery="100.00",
                    issued_on="2026-12-01", conditions="Условия после редактирования")
    clinic_user.request("document-revise", revision, expect=403)
    updated = owner.request("document-revise", revision)
    owner.request("document-revise", revision, expect=409)
    for kind, document_id in issued["documents"].items():
        revised = clinic_user.request("document", id=document_id)
        assert revised["revision"] == updated["revision"]
        check_money(revised["total"], 370100)
        check_money(clinic_user.request("document", id=document_id, version=original["revision"])["total"], 360100)
    owner.request("document-revise", dict(revision, revision=updated["revision"], discount="100"), expect=409)
    edited_order=owner.request("order",id=order_id)
    check_money(edited_order["total"],360100)
    check_money(edited_order["invoice_total"],370100)
    assert edited_order["invoice_id"] == invoice
    assert edited_order["invoice_breakdown"] == dict(base=360100,discount_rate=0,discount=0,delivery=10000)
    settlement_zone=ZoneInfo("Asia/Yekaterinburg")
    settlement={"clinic":clinic,"from":datetime.fromisoformat(original["created_at"]).astimezone(settlement_zone).date().isoformat(),
        "to":datetime.now(settlement_zone).date().isoformat()}
    clinic_user.request("reconciliation",expect=403,**settlement)
    other.request("reconciliation-pdf",expect=404,**settlement)
    reconciliation=owner.request("reconciliation",**settlement)
    for field,cents in dict(opening=0,charged=370100,paid=110000,closing=260100).items():
        check_money(reconciliation[field],cents)
    assert [row["kind"] for row in reconciliation["rows"]]==["invoice","payment","revision"]
    with owner.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="reconciliation-pdf",**settlement)),timeout=15) as result:
        assert result.headers["Content-Type"]=="application/pdf"
        assert result.read().startswith(b"%PDF-")
    deliver_ready_job(owner,order_id,"2030-01-01")
    owner.request("status", {"id":order_id, "status":"closed"})
    assert owner.request("order", id=order_id)["status"] == "closed"

    planned_stock = owner.request("material", dict(material_data, sku="PROD-ZR", minimum="0", target="0"))["id"]
    planned_item = owner.request("catalog-item", dict(price_data, sku="PROD-CROWN"))["id"]
    planned_line = dict(catalog_id=planned_item, catalog_price=73040, quantity=2)
    legacy = clinic_user.request("new-order", dict(draft, items=[planned_line]))["id"]
    owner.request("status", dict(id=legacy, status="accepted"))
    assert int(next(row for row in owner.request("production-unplanned") if row["id"] == legacy)["missing_templates"]) == 1
    assert legacy not in {row["id"] for row in other.request("production-unplanned")}
    clinic_user.request("production-unplanned", expect=403)
    owner.request("production-plan", dict(order_id=legacy), expect=409)
    template = dict(id=planned_item, steps=[
        dict(name="Моделирование", assignee="Техник А", minutes="10"),
        dict(name="Фрезеровка", assignee="Техник Б", minutes="15", material_id=planned_stock, quantity="1.25")])
    clinic_user.request("production-template", template, expect=403)
    owner.request("production-template", template)
    assert int(next(row for row in owner.request("production-unplanned") if row["id"] == legacy)["missing_templates"]) == 0
    planned = clinic_user.request("new-order", dict(draft, items=[planned_line], priority="urgent"))["id"]
    owner.request("status", dict(id=planned, status="accepted"))
    plan = owner.request("order", id=planned)
    assert plan["planned_production"] and len(plan["tasks"]) == 2
    assert plan["items"][0]["production_state"] == "blocked"
    design, milling = plan["tasks"]
    assert int(design["planned_minutes"]) == 20
    assert int(milling["required_quantity"]) == 2500 and int(milling["reserved_quantity"]) == 0
    owner.request("status", dict(id=planned, status="production"), expect=409)
    owner.request("production-start", dict(order_id=planned,id=design["id"]), expect=409)
    owner.request("production-source", dict(order_id=planned,reference="SYN-CAD-001"))
    owner.request("production-start", dict(order_id=planned,id=milling["id"]), expect=409)
    technician_token = owner.request("invite-technician", {})["token"]
    technician = Client()
    technician.register("Техник А", technician_token, password)
    assert technician.session()["role"] == "technician"
    technician.request("order", id=planned, expect=403)
    technician.request("production-quality", dict(order_id=planned,checked=True), expect=403)
    assert not technician.request("production-queue")
    technician_id = owner.request("technicians")[0]["id"]
    other.request("production-assign", dict(order_id=planned,id=design["id"],technician_id=technician_id), expect=404)
    owner.request("production-assign", dict(order_id=planned,id=design["id"],technician_id=technician_id))
    assert [task["id"] for task in technician.request("production-queue")] == [design["id"]]
    with_technician = dict(template, steps=[dict(template["steps"][0], technician_id=technician_id)])
    owner.request("production-template", dict(with_technician, steps=[dict(template["steps"][0], technician_id=clinic_user.session()["id"])]), expect=404)
    owner.request("production-template", with_technician)
    owner.request("production-plan", dict(order_id=legacy))
    owner.request("production-plan", dict(order_id=legacy), expect=409)
    assert legacy not in {row["id"] for row in owner.request("production-unplanned")}
    assert any(task["order_id"] == legacy and task["technician_id"] == technician_id for task in technician.request("production-queue"))
    assert has_notification(technician, "task", legacy)
    owner.request("status", dict(id=legacy,status="canceled"))
    technician.request("production-start", dict(order_id=planned,id=milling["id"]), expect=404)
    technician.request("production-start", dict(order_id=planned,id=design["id"]))
    technician.request("production-finish", dict(order_id=planned,id=design["id"]))
    assert not technician.request("production-queue",order=planned)
    owner.request("production-assign",dict(order_id=planned,id=milling["id"],technician_id=technician_id))
    owner.request("production-start", dict(order_id=planned,id=milling["id"]), expect=409)
    owner.request("production-quality", dict(order_id=planned,item_id=plan["items"][0]["id"],checked=True), expect=409)
    owner.request("supplier-material", dict(supplier_id=supplier, material_id=planned_stock,
                  supplier_sku="SYN-PROD", preferred=True, unit_price="10"))
    alert=next(row for row in owner.request("purchase-workspace")["alerts"] if row["id"]==planned_stock)
    assert int(alert["production_deficit"]) == 2500
    shortage_batch = owner.request("purchase-prepare", dict(supplier_id=supplier))["id"]
    waiting = owner.request("purchase-batch", id=shortage_batch)["waiting_orders"]
    assert waiting[0]["id"] == planned and int(waiting[0]["missing"]) == 2500
    clinic_user.request("stock-expiry-policy", dict(material=planned_stock,block_expired=True), expect=403)
    owner.request("stock-expiry-policy", dict(material=planned_stock,block_expired=True))
    owner.request("stock-receipt", dict(material=planned_stock,quantity="5",note="Просрочка",
                  lot="Просроченная",expires_on="2020-01-01",unit_cost="1"))
    owner.request("production-start", dict(order_id=planned,id=milling["id"]), expect=409)
    owner.request("stock-receipt", dict(material=planned_stock,quantity="1.75",note="Проверочный приход",
                  lot="Поздняя",expires_on="2090-02-01",unit_cost="120"))
    assert not has_notification(technician,"task_material_reserved",planned)
    owner.request("production-start", dict(order_id=planned,id=milling["id"]), expect=409)
    final_arrival=dict(material=planned_stock,quantity="0.75",note="Проверочный приход",
                       lot="Ближайшая",expires_on="2090-01-01",unit_cost="80")
    arrival_key=str(uuid.uuid4())
    owner.request("stock-receipt",final_arrival,key=arrival_key)
    owner.request("stock-receipt",final_arrival,key=arrival_key)
    notices=[row for row in technician.request("notifications")["rows"]
             if row["type"]=="task_material_reserved" and row["reference_id"]==planned]
    assert len(notices)==1 and notices[0]["target"]=="production" and notices[0]["reference_label"]==f"Заказ № {plan['number']}"
    assert not has_notification(clinic_user,"task_material_reserved",planned)
    assert not technician.request("production-queue",order=legacy)
    queue=technician.request("production-queue",order=planned)
    assert len(queue)==1 and queue[0]["id"]==milling["id"] and int(queue[0]["reserved_quantity"])==2500
    assert owner.request("purchase-batch", id=shortage_batch)["waiting_orders"] == []
    owner.request("production-start", dict(order_id=planned,id=milling["id"]))
    finish=dict(order_id=planned,id=milling["id"],minutes=8,quantity="2.25")
    finish_key=str(uuid.uuid4())
    owner.request("production-finish", finish, key=finish_key)
    owner.request("production-finish", finish, key=finish_key)
    finished=owner.request("order", id=planned)
    assert finished["status"] == "quality"
    assert int(finished["material_costs"][0]["known_cost"]) == 24000
    assert int(finished["material_costs"][0]["unknown_quantity"]) == 0
    assert "material_costs" not in clinic_user.request("order",id=planned)
    inventory=owner.request("material", id=planned_stock)
    assert int(inventory["stock"]) == 5250 and int(inventory["expired_quantity"]) == 5000
    consumption=next(row for row in inventory["movements"] if row["kind"]=="consume")
    assert {lot["label"]:int(lot["quantity"]) for lot in consumption["lots"]} == {"Ближайшая":750,"Поздняя":1500}
    owner.request("clinic-billing",dict(id=clinic,mode="per_order"))
    clinic_user.request("billing-preparations",expect=403)
    owner.request("production-quality", dict(order_id=planned,item_id=plan["items"][0]["id"],checked=True))
    ready = owner.request("order", id=planned)
    assert ready["status"] == "ready" and ready["delivery_draft"]["address"] == clinic_details["mailing_address"]
    assert ready["items"][0]["production_state"] == "ready"
    assert "delivery_draft" not in clinic_user.request("order", id=planned)
    delivery = owner.request("logistics-new", dict(pickup, kind="delivery", order_id=planned))["id"]
    assert owner.request("order", id=planned)["delivery_draft"] is None
    owner.request("logistics-status", dict(id=delivery,status="canceled"))
    restored=owner.request("order", id=planned)
    assert restored["status"]=="ready" and restored["delivery_draft"]["address"]==pickup["address"]
    delivery = owner.request("logistics-new", dict(pickup, kind="delivery", order_id=planned))["id"]
    owner.request("logistics-status", dict(id=delivery,status="scheduled",courier="Тестовый курьер"))
    owner.request("logistics-status", dict(id=delivery,status="on_way"))
    transferred=owner.request("order", id=planned)
    assert transferred["status"] == "transferred" and transferred["items"][0]["production_state"] == "transferred"
    owner.request("logistics-status", dict(id=delivery,status="failed",note="Клиника попросила перенести визит"))
    owner.request("logistics-status", dict(id=delivery,status="canceled"),expect=409)
    held=owner.request("logistics-item",id=delivery)["shipments"]
    assert held and all(package["state"]=="courier" for package in held)
    owner.request("logistics-shipment-return",dict(id=delivery,shipment_ids=[package["id"] for package in held]))
    owner.request("logistics-status", dict(id=delivery,status="canceled"))
    restored=owner.request("order", id=planned)
    assert restored["status"]=="transferred" and restored["delivery_draft"]["contact"]==pickup["contact"]
    delivery = owner.request("logistics-new", dict(pickup, kind="delivery", order_id=planned))["id"]
    owner.request("logistics-status", dict(id=delivery,status="scheduled",courier="Тестовый курьер"))
    owner.request("logistics-status", dict(id=delivery,status="on_way"))
    owner.request("logistics-status", dict(id=delivery,status="completed"))
    delivered=clinic_user.request("order", id=planned)
    assert delivered["status"] == "delivered" and delivered["items"][0]["production_state"] == "delivered"
    planned_preview=owner.request("document-preview", id=planned)
    check_money(planned_preview["total"], 146080)
    assert [row["order_id"] for row in owner.request("billing-preparations")] == [planned]
    owner.request("issue",dict(id=planned,kind="invoice",with_act=True,with_detail=True,preview_hash=planned_preview["preview_hash"]))
    assert owner.request("billing-preparations")==[]

    owner.request("clinic-billing",dict(id=clinic2,mode="monthly"))
    owner.request("production-template",dict(id=planned_item,steps=[dict(name="Контрольный этап",assignee="Техник Б",minutes=10)]))
    point=dict(clinic=clinic2,name="Филиал на Севере",address="Проверочный проспект, 14",contact="Регистратура",
               phone="+7 900 000-00-01",opens_at="09:00",closes_at="12:00",courier_note="Вход со двора")
    owner.request("clinic-branch",dict(point,closes_at="08:00"),expect=422)
    north=owner.request("clinic-branch",point)["id"]
    eastern=owner.request("clinic-branch",dict(point,name="Восточный филиал",address="Проверочная улица, 27"))
    east=eastern["id"]
    assert len(owner.request("clinic-branches",clinic=clinic2))==2
    assert clinic_user.request("clinic-branches",clinic=clinic2)==[]
    clinic_user.request("clinic-branch",point,expect=403)
    period_data=dict(draft,clinic=clinic2,items=[planned_line],source="physical",case_code="PERIOD-001")
    owner.request("new-order",period_data,expect=422)
    owner.request("new-order",dict(period_data,clinic=clinic,branch=north),expect=404)
    visit_data=dict(pickup,clinic=clinic2,order_id="",branch=east,contact="",comment="")
    period_pickup=owner.request("logistics-new",visit_data)["id"]
    visit=owner.request("logistics-item",id=period_pickup)
    assert visit["address"]=="Проверочная улица, 27" and visit["contact"].startswith(point["contact"])
    assert visit["comment"]==point["courier_note"]
    other.request("new-order",dict(period_data,pickup=period_pickup),expect=404)
    owner.request("new-order",dict(period_data,pickup=period_pickup,source="digital"),expect=409)
    for status in ("scheduled","on_way","picked_up"):
        owner.request("logistics-status",dict(id=period_pickup,status=status,courier="Тестовый курьер"))
    period_order=owner.request("new-order",dict(period_data,pickup=period_pickup))["id"]
    owner.request("new-order",dict(period_data,pickup=period_pickup),expect=409)
    assert owner.request("logistics-item",id=period_pickup)["order_id"]==period_order
    owner.request("status",dict(id=period_order,status="accepted"))
    period_task=owner.request("order",id=period_order)["tasks"][0]["id"]
    finish=dict(order_id=period_order,id=period_task,minutes=12)
    owner.request("production-finish",finish,expect=409)
    owner.request("logistics-status",dict(id=period_pickup,status="completed"))
    changed=owner.request("clinic-branch",dict(point,**eastern,address="Новый адрес"))
    owner.request("clinic-branch-active",dict(**changed,clinic=clinic2,active=False))
    owner.request("new-order",dict(period_data,branch=east),expect=404)
    owner.request("production-finish",finish)
    owner.request("production-quality",dict(order_id=period_order,checked=True))
    assert owner.request("order",id=period_order)["delivery_draft"]["address"]==visit["address"]
    owner.request("logistics-new",dict(visit_data,order_id=period_order,kind="delivery",branch=north),expect=409)
    branch_delivery=owner.request("logistics-new",dict(visit_data,order_id=period_order,kind="delivery"))["id"]
    previous=owner.request("logistics-item",id=branch_delivery)
    assert previous["address"]==visit["address"] and previous["branch_check"]
    owner.request("logistics-status",dict(id=branch_delivery,status="scheduled",courier="Тестовый курьер"),expect=409)
    owner.request("logistics-branch-review",dict(id=branch_delivery,decision="keep",
        version=previous["branch_change"]["version"],reason="Клиника подтвердила приём по прежнему адресу"))
    confirmed=owner.request("logistics-item",id=branch_delivery)
    assert confirmed["address"]==visit["address"] and not confirmed["branch_check"]
    monthly=owner.request("billing-preparations")
    assert monthly[0]["order_id"]==period_order and monthly[0]["mode"]=="monthly" and len(monthly[0]["period"])==7

    tariff=owner.request("catalog-item",dict(price_data,sku="TARIFF-01",price="100.05"))["id"]
    clinic_user.request("clinic-pricing",clinic=clinic,expect=403)
    clinic_user.request("clinic-discount",dict(clinic=clinic,discount="10"),expect=403)
    owner.request("clinic-discount",dict(clinic=clinic,discount="100.01"),expect=422)
    owner.request("clinic-discount",dict(clinic=clinic,discount="10.00"))
    other.request("catalog",clinic=clinic,q="TARIFF-01",expect=404)
    base=owner.request("catalog",q="TARIFF-01")["rows"][0]
    check_money(base["price"],10005)
    discounted=clinic_user.request("catalog",clinic=clinic2,q="TARIFF-01")["rows"][0]
    assert discounted["pricing_source"]=="discount" and "list_price" not in discounted
    check_money(discounted["price"],9005)
    tariff_line=dict(catalog_id=tariff,catalog_price=9005,quantity=2)
    discounted_order=clinic_user.request("new-order",dict(draft,items=[tariff_line]))["id"]
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=tariff,price="0"))
    free_price=owner.request("catalog",clinic=clinic,id=tariff)
    assert free_price["pricing_source"]=="contract"
    check_money(free_price["price"],0)
    clinic_user.request("order-catalog",dict(id=discounted_order,items=[tariff_line]),expect=409)
    owner.request("order-catalog",dict(id=discounted_order,items=[dict(tariff_line,catalog_price=0,quantity=1)]))
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=tariff,remove=True))
    check_money(owner.request("catalog",clinic=clinic,id=tariff)["price"],9005)
    locked_prices=owner.request("order",id=discounted_order)["items"]
    assert [row["pricing_source"] for row in locked_prices]==["discount","contract"]
    assert [int(row["unit_price"]) for row in locked_prices]==[9005,0]
    correction=dict(id=discounted_order,prices=["85.00","0"],reason="Согласованная цена на две конструкции")
    clinic_user.request("order-price-override",correction,expect=403)
    owner.request("order-price-override",dict(correction,reason=""),expect=422)
    owner.request("order-price-override",correction)
    corrected=owner.request("order",id=discounted_order)
    check_money(corrected["total"],17000)
    assert len(corrected["price_history"])==1 and corrected["price_history"][0]["reason"]==correction["reason"]
    assert "price_history" not in clinic_user.request("order",id=discounted_order)
    ready_one_off(owner,discounted_order)
    owner.request("order-price-override",correction,expect=409)
    discounted_preview=owner.request("document-preview",id=discounted_order)
    assert [int(row["unit_price"]) for row in discounted_preview["snapshot"]["items"]]==[8500,0]
    discounted_invoice=owner.request("issue",dict(id=discounted_order,kind="invoice",
        preview_hash=discounted_preview["preview_hash"]))["id"]
    owner.request("clinic-catalog-price",dict(clinic=clinic,item=tariff,price="75.00"))
    check_money(owner.request("document",id=discounted_invoice)["total"],17000)
    edited_prices=dict(id=discounted_invoice,revision=1,items=[dict(original_index=0,quantity=2),
        dict(original_index=1,quantity=1),dict(catalog_id=tariff,catalog_price=7500,quantity=1)])
    owner.request("document-revise",edited_prices)
    check_money(owner.request("document",id=discounted_invoice)["total"],24500)
    check_money(owner.request("document",id=discounted_invoice,version=1)["total"],17000)

    owner.request("clinic-billing",dict(id=clinic,mode="monthly"))
    group=[]
    for index in range(1,6):
        manual_item=dict(draft["items"][0],price=f"{index * 100}.00",quantity=1)
        member=owner.request("new-order",dict(draft,clinic=clinic,title=f"Сводный тест {index}",case_code=f"GROUP-{index}",
                      doctor="Врач сводного теста",items=[manual_item]))["id"]
        ready_one_off(owner,member)
        group.append(member)
    periods=owner.request("billing-preparations")
    group_rows=[row for row in periods if row["order_id"] in group]
    assert len(group_rows)==5 and all(row["doctor"]=="Врач сводного теста" for row in group_rows)
    group_data=dict(clinic=clinic,period=group_rows[0]["period"],orders=",".join(group))
    owner.request("period-document-preview",**dict(group_data,orders=",".join(group+[period_order])),expect=409)
    owner.request("period-document-preview",**dict(group_data,orders=",".join(group+[group[0]])),expect=422)
    clinic_user.request("period-document-preview",**group_data,expect=403)
    preview_group=owner.request("period-document-preview",**group_data)
    assert len(preview_group["snapshot"]["orders"])==5
    assert len({row["order_number"] for row in preview_group["snapshot"]["items"]})==5
    check_money(preview_group["total"],150000)
    finance_before=owner.request("documents",finance="1")["totals"]
    clinic_finance_before=owner.request("clinic-overview",clinic=clinic)["totals"]
    owner.request("period-document-issue",dict(group_data,preview_hash="0"*64),expect=409)
    issuance=dict(group_data,preview_hash=preview_group["preview_hash"],pay_due_on="2030-01-01")
    issue_key=str(uuid.uuid4())
    family=owner.request("period-document-issue",issuance,key=issue_key)
    assert owner.request("period-document-issue",issuance,key=issue_key)==family
    owner.request("period-document-issue",issuance,expect=409)
    period_invoice=family["id"]
    for index,member in enumerate(group,1):
        detail=clinic_user.request("order",id=member)
        assert detail["period_billed"]
        check_money(detail["invoice_total"],index*10000)
        assert {row["id"] for row in clinic_user.request("order-documents",id=member)}==set(family["documents"].values())
        owner.request("issue",dict(id=member,kind="invoice"),expect=409)
        owner.request("document-preview",id=member,expect=409)
    assert not {row["order_id"] for row in owner.request("billing-preparations")}.intersection(group)
    assert owner.request("documents",q="Сводный тест 5",kind="invoice")["count"]==1
    other.request("document",id=period_invoice,expect=404)
    member_pdf=clinic_user.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="pdf",id=period_invoice)),timeout=15)
    with member_pdf:
        group_pdf=member_pdf.read()
        assert group_pdf.startswith(b"%PDF-")
    owner.request("payment",dict(id=period_invoice,amount="1499.99",reference="PERIOD-1"))
    owner.request("payment",dict(id=period_invoice,amount="0.02",reference="PERIOD-2"),expect=422)
    after=owner.request("documents",finance="1")["totals"]
    check_money(after["total"],int(finance_before["total"])+150000)
    check_money(after["paid"],int(finance_before["paid"])+149999)
    clinic_finance=owner.request("clinic-overview",clinic=clinic)["totals"]
    assert clinic_finance==owner.request("documents",clinic=clinic,finance="1")["totals"]
    check_money(clinic_finance["total"],int(clinic_finance_before["total"])+150000)
    check_money(clinic_finance["paid"],int(clinic_finance_before["paid"])+149999)
    period_revision=dict(id=period_invoice,revision=1,conditions="Обновлённые условия")
    owner.request("document-revise",dict(period_revision,discount="1"),expect=409)
    owner.request("document-revise",period_revision)
    for doc in family["documents"].values():
        revised=clinic_user.request("document",id=doc)
        assert revised["snapshot"]["conditions"]=="Обновлённые условия"
        check_money(revised["total"],150000)
    assert not clinic_user.request("document",id=period_invoice,version=1)["snapshot"].get("conditions")

    before_warranty=owner.request("documents",finance="1")["totals"]
    warranted_line=clinic_user.request("order",id=planned)["items"][0]
    warranty_data=dict(order=planned,reason="Требуется переделать одну конструкцию",
        items=[dict(item_id=warranted_line["id"],quantity=1)])
    clinic_user.request("warranty-report",dict(warranty_data,items=[dict(item_id=warranted_line["id"],quantity=3)]),expect=422)
    claim=clinic_user.request("warranty-report",warranty_data)["id"]
    clinic_user.request("warranty-report",warranty_data,expect=409)
    other.request("warranty-claims",order=planned,expect=404)
    decision=dict(id=claim,decision="approved",responsibility="lab",due_on="2030-01-02",source="physical")
    clinic_user.request("warranty-decision",decision,expect=403)
    photo_payload=dict(id=claim,image=base64.b64encode(sample_photo()).decode())
    owner.request("warranty-photo-add",dict(photo_payload,image=base64.b64encode(b"not an image").decode()),expect=422)
    photo=clinic_user.request("warranty-photo-add",photo_payload)["id"]
    assert clinic_user.request("warranty-claims",order=planned)[0]["photos"]==[photo]
    other.request("warranty-photo",id=photo,expect=404)
    with clinic_user.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="warranty-photo",id=photo)),timeout=15) as result:
        image=result.read()
        assert result.headers["Content-Type"]=="image/jpeg" and image.startswith(b"\xff\xd8") and b"fixture metadata" not in image
    owner.request("production-template",dict(id=planned_item,steps=[dict(name="Повторная фрезеровка",assignee="Техник А",
        minutes="10",material_id=planned_stock,quantity="0.5")]))
    warranty=owner.request("warranty-decision",decision)["order_id"]
    owner.request("warranty-decision",decision,expect=409)
    clinic_user.request("warranty-photo-add",photo_payload,expect=409)
    owner.request("order-price-override",dict(id=warranty,prices=["100"],reason="Тест"),expect=409)
    owner.request("order-catalog",dict(id=warranty,items=[planned_line]),expect=409)
    owner.request("stock-receipt",dict(material=planned_stock,quantity="1.25",note="На гарантийную переделку"))
    stock_before=int(owner.request("material",id=planned_stock)["stock"])
    owner.request("status",dict(id=warranty,status="accepted"))
    warranty_order=owner.request("order",id=warranty)
    assert warranty_order["warranty"] and warranty_order["original_order"]["id"]==planned
    assert len(warranty_order["items"])==1 and int(warranty_order["items"][0]["quantity"])==1
    task=warranty_order["tasks"][0]["id"]
    completed_work=dict(order_id=warranty,id=task,minutes=11,quantity="0.4")
    owner.request("production-finish",completed_work,expect=409)
    return_pickup=clinic_user.request("logistics-new",dict(pickup,order_id=warranty))["id"]
    for status in ("scheduled","on_way","picked_up","completed"):
        owner.request("logistics-status",dict(id=return_pickup,status=status,courier="Тестовый курьер"))
    work_key=str(uuid.uuid4())
    owner.request("production-finish",completed_work,key=work_key)
    owner.request("production-finish",completed_work,key=work_key)
    assert int(owner.request("material",id=planned_stock)["stock"])==stock_before-400
    owner.request("production-quality",dict(order_id=warranty,checked=True))
    warranty_delivery=owner.request("logistics-new",dict(pickup,kind="delivery",order_id=warranty))["id"]
    for status in ("scheduled","on_way","completed"):
        owner.request("logistics-status",dict(id=warranty_delivery,status=status,courier="Тестовый курьер"))
    assert owner.request("order",id=warranty)["status"]=="delivered"
    assert clinic_user.request("warranty-claims",order=planned)[0]["child_status"]=="delivered"
    check_money(owner.request("order",id=warranty)["total"],0)
    owner.request("issue",dict(id=warranty,kind="invoice"),expect=409)
    owner.request("document-preview",id=warranty,expect=409)
    assert owner.request("documents",finance="1")["totals"]==before_warranty

    followup=clinic_user.request("warranty-report",warranty_data)["id"]
    canceled=owner.request("warranty-decision",dict(decision,id=followup))["order_id"]
    owner.request("status",dict(id=canceled,status="accepted"))
    sample_in_transit=clinic_user.request("logistics-new",dict(pickup,order_id=canceled))["id"]
    pending_visit=clinic_user.request("logistics-new",dict(pickup,order_id=canceled))["id"]
    for status in ("scheduled","on_way","picked_up"):
        owner.request("logistics-status",dict(id=sample_in_transit,status=status,courier="Тестовый курьер"))
    owner.request("status",dict(id=canceled,status="canceled"))
    assert owner.request("material",id=planned_stock)["reserved"]==0
    assert owner.request("logistics-item",id=pending_visit)["status"]=="canceled"
    assert owner.request("order",id=canceled)["return_draft"]["address"]==pickup["address"]
    owner.request("logistics-status",dict(id=sample_in_transit,status="completed"))
    owner.request("logistics-new",dict(pickup,kind="return",order_id=canceled))
    owner.request("logistics-new",dict(pickup,kind="return",order_id=canceled),expect=409)

    driver=Client()
    second_driver=Client()
    courier_email=driver.register("Проверочный курьер А",owner.request("invite-courier",{})["token"],password)
    second_driver.register("Проверочный курьер Б",owner.request("invite-courier",{})["token"],password)
    driver_id=driver.session()["id"]
    second_id=second_driver.session()["id"]
    assert driver.session()["role"]=="courier"
    assert len(owner.request("couriers"))==2
    driver.request("orders",expect=403)
    driver.request("document",id=period_invoice,expect=403)
    driver.request("warranty-photo",id=photo,expect=403)
    driver.request("logistics-status",dict(id=branch_delivery,status="completed"),expect=403)
    clinic_user.request("courier-route",courier=driver_id,expect=403)
    other.request("courier-route",courier=driver_id,expect=404)
    pickup_only=dict(pickup,clinic=clinic,order_id="")
    first_stop=owner.request("logistics-new",dict(pickup_only,address="Улица для переноса, 15"))["id"]
    second_stop=owner.request("logistics-new",dict(pickup_only,window_from="10:00",window_to="11:00"))["id"]
    second_route_stop=owner.request("logistics-new",dict(pickup_only,window_from="12:00",window_to="13:00"))["id"]
    for stop,courier in ((first_stop,driver_id),(second_stop,driver_id),(branch_delivery,driver_id),(second_route_stop,second_id)):
        owner.request("logistics-status",dict(id=stop,status="scheduled",courier_id=courier))
    day=pickup_only["visit_date"]
    assert not driver.request("courier-route",date=day)["points"]
    driver.request("courier-route-pdf",date=day,expect=404)
    clinic_user.request("courier-route-pdf",date=day,courier=driver_id,expect=403)
    other.request("courier-route-pdf",date=day,courier=driver_id,expect=404)
    driver.request("courier-action",dict(id=second_route_stop,step="depart"),expect=404)
    driver.request("courier-action",dict(id=second_stop,step="depart"),expect=409)
    route=owner.request("courier-route",courier=driver_id,date=day)
    target=[second_stop,first_stop,branch_delivery]
    publication=dict(courier=driver_id,date=day,points=target,validator=route["validator"])
    owner.request("courier-publish",dict(publication,points=target[:2]+[second_route_stop]),expect=422)
    assert owner.request("courier-publish",publication)["revision"]==1
    driver.request("courier-route-pdf",date=day,courier=second_id,expect=403)
    driver.request("courier-route-pdf",date=day,version=1,expect=403)
    owner.request("courier-route-pdf",date=day,courier=driver_id,version=100,expect=404)
    owner.request("courier-publish",publication,expect=409)
    mobile=driver.request("courier-route",courier=second_id,date=day)
    assert [point["id"] for point in mobile["points"]]==target
    assert all(not {"order_id","total","doctor","case_code","branch_snapshot"}.intersection(point) for point in mobile["points"])
    assert not second_driver.request("courier-route",courier=driver_id,date=day)["points"]
    second_driver.request("courier-action",dict(id=first_stop,step="depart"),expect=404)
    driver.request("courier-action",dict(id=second_stop,step="depart"))
    driver.request("courier-action",dict(id=second_stop,step="collect"),expect=409)
    current=owner.request("courier-route",courier=driver_id,date=day)
    owner.request("courier-publish",dict(publication,points=[first_stop,second_stop,branch_delivery],validator=current["validator"]),expect=409)
    arrival=dict(id=second_stop,step="arrive")
    arrival_key=str(uuid.uuid4())
    driver.request("courier-action",arrival,key=arrival_key)
    driver.request("courier-action",arrival,key=arrival_key)
    driver.request("courier-action",dict(id=second_stop,step="collect"))
    driver.request("courier-action",dict(id=second_stop,step="deliver"),expect=409)
    assert [step["status"] for step in owner.request("logistics-item",id=second_stop)["events"]].count("arrived")==1
    owner.request("logistics-status",dict(id=second_stop,status="completed"))
    driver.request("courier-action",dict(id=first_stop,step="depart"))
    driver.request("courier-action",dict(id=first_stop,step="problem",note=""),expect=422)
    driver.request("courier-action",dict(id=first_stop,step="problem",note="Образец не готов"))
    shifted=dict(id=first_stop,visit_date="2030-01-02",window_from="09:30",window_to="10:30",note="Клиника подтвердила новый срок")
    owner.request("logistics-reschedule",dict(shifted,window_to="08:30"),expect=422)
    owner.request("logistics-reschedule",shifted)
    assert owner.request("logistics-item",id=first_stop)["events"][0]["status"]=="rescheduled"
    assert not driver.request("courier-route",date="2030-01-02")["points"]
    next_day=owner.request("courier-route",courier=driver_id,date="2030-01-02")
    owner.request("courier-publish",dict(courier=driver_id,date="2030-01-02",points=[first_stop],validator=next_day["validator"]))
    assert driver.request("courier-route",date="2030-01-02")["points"][0]["id"]==first_stop
    shipment=owner.request("logistics-item",id=branch_delivery)
    boxes=[package["id"] for package in shipment["shipments"]]
    assert boxes and not shipment["strict_handoff"]
    driver.request("courier-action",dict(id=branch_delivery,step="depart"),expect=409)
    reviewed_visit=dict(id=branch_delivery,route_revision=1)
    for step in ("depart","arrive"):
        driver.request("courier-action",dict(reviewed_visit,step=step))
    assert all(package["state"]=="courier" for package in owner.request("logistics-item",id=branch_delivery)["shipments"])
    driver.request("courier-action",dict(reviewed_visit,step="deliver",shipment_ids=boxes,recipient="Регистратор"))
    assert owner.request("order",id=period_order)["status"]=="delivered"
    visited=driver.request("courier-route",date=day)
    assert [point["id"] for point in visited["points"]]==[second_stop,branch_delivery]
    assert all(point["arrived_at"] and point["departed_at"] and point["handed_at"] for point in visited["points"])
    assert "versions" not in visited
    assert owner.request("courier-route",courier=driver_id,date=day)["versions"][0]["revision"]==1
    ref=ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="courier-route-pdf",date=day))
    with driver.http.open(ref,timeout=20) as result:
        route_pdf=result.read()
        assert route_pdf.startswith(b"%PDF-") and result.headers["Cache-Control"]=="no-store"
        assert result.headers["Content-Disposition"]==f'attachment; filename="dental-route-{day}-v-1.pdf"'
    with owner.http.open(ref+f"&courier={driver_id}&version=1",timeout=20) as result:
        archived_route_pdf=result.read()
        assert archived_route_pdf.startswith(b"%PDF-") and route_pdf!=archived_route_pdf
        assert result.headers["Content-Disposition"]==f'attachment; filename="dental-route-{day}-v-1-archive.pdf"'
    if os.environ.get("DENTAL_ROUTE_SAMPLE"):
        for label,content in (("current",route_pdf),("archive",archived_route_pdf)):
            with open(os.environ["DENTAL_ROUTE_SAMPLE"]+"-"+label+".pdf","wb") as file:
                file.write(content)

    mesh=b"solid fixture\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid fixture\n"
    mesh_price=owner.request("catalog",id=planned_item,clinic=clinic)["price"]
    mesh_line=dict(planned_line,catalog_price=mesh_price)
    mesh_order=clinic_user.request("new-order",dict(draft,title="Цифровой тест CAD",source="digital",items=[mesh_line]))["id"]
    other.request("cad-files",order=mesh_order,expect=404)
    technician.request("cad-files",order=mesh_order,expect=404)
    driver.request("cad-files",order=mesh_order,expect=403)
    mesh_upload(other,mesh_order,"demo.stl",mesh,expect=404)
    mesh_upload(clinic_user,mesh_order,"demo.zip",mesh,expect=422)
    files_capability=owner.request("cad-files",order=mesh_order)
    if files_capability["can_upload"]:
        first=mesh_upload(clinic_user,mesh_order,"demo.stl",mesh)
        assert mesh_upload(clinic_user,mesh_order,"demo.stl",mesh)==first
        clinic_user.request("cad-decision",dict(id=first["id"],decision="approved"),expect=403)
        owner.request("cad-decision",dict(id=first["id"],decision="approved"))
        owner.request("status",dict(id=mesh_order,status="accepted"))
        candidate=owner.request("order",id=mesh_order)["tasks"][0]
        assert candidate["source_ready"]
        second=mesh_upload(clinic_user,mesh_order,"demo.stl",mesh.replace(b"vertex 1",b"vertex 2"))
        assert second["version"]==2
        assert not owner.request("order",id=mesh_order)["tasks"][0]["source_ready"]
        owner.request("cad-decision",dict(id=first["id"],decision="approved"),expect=409)
        other.request("cad-download",id=second["id"],expect=404)
        with clinic_user.http.open(ORIGIN+"/api.php?"+urllib.parse.urlencode(dict(action="cad-download",id=second["id"])),timeout=15) as result:
            assert result.read()==mesh.replace(b"vertex 1",b"vertex 2")
        owner.request("cad-decision",dict(id=second["id"],decision="approved"))
        assert owner.request("order",id=mesh_order)["tasks"][0]["source_ready"]
        print("OK: live CAD upload, deduplication, versions, approval and protected download")
    else:
        mesh_upload(clinic_user,mesh_order,"demo.stl",mesh,expect=503)
        assert owner.request("cad-files",order=mesh_order)["files"]==[]
        print("OK: CAD live upload remains closed without current scanner signatures")

    clinic_user.request("notification-read-all",{})
    before=clinic_user.request("notifications",summary="1")["unread"]
    unread_key=str(uuid.uuid4())
    message=dict(id=order_id,body="Синтетическое уведомление о сообщении")
    owner.request("message",message,key=unread_key)
    owner.request("message",message,key=unread_key)
    assert clinic_user.request("notifications",summary="1")["unread"]==before+1
    notice=clinic_user.request("notifications",unread="1")["rows"][0]
    assert notice["type"]=="message" and notice["reference_id"]==order_id and "body" not in notice
    owner.request("notification-read",dict(id=notice["id"]),expect=404)
    other.request("notification-read",dict(id=notice["id"]),expect=404)
    clinic_user.request("notification-read",dict(id=notice["id"]))
    clinic_user.request("notification-read",dict(id=notice["id"]))
    assert clinic_user.request("notifications",summary="1")["unread"]==before
    clinic_user.request("notification-settings",dict(messages=False))
    owner.request("message",dict(message,body="Сообщение при отключённой подписке"))
    assert clinic_user.request("notifications",summary="1")["unread"]==before
    clinic_user.request("notification-settings",dict(messages=True))
    assert any(row["type"]=="route" and row["route_date"]=="2030-01-02" for row in driver.request("notifications")["rows"])
    assert any(row["type"]=="task" for row in technician.request("notifications")["rows"])
    assert not any(row["type"]=="route" for row in second_driver.request("notifications")["rows"])
    yesterday=(datetime.now(ZoneInfo("Asia/Yekaterinburg")).date()-timedelta(days=1)).isoformat()
    overdue=clinic_user.request("new-order",dict(draft,title="Синтетическая просрочка",due_on=yesterday))["id"]
    assert has_notification(clinic_user,"overdue",overdue)
    owner.request("status",dict(id=overdue,status="canceled"))
    assert not has_notification(clinic_user,"overdue",overdue)
    clinic_user.request("notification-read-all",{})
    assert clinic_user.request("notifications",summary="1")["unread"]==0
    verify_production_cycle(owner,clinic_user)
    verify_accountant(owner,clinic_user,other,invoice,password)

    repeat = Client()
    repeat.session()
    repeat.request("login", {"email":email,"password":password})
    assert repeat.session()["email"] == email
    print("OK: production, finance, courier and warranty flows, isolated notifications, deduplication, deadlines and read state")
    if "--browser-fixture" in sys.argv:
        filename = "server/private/browser-fixture.json"
        with open(filename, "w", encoding="utf-8") as file:
            json.dump(dict(email=email, password=password, clinic_email=clinic_email,
                           order_id=order_id, invoice=invoice, period_invoice=period_invoice,
                           courier_email=courier_email,courier_id=driver_id,route_day=day), file)
        with open("server/private/sample-invoice.pdf", "wb") as file:
            file.write(pdf)
        with open("server/private/sample-period-invoice.pdf", "wb") as file:
            file.write(group_pdf)


if __name__ == "__main__":
    main()
