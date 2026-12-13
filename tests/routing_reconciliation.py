"""Lost receipts in a disposable day. The transport fixture has no network access."""
import uuid
from routing_inputs import calculation_fixture, transport_fixture
from routing_scope import setup_day

REF="routing-task-20381201"


def lose_receipt(owner,f):
    job=owner.request("routing-calculation",date=f["date"])["calculation"]
    assert job["state"]=="queued"
    transport_fixture(job["id"],3,[dict(path="/add/mvrp",payload=True,expected_visit_count=1,reply=[0,None])],
                      "submission_unknown")
    return job["id"]


def result(job,code="visit-1",outcome="ready"):
    stop=dict(node=dict(value={"id":code}),arrival_time_s=55200)
    response=dict(id=REF,result=dict(routes=[dict(vehicle_id="courier-1",route=[stop])]))
    transport_fixture(job,3,[dict(path="/result/mvrp/"+REF,reply=[200,response])],outcome)


def exercise():
    owner,courier,f=setup_day()
    day=dict(date=f["date"])
    driver=dict(day,courier=f["driver"])
    def read():
        return owner.request("routing-calculation",**day)
    def queue(status=200):
        fp=owner.request("routing-inputs",**day)["fingerprint"]
        return owner.request("routing-calculate",dict(day,partial=True,fingerprint=fp),expect=status)
    before=owner.request("courier-route",**driver)["validator"]
    other=owner.request("routing-calculate",driver)["id"]
    job=queue()["id"]
    action=dict(id=job,decision="accepted",confirmed=True,reference="SUP-2038",provider_id=REF)
    def review(data,status=200):
        return owner.request("routing-reconcile",data,expect=status)
    review(action,409)
    assert job==lose_receipt(owner,f)
    info=read()
    assert info["calculation"]["state"]=="submission_unknown"
    assert info["calculation"]["usage"]["reserved"]==500
    pending=info["submissions"]["pending"][0]
    assert pending["id"]==job and not pending["active"] and len(pending["code"])==16
    assert owner.request("routing-calculation",**driver)["submissions"]["pending"]==[pending]
    assert queue()["id"]==job
    transport_fixture(job,3,[],"unavailable")
    transport_fixture(other,3,[],"review_required")
    assert owner.request("routing-calculation",**driver)["calculation"]["state"]=="queued"
    courier.request("routing-reconcile",action,expect=403)
    foreign,_,_=setup_day()
    foreign.request("routing-reconcile",action,expect=404)
    assert foreign.request("routing-calculation",**day)["submissions"]==dict(pending=[],history=[])
    for patch in (dict(confirmed=False),dict(provider_id="../unknown"),dict(provider_id=""),dict(reference=""),
                  dict(decision="retry"),dict(decision="absent"),dict(confirmed="true")):
        review(dict(action,**patch),422)
    key=str(uuid.uuid4())
    for i in range(2):
        assert owner.request("routing-reconcile",action,key=key)["status"]=="provider_waiting"
    assert review(action)["status"]=="provider_waiting"
    review(dict(action,reference="OTHER"),409)
    review(dict(action,decision="absent",provider_id=""),409)
    checked=read()
    assert checked["submissions"]["pending"]==[] and len(checked["submissions"]["history"])==1
    assert checked["submissions"]["history"][0]["review"]["by"]==owner.session()["id"]
    assert checked["calculation"]["state"]=="provider_waiting"
    assert checked["calculation"]["usage"]["requests"]==1
    # Lowering the estimate cannot erase the previous reservation of 500.
    calculation_fixture(job,"yandex",dict(cap=3,price=100,budget=300,responses=[],expect=dict(outcome="waiting",requests=0)))
    assert read()["calculation"]["usage"]["reserved"]==500
    result(job)
    now=read()["calculation"]
    assert now["state"]=="ready" and now["usage"]["requests"]==2 and now["usage"]["reserved"]==1000
    assert now["held_count"]==3 and len(now["result"]["routes"])==1
    assert owner.request("courier-route",**driver)["validator"]==before
    owner.request("routing-publish",dict(id=job))
    assert courier.request("courier-route",**day)["published"]["revision"]==1
    print("PASS unknown, owner/tenant check, overlapping job blocked, immutable receipt, 500 + 500 reserved, poll only, publish once.")

    # A provider-confirmed rejection allows a new job, never a hidden automatic resend.
    rejected=queue()["id"]
    lose_receipt(owner,f)
    decline=dict(id=rejected,confirmed=True,decision="absent",reference="TEST-404")
    assert review(decline)["status"]=="failed"
    assert read()["calculation"]["id"]==rejected
    transport_fixture(rejected,3,[],"unavailable")
    wrong=queue()["id"]
    assert wrong!=rejected
    lose_receipt(owner,f)
    review(dict(action,id=wrong))
    result(wrong,"visit-1-"+pending["code"],"invalid_result")
    assert read()["calculation"]["state"]=="failed" and read()["calculation"]["result"] is None
    owner.request("routing-publish",dict(id=wrong),expect=409)
    print("PASS negative receipt, explicit new job and mismatched stop codes rejected.")

    old=queue()["id"]
    lose_receipt(owner,f)
    owner.request("routing-visit",dict(id=f["missing"],minutes=8,urgent=True))
    after=read()
    assert after["submissions"]["pending"][0]["id"]==old
    assert after["calculation"]["id"]!=old and after["calculation"]["state"]=="needs_input"
    queue(409)
    assert review(dict(action,id=old,reference="TEST-OLD"))["status"]=="stale"
    transport_fixture(old,3,[],"unavailable")
    replacement=queue()["id"]
    assert replacement!=old
    assert read()["submissions"]["pending"]==[]
    assert courier.request("courier-route",**day)["published"]["revision"]==1
    print("PASS unresolved receipt across automatic replan, old result archived without polling, published version unchanged.")


if __name__=="__main__":
    exercise()
