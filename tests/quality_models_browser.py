"""Run only with the disposable --quality-models Dental API peer."""
from hashlib import sha256
from io import BytesIO
from PIL import Image, ImageChops
import re
import struct
from uuid import uuid4

from analytics_browser import Fixture
from isolated_browser_client import button, expect, launch, session

IDENTITY=(1,0,0,0,0,1,0,0,0,0,1,0,0,0,0,1)


def triangle(z):
    return bytes(80)+struct.pack("<I12fH",1,0,0,1,0,0,z,12,0,z,0,12,z,0)


def matrix(tag,translation=0,flip=False):
    values=list(IDENTITY)
    if flip:
        values[5]=values[10]=-1
        values[13]=12
    values[12]=translation
    cells="".join(f"<_{i//4}{i%4}>{value}</_{i//4}{i%4}>"
                  for i,value in enumerate(values))
    return f"<{tag}>{cells}</{tag}>"


def export(tooth=11,rotated=True):
    names=["UpperJaw.stl","LowerJaw.stl","Crown.stl"]
    mesh=[triangle(0),triangle(-1),triangle(0.5)]
    scan="".join(f"<ScanFile><FileName>{name}</FileName><FileHash>{sha256(data).hexdigest()}</FileHash>"
                 +matrix("TransformationMatrix")+"</ScanFile>" for name,data in zip(names[:2],mesh[:2]))
    xml=(f"<ConstructionInfo><DesignGUID>{uuid4()}</DesignGUID><ScanFiles>{scan}</ScanFiles>"
         f"<ConstructionFileList><ConstructionFile><Filename>{names[2]}</Filename>"
         f"<FileHashSHA256>{sha256(mesh[2]).hexdigest()}</FileHashSHA256>"
         f"<ToothNumbers><int>{tooth}</int></ToothNumbers>"+matrix("MatrixToScanDataFiles",9)+
         (matrix("ZRotationMatrix",-.75,flip=True) if rotated else "")+
         "</ConstructionFile></ConstructionFileList></ConstructionInfo>")
    return [dict(name=name,mimeType="application/octet-stream",buffer=data) for name,data in zip(names,mesh)]+[
        dict(name="Test.constructionInfo",mimeType="application/xml",buffer=xml.encode())]


def run(pw,peer,folder):
    f,visit,_,errors,browser=session(pw,peer)
    owner,controller,tech=[Fixture(peer,role) for role in ("email","controller","technician")]
    order,item=f["order"],f["item"]
    before=controller.request("quality-queue",item=item)
    def upload(from_folder=False):
        control=visit("email","orders/"+order+"?tab=work")
        control.get_by_role("button",name="Комплект 3D",exact=True).first.click()
        dialog=control.get_by_role("dialog")
        if from_folder:
            project=folder/"export"
            project.mkdir(exist_ok=True)
            data=export()
            for file in data:
                (project/file["name"]).write_bytes(file["buffer"])
            (project/"Previous.constructionInfo").write_bytes(data[-1]["buffer"])
            (project/"notes.txt").write_text("Local notes",encoding="utf-8")
            with control.expect_file_chooser() as picker:
                button(dialog,"Выбрать папку").click()
            picker.value.set_files(str(project))
            # The intercepted browser request omits bytes for disk-backed files.
            # Give the fixture's CGI proxy an in-memory copy of the same File.
            control.evaluate("""()=>{
                const send=XMLHttpRequest.prototype.send;
                XMLHttpRequest.prototype.send=function(data){
                    const mesh=data instanceof FormData&&data.has('layer_role')&&data.get('mesh');
                    if (!(mesh instanceof File)) return send.call(this,data);
                    mesh.arrayBuffer().then(buffer=>{
                        data.set('mesh',new File([buffer],mesh.name,{type:mesh.type}));
                        send.call(this,data);
                    });
                };
            }""")
            dialog.get_by_role("combobox",name="Файл конструкции").click()
            control.get_by_role("option",name="export/Test.constructionInfo",exact=True).click()
        else:
            button(dialog,"Загрузить новую версию").click()
            expect(button(dialog,"Выбрать папку")).to_be_visible()
            button(dialog,"Назад к модели").click()
            expect(dialog.get_by_label("3D-модель комплекта")).to_be_visible()
            button(dialog,"Загрузить новую версию").click()
            manual=dialog.locator('input[accept]')
            manual.set_input_files(export(26))
            expect(dialog.get_by_text("Зубы в наряде: 11. Зубы в экспорте exocad: 26. Выберите экспорт для этой позиции.",exact=True)).to_be_visible()
            expect(button(dialog,"Передать новую версию")).to_be_disabled()
            manual.set_input_files(export(rotated=False))
            expect(dialog.get_by_text("В экспорте нет ZRotationMatrix",exact=False)).to_be_visible()
            expect(button(dialog,"Передать новую версию")).to_be_disabled()
            files=export()
            manual.set_input_files([file for file in files if file["name"]!="Crown.stl"])
            expect(dialog.get_by_text("Проверьте файлы готовой реставрации: Crown.stl.",exact=False)).to_be_visible()
            manual.set_input_files(files)
        expect(dialog.locator("li").filter(has_text="Реставрация · Crown.stl").last).to_be_visible()
        button(dialog,"Предпросмотр комплекта").click()
        expect(dialog.get_by_label("3D-модель комплекта")).to_be_visible()
        button(dialog,"Назад").click()
        label="Передать новую версию" if button(dialog,"Передать новую версию").count() else "Передать на проверку"
        with control.expect_response(lambda res:"action=quality-model-publish" in res.url) as reply:
            button(dialog,label).click()
        assert reply.value.ok,reply.value.text()
        expect(dialog).to_have_count(0)
        control.get_by_role("button",name="Комплект 3D",exact=True).first.click()
        expect(dialog.get_by_label("3D-модель комплекта")).to_be_visible()
        expect(button(dialog,"Выбрать папку")).to_have_count(0)
        control.context.unroute_all(behavior="wait")
        return controller.request("quality-models",order=order,item=item)["current"]

    model=upload(from_folder=True)
    assert len(model["files"])==3 and model["files"][0]["layer"]["matrix"][12]==.75
    layer_data=model["files"][0]["layer"]
    assert layer_data["matrix"][10]==-1 and layer_data["matrix"][13]==12
    assert layer_data["source"][12]==-.75 and model["files"][1]["layer"]["matrix"]==list(IDENTITY)
    assert all(row["layer"]["registered"] for row in model["files"])
    assert all(row["layer"]["frame"]=="dentalcad-scene-v2" for row in model["files"])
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
    review=view.get_by_role("dialog")
    confirm=button(review,"Подтвердить качество")
    canvas=review.get_by_label("3D-модель комплекта")
    expect(canvas).to_be_visible()
    def scene_pixels():
        # Compare the central model area without the floating controls, focus
        # ring or anti-aliased edges of the surrounding modal.
        image=Image.open(BytesIO(canvas.screenshot(animations="disabled"))).convert("RGB")
        w,h=image.size
        return image.crop((w//8,h//8,w*7//8,h*7//8))
    def bottom_view():
        button(review,"Снизу").click()
        expect(button(review,"Снизу")).to_have_attribute("aria-pressed","true")
        # Move off the floating view controls before comparing exact pixels.
        view.mouse.move(0,0)
        view.evaluate("()=>document.fonts.ready")
        return scene_pixels()
    original=bottom_view()
    rect=canvas.bounding_box()
    x,y=rect["x"]+rect["width"]/2,rect["y"]+rect["height"]/2
    view.mouse.move(x,y)
    view.mouse.down()
    view.mouse.move(x+80,y+90,steps=12)
    view.mouse.up()
    view.mouse.move(0,0)
    assert ImageChops.difference(original,scene_pixels()).getextrema()[0][1]>30
    restored=bottom_view()
    delta=ImageChops.difference(original,restored)
    if delta.getbbox():
        original.save(folder/"bottom-original.png")
        restored.save(folder/"bottom-reset.png")
        raise AssertionError((delta.getbbox(),delta.getextrema()))
    layer=review.get_by_role("checkbox",name=re.compile("Нижняя челюсть"))
    layer.uncheck()
    layer.check()
    button(review,"На челюсти").click()
    expect(layer).not_to_be_checked()
    button(review,"Прикус").click()
    expect(layer).to_be_checked()
    button(review,"Анализ").click()
    expect(button(review,"Измерить расстояние")).to_be_visible()
    button(review,"Показать карту зазоров").click()
    expect(review.get_by_role("list",name="Шкала зазоров")).to_be_visible()
    button(review,"Слои").click()
    expect(layer).not_to_be_checked()
    button(review,"Анализ").click()
    button(review,"Скрыть карту").click()
    expect(review.get_by_role("list",name="Шкала зазоров")).to_have_count(0)
    review.get_by_role("combobox",name="Проверка",exact=True).click()
    view.get_by_role("option",name="Пересечения поверхностей").click()
    button(review,"Найти пересечения").click()
    expect(review.get_by_text("В текущем положении пересечений поверхностей не найдено.")).to_be_visible()
    button(review,"Весь комплект").click()
    button(review,"Слои").click()
    expect(layer).to_be_checked()
    view.set_viewport_size(dict(width=390,height=844))
    assert view.evaluate("document.documentElement.scrollWidth <= innerWidth+1")
    assert review.evaluate("el=>el.scrollWidth <= el.clientWidth+1")
    button(review,"Приёмка").click()
    expect(confirm).to_be_disabled()
    button(review,"Вернуть на доработку").click()
    expect(review.get_by_label("Причина доработки")).to_be_visible()
    button(review,"Отмена").click()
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
