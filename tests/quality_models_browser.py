"""Run only with the disposable --quality-models Dental API peer."""
from hashlib import sha256
import re
import struct
from uuid import uuid4

from analytics_browser import Fixture
from isolated_browser_client import button, expect, launch, session

IDENTITY=(1,0,0,0,0,1,0,0,0,0,1,0,0,0,0,1)


def triangle(z):
    return bytes(80)+struct.pack("<I12fH",1,0,0,1,0,0,z,12,0,z,0,12,z,0)


def matrix(tag,translation=0):
    cells="".join(f"<_{i//4}{i%4}>{translation if i==12 else value}</_{i//4}{i%4}>"
                  for i,value in enumerate(IDENTITY))
    return f"<{tag}>{cells}</{tag}>"


def export():
    names=["UpperJaw.stl","LowerJaw.stl","Crown.stl"]
    mesh=[triangle(0),triangle(-1),triangle(0.5)]
    scan="".join(f"<ScanFile><FileName>{name}</FileName><FileHash>{sha256(data).hexdigest()}</FileHash>"
                 +matrix("TransformationMatrix")+"</ScanFile>" for name,data in zip(names[:2],mesh[:2]))
    xml=(f"<ConstructionInfo><DesignGUID>{uuid4()}</DesignGUID><ScanFiles>{scan}</ScanFiles>"
         f"<ConstructionFileList><ConstructionFile><Filename>{names[2]}</Filename>"
         f"<FileHashSHA256>{sha256(mesh[2]).hexdigest()}</FileHashSHA256>"
         "<ToothNumbers><int>11</int></ToothNumbers>"+matrix("MatrixToScanDataFiles",.75)+
         "</ConstructionFile></ConstructionFileList></ConstructionInfo>")
    return [dict(name=name,mimeType="application/octet-stream",buffer=data) for name,data in zip(names,mesh)]+[
        dict(name="Test.constructionInfo",mimeType="application/xml",buffer=xml.encode())]


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    owner,controller,tech=[Fixture(peer,role) for role in ("email","controller","technician")]
    order,item=f["order"],f["item"]
    before=controller.request("quality-queue",item=item)
    def upload():
        control=visit("email","orders/"+order+"?tab=work")
        control.get_by_role("button",name="Комплект 3D",exact=True).first.click()
        dialog=control.get_by_role("dialog")
        dialog.locator('input[accept]').set_input_files(export())
        expect(dialog.locator("li").filter(has_text="Реставрация · Crown.stl").last).to_be_visible()
        label="Передать новую версию" if button(dialog,"Передать новую версию").count() else "Передать на проверку"
        with control.expect_response(lambda res:"action=quality-model-publish" in res.url) as reply:
            button(dialog,label).click()
        assert reply.value.ok,reply.value.text()
        control.context.unroute_all(behavior="wait")
        return controller.request("quality-models",order=order,item=item)["current"]

    model=upload()
    assert len(model["files"])==3 and model["files"][0]["layer"]["matrix"][12]==.75
    assert all(row["layer"]["registered"] for row in model["files"])
    inspected=controller.request("quality-queue",item=item)
    assert inspected["review_version"]!=before["review_version"]
    controller.request("quality-models",order=order,item=str(int(item)+100000),expect=404)
    from quality_role import request
    controller.request("production-quality",request(before),expect=409)
    repaired=controller.request("production-rework",dict(order_id=order,item_id=item,review_task=inspected["review_task"],
        checked_at=None,review_version=inspected["review_version"],step_id=inspected["review_steps"][0]["id"],
        minutes=8,reason="Проверить новую посадку"))
    tech.request("production-finish",dict(id=repaired["id"],order_id=order,minutes=8))
    checked=controller.request("quality-queue",item=item)
    assert checked["review_task"]!=checked["review_source"]["model"]["basis_task"]
    controller.request("production-quality",dict(request(checked),review_models={item:model["id"]}),expect=422)
    previous=model
    model=upload()
    assert model["id"]!=previous["id"] and model["basis_task"]==checked["review_task"]
    view=visit("controller","quality")
    view.get_by_role("button",name=re.compile("Открыть · .*11")).click()
    view.get_by_role("button",name=re.compile("Контроль · .*11")).click()
    review=view.get_by_role("dialog")
    confirm=button(review,"Подтвердить качество")
    expect(confirm).to_be_disabled()
    button(review,"Открыть комплект 3D").click()
    expect(review.get_by_label("3D-модель комплекта")).to_be_visible()
    layer=review.get_by_role("checkbox",name=re.compile("Нижняя челюсть"))
    layer.uncheck()
    layer.check()
    expect(button(review,"Измерить расстояние")).to_be_visible()
    button(review,"Показать карту зазоров").click()
    expect(review.get_by_role("list",name="Шкала зазоров")).to_be_visible()
    button(review,"Скрыть карту").click()
    expect(review.get_by_role("list",name="Шкала зазоров")).to_have_count(0)
    view.set_viewport_size(dict(width=390,height=844))
    assert view.evaluate("document.documentElement.scrollWidth <= innerWidth+1")
    assert review.evaluate("el=>el.scrollWidth <= el.clientWidth+1")
    view.set_viewport_size(dict(width=1440,height=950))
    for label in ("Сверить маркировку с нарядом","Проверить комплектность"):
        review.get_by_label(label,exact=True).check()
    review.get_by_label("Сверил изделие с нарядом и исходниками. Качество подтверждаю.").check()
    with view.expect_response(lambda res:"action=production-quality" in res.url) as accepted:
        confirm.click()
    assert accepted.value.ok,accepted.value.text()
    expect(review).to_have_count(0)
    assert owner.request("journal",id=order)["items"][0]["quality_history"][0]["source_snapshot"]["model"]["id"]==model["id"]
    controller.request("quality-models",order=order,item=item,expect=404)
    tech.request("quality-models",order=order,item=item)
    assert not errors,errors
    print("PASS versioned exocad upload, registered layers, controller scope, return, repeat upload and traceable acceptance")
    browser.close()


if __name__=="__main__":
    launch(run)
