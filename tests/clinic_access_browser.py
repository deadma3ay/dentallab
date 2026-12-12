"""Owner and clinic browser checks. Run only on a temporary doctor_archive.seed(f) with f["personal"] and f["order"]."""
import json
import os
import sys
import tempfile
import time
import uuid
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from smoke import ORIGIN

f=json.load(sys.stdin)
assert all(f[k].startswith("synthetic-") and f[k].endswith("@example.test") for k in ("email",))
options=dict(headless=True)
if os.environ.get("DENTAL_BROWSER_CHANNEL"):
    options["channel"]=os.environ["DENTAL_BROWSER_CHANNEL"]

def button(p,text):
    return p.get_by_role("button",name=text,exact=True)

def check(p,panel):
    for w,h in [(1440,950),(1024,810),(768,1024),(844,390),(360,800),(390,844)]:
        p.set_viewport_size(dict(width=w,height=h))
        p.evaluate("()=>document.fonts.ready")
        expect(panel).to_be_visible()
        p.evaluate("""async()=>{await new Promise(r=>requestAnimationFrame(r))
          await Promise.all(document.getAnimations().filter(a=>a.effect.getTiming().iterations!==Infinity)
            .map(a=>a.finished.catch(()=>{}))) }""")
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth+1"),("page",w)
        assert panel.evaluate("el=>el.scrollWidth<=el.clientWidth+1"),("panel",w)

with tempfile.TemporaryDirectory(prefix="clinic-access-",ignore_cleanup_errors=True) as tmp,sync_playwright() as pw:
    folder=Path(os.environ.get("DENTAL_EVIDENCE",tmp))
    browser=pw.chromium.launch(**options)
    errors=[]
    def login(role):
        ctx=browser.new_context(viewport=dict(width=1440,height=950),locale="ru-RU")
        def get(action,**params):
            res=ctx.request.get(ORIGIN+"/api.php?action="+action,params=params)
            assert res.ok,(action,res.status)
            return res.json()
        token=get("session")["csrf"]
        def post(action,**data):
            res=ctx.request.post(ORIGIN+"/api.php?action="+action,data=data,
                headers={"X-CSRF-Token":token,"X-Request-Id":str(uuid.uuid4())})
            assert res.ok,(action,res.status)
            return res.json()
        post("login",email=f[role],password=f["password"])
        auth=get("session")
        token=auth["csrf"]
        assert auth["user"]["role"]==("owner" if role=="email" else "clinic") and auth["user"]["lab_id"]==f["lab"]
        p=ctx.new_page()
        p.set_default_timeout(12000)
        p.on("pageerror",lambda e: errors.append(str(e)))
        return p,get,post
    assert f["personal"].startswith("synthetic-") and f["personal"].endswith("@example.test")
    p,get,post=login("email")
    people=lambda:get("clinic-workspace-members",id=f["clinic"])
    portal=people()["members"][0]
    assert portal["email"]==f["personal"]
    identity=dict(clinic=f["clinic"],id=portal["id"])
    if portal["disabled_at"] or portal["clinic_doctor_id"]!=f["doctors"][0]:
        post("clinic-workspace-restore" if portal["disabled_at"] else "clinic-workspace-profile",
             **identity,clinic_doctor_id=f["doctors"][0],version=portal["version"])
    for inv in people()["pending"]:
        post("clinic-workspace-invite-revoke",id=inv["id"],kind=inv["kind"],clinic=f["clinic"])
    p.goto(ORIGIN+"/#/clinics")
    d=p.get_by_role("dialog")
    def menu(action):
        button(p,"Действия: Белая линия").click()
        p.get_by_role("menuitem",name=action,exact=True).click()
        expect(d).to_be_visible()
    def choose(label,option):
        d.get_by_role("combobox",name=label,exact=True).click()
        p.get_by_role("option",name=option,exact=True).click()
    def submit(name):
        button(d,name).click()
    menu("Пригласить в кабинет")
    issue=button(d,"Создать приглашение")
    expect(issue).to_be_disabled()
    choose("Доступ к заказам","Администратор клиники")
    expect(issue).to_be_disabled()
    d.get_by_role("checkbox").check()
    expect(issue).to_be_enabled()
    choose("Доступ к заказам","Смирнова")
    expect(d.get_by_role("checkbox")).to_have_count(0)
    issue.click()
    expect(d.get_by_label("Одноразовая ссылка на 24 часа")).to_be_visible()
    assert len(people()["pending"])==1
    assert people()["pending"][0]["clinic_doctor_id"]==f["doctors"][0]
    p.keyboard.press("Escape")
    expect(d).to_have_count(0)
    menu("Подключённые кабинеты")
    expect(d).to_contain_text("Первая регистрация")
    d.get_by_label("Почта аккаунта клиники").fill("invited@example.test")
    expect(issue).to_be_disabled()
    choose("Доступ к заказам","Администратор клиники")
    expect(issue).to_be_disabled()
    check(p,d)
    p.screenshot(path=folder/"Dental-access-mobile.png",animations="disabled")
    p.set_viewport_size(dict(width=1366,height=930))
    p.screenshot(path=folder/"Dental-access.png",animations="disabled")
    submit("Отменить приглашение")
    expect(d).to_contain_text("Приглашение отменено")
    assert not people()["pending"]
    print("Both forms OK. Explicit admin confirmation, personal registration, visible invitation and cancellation. Six sizes.",flush=True)
    employee,lookup,_=login("personal")
    employee.goto(ORIGIN+"/#/orders/"+f["order"])
    expect(employee.get_by_role("heading",name="Заказ № 1",exact=True)).to_be_visible()
    submit("Изменить доступ")
    choose("Доступ сотрудника","Администратор клиники")
    expect(button(d,"Сохранить")).to_be_disabled()
    d.get_by_role("checkbox").check()
    with p.expect_response(lambda r:"action=clinic-workspace-profile" in r.url) as reply:
        submit("Сохранить")
    assert reply.value.ok,reply.value.status
    expect(button(d,"Изменить доступ")).to_be_visible()
    expect(d.get_by_role("region",name="Подключённые сотрудники")).to_contain_text("Администратор клиники")
    assert people()["members"][0]["clinic_doctor_id"] is None
    def synchronize():
        employee.bring_to_front()
        assert employee.evaluate("document.visibilityState")=="visible"
        with employee.expect_response(lambda r:r.url.endswith("action=session")) as refresh:
            employee.evaluate("window.dispatchEvent(new Event('focus'))")
        return refresh.value.json()["user"]
    assert synchronize()["clinic_doctor_id"] is None
    expect(employee.get_by_role("heading",name="Заказ № 1",exact=True)).to_have_count(0)
    assert lookup("session")["user"]["clinic_doctor_id"] is None
    employee.goto(ORIGIN+"/#/orders/"+f["other"])
    expect(employee.get_by_role("heading",name="Заказ № 2",exact=True)).to_be_visible()
    submit("Отозвать доступ")
    expect(d).to_contain_text("Другие кабинеты и история нарядов сохранятся")
    submit("Подтвердить отзыв")
    expect(d).to_contain_text("Доступ отозван")
    if os.environ.get("DENTAL_CHECK_TIMER"):
        assert employee.evaluate("document.visibilityState")=="visible"
        started=time.monotonic()
        expect(employee.get_by_text("Вход в кабинет",exact=True)).to_be_visible(timeout=26000)
        print(f"Visible tab cleared on interval in {time.monotonic()-started:.1f} s without a focus event.")
    else:
        assert synchronize() is None
        expect(employee.get_by_text("Вход в кабинет",exact=True)).to_be_visible()
    expect(employee.get_by_role("heading",name="Заказ № 2",exact=True)).to_have_count(0)
    assert lookup("session")["user"] is None
    submit("Восстановить доступ")
    expect(button(d,"Подтвердить восстановление")).to_be_disabled()
    choose("Новый доступ сотрудника","Смирнова")
    submit("Подтвердить восстановление")
    expect(button(d,"Отозвать доступ")).to_be_visible()
    assert lookup("session")["user"] is None
    employee.get_by_label("Электронная почта").fill(f["personal"])
    employee.get_by_label("Пароль").fill(f["password"])
    button(employee,"Войти").click()
    expect(employee.get_by_text("Вход в кабинет",exact=True)).to_have_count(0)
    assert lookup("session")["user"]["clinic_doctor_id"]==f["doctors"][0]
    assert [row["id"] for row in lookup("orders")["rows"]]==[f["order"]]
    print("Two browsers OK. Scope changed, old page cleared on focus, revoke, sign-in screen, explicit restore, re-login, only own order.")
    assert not errors,errors
    browser.close()
