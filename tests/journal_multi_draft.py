"""Only the disposable v3_blockers peer. Drafts never reserve, dispatch or charge."""
from datetime import datetime
import subprocess
import uuid
from zoneinfo import ZoneInfo
from journal_shift import setup, toggle
from supply_roles import sign_in
from smoke import ORIGIN


def migration():
    # Shadow the production table with the old shape in this connection only.
    subprocess.run(["php8.5","-r",r"""
require "server/core.php";
$db=db();
$db->beginTransaction();
try {
    $db->exec("CREATE TEMP TABLE journal_drafts(lab_id uuid,author_id uuid,revision uuid DEFAULT gen_random_uuid(),
        updated_at timestamptz DEFAULT now(),body jsonb,PRIMARY KEY(lab_id,author_id)) ON COMMIT DROP");
    $db->exec("INSERT INTO journal_drafts(lab_id,author_id,body) VALUES(gen_random_uuid(),gen_random_uuid(),'{}')");
    $read=fn()=>$db->query("SELECT * FROM journal_drafts")->fetch();
    $before=$read();
    $schema=file_get_contents("server/schema.sql");
    $start=strpos($schema,"CREATE TABLE IF NOT EXISTS journal_drafts (");
    $end=strpos($schema,"ALTER TABLE labs ADD COLUMN IF NOT EXISTS viewer_enabled",$start);
    $upgrade=substr($schema,$start,$end-$start);
    $db->exec($upgrade);
    $migrated=$read();
    $db->exec($upgrade);
    if (!$migrated["draft_id"]||array_diff_assoc($before,$migrated)||$read()!==$migrated)
        throw new RuntimeException("Old draft changed during migration");
    $db->exec("INSERT INTO journal_drafts(lab_id,author_id,body) SELECT lab_id,author_id,body FROM journal_drafts");
    if ((int)$db->query("SELECT count(DISTINCT draft_id) FROM journal_drafts")->fetchColumn()!==2)
        throw new RuntimeException("Missing independent drafts");
} finally { $db->rollBack(); }
"""],check=True)
    print("PASS existing draft and revision preserved, migration twice, independent keys")


def exercise(f):
    day=datetime.now(ZoneInfo("Asia/Yekaterinburg")).date().isoformat()
    owner,admin,other,tech=[sign_in(f[k],f["password"]) for k in ("email","administrator","administrator","technician")]
    clinic=f["clinic"]
    save,read,clear="journal-draft-save","journal-draft","journal-draft-clear"
    scope=dict(clinic=clinic,doctor_id=f["doctors"][0],catalog_id=f["catalog"])
    before=admin.request("journal")
    body=dict(clinic=clinic,doctor=f["doctors"][0],branch=f["branch"],due=day,mode="self",
        works=[dict(key=str(uuid.uuid4()),item=dict(id=f["catalog"]),teeth=["11","12"],kind="single",
            note="private text",shade="A2",input="digital")])
    a=admin.request(save,dict(body=body,separate=True))
    b=other.request(save,dict(body=dict(body,doctor=f["doctors"][1]),separate=True))
    assert a["draft_id"]!=b["draft_id"]
    assert admin.request("journal")==before
    shelf=admin.request(read,list=1)
    assert shelf["count"]==2 and [r["doctor"] for r in shelf["rows"]]==["Ким","Смирнова"]
    assert shelf["rows"][0]["work"]=="Коронка ZrO₂" and "private text" not in str(shelf)
    assert shelf["rows"][0]["teeth"]==["11","12"] and shelf["rows"][0]["branch"]=="Центральный"
    assert not owner.request(read,list=1)["rows"]
    tech.request(read,list=1,expect=403)
    owner.request(read,draft=a["draft_id"],expect=404)
    owner.request(save,dict(a,body=body),expect=409)
    owner.request(clear,a,expect=409)
    admin.request(read,draft=a["draft_id"],fresh=1,expect=422)
    admin.request(clear,dict(a,draft_id=b["draft_id"]),expect=409)
    updated=other.request(save,dict(a,body=dict(body,reference="call")))
    assert updated["draft_id"]==a["draft_id"] and updated["revision"]!=a["revision"]
    admin.request(save,dict(a,body=body),expect=409)
    admin.request(save,dict(updated,draft_id=b["draft_id"],body=body),expect=409)
    admin.request(clear,a,expect=409)
    assert admin.request(read,draft=b["draft_id"])["revision"]==b["revision"]
    quote=admin.request("journal-quote",**scope)
    submit=dict(scope,branch=f["branch"],version=quote["version"],kind="single",handover_mode="self",
        teeth=["11","12"],due_on=day,shade="A2",source="digital",draft_id=updated["draft_id"],
        draft_revision=updated["revision"],reference="call")
    admin.request("journal-create",dict(submit,draft_revision=b["revision"]),expect=409)
    admin.request("journal-create",dict(submit,version="0"*64),expect=409)
    assert admin.request(read,list=1)["count"]==2
    key=str(uuid.uuid4())
    order=admin.request("journal-create",submit,key=key)
    assert order==admin.request("journal-create",submit,key=key)
    assert order["total"]==900000 and admin.request(read,list=1)["count"]==1
    admin.request(read,draft=a["draft_id"],expect=404)
    admin.request("journal-create",submit,expect=409)
    assert other.request(read,draft=b["draft_id"])["body"]["doctor"]==f["doctors"][1]
    item=admin.request("journal-repeat-preview",id=order["id"])["items"][0]
    repeated=admin.request("journal-repeat",dict(id=order["id"],item_ids=[item["id"]],separate=True))
    assert repeated["draft_id"]!=b["draft_id"]
    admin.request(clear,repeated)
    pickup=admin.request("logistics-new",dict(clinic=clinic,branch=f["branch"],kind="pickup",
        visit_date=day,window_from="14:00",window_to="16:00",contact="Стойка"))["id"]
    request=dict(body=dict(body,pickup=pickup),separate=True)
    linked=admin.request(save,request)
    other.request(save,request,expect=409)
    other.request(save,dict(b,body=request["body"]),expect=409)
    assert admin.request(read,pickup=pickup)["draft_id"]==linked["draft_id"]
    admin.request(clear,linked)
    assert not admin.request("logistics-item",id=pickup)["order_id"]
    assert admin.request(read,draft=b["draft_id"])["revision"]==b["revision"]
    print("PASS two editors, private scope, stale and mixed identifiers, rollback, one order, separate repeat and pickup")
    for n in range(20):
        admin.request(save,dict(body=dict(clinic=clinic,reference=str(n)),separate=True))
    front=admin.request(read,list=1)
    back=admin.request(read,list=1,page=2)
    assert front["count"]==21 and len(front["rows"])==20 and len(back["rows"])==1
    assert back["rows"][0]["draft_id"]==b["draft_id"]
    assert admin.request("journal")["count"]==before["count"]+1
    print("PASS 21 independent drafts on two pages, one accepted order")


if __name__=="__main__":
    assert ORIGIN=="https://dental.invalid"
    migration()
    f=setup()
    try:
        exercise(f)
    finally:
        toggle(f["lab"],False)
