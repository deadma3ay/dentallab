"""Owner-defined parameters apply to every new item and to incomplete doctor requests."""
from journal_shift import toggle
from supply_roles import sign_in
from tariff_items import setup_tariff


def exercise():
    f=setup_tariff()
    owner,admin,doctor=[sign_in(f[k],f["password"]) for k in ("email","administrator","doctor")]
    scope=dict(clinic=f["clinic"],doctor_id=f["doctors"][1])
    kit=f["kit"]
    def spec(**attrs):
        revision=owner.request("catalog",id=kit)["tariff_revision"]
        return dict(id=kit,sku="KIT",name="Комплект кап",unit="компл.",price="3200",journal_kind="kit",
                    tariff_revision=revision,**attrs)
    def rate():
        return admin.request("journal-quote",catalog_id=kit,**scope)
    def row(**values):
        return dict(catalog_id=kit,kind="kit",quantity=1,teeth=[],version=rate()["version"],input_kinds=["digital"],**values)
    def send(work,expect=200):
        return admin.request("journal-create",dict(scope,branch=f["branch"],handover_mode="self",
            due_on=f["due"],works=[work]),expect=expect)
    def save(**fields):
        return owner.request("catalog-item",spec(**fields))
    def card(oid):
        return admin.request("journal",id=oid)
    before=row()
    assert rate()["shade_rule"]=="auto"
    rules=dict(implant_mode="hidden",shade_rule="hidden",material_rule="required")
    for actor in admin,doctor:
        actor.request("catalog-item",spec(**rules),expect=403)
    for invalid in [dict(shade_rule="guess"),dict(material_rule="hidden",material="ПММА"),
                    dict(implant_mode="hidden",implant_required=True),dict(material_rule=False),dict(implant_mode="always")]:
        owner.request("catalog-item",spec(**invalid),expect=422)
    save(**rules)
    assert rate()["implant_hidden"] and not rate()["implant_required"]
    send(before,409)
    current=row(material="Полимер")
    for bad in [dict(material=" "),dict(implant_system="Запрет"),dict(shade="A2"),dict(material="а"*81)]:
        send(dict(current,**bad),422)
    first=send(current)["id"]
    pos,=card(first)["items"]
    assert pos["material"]=="Полимер" and not pos["shade"] and not pos["implant_system"]
    print("PASS owner rules, invalid combinations, stale version, hidden inputs, required material")
    data=dict(title="Заказ комплекта",source="digital",priority="normal",branch=f["branch"],due_on=f["due"])
    def apply(values,expect=200):
        quote=doctor.request("catalog",basket=kit+":1")
        return doctor.request("new-order",dict(data,basket_version=quote["version"],
            items=[dict(catalog_id=kit,quantity=1,**values)]),expect=expect)
    apply(dict(implant_system="QA 1"),422)
    apply(dict(shade="A1"),422)
    oid=apply({})["id"]
    def intake():
        return card(oid)["intake"]
    info=intake()
    missing,=info["missing"]
    assert missing["fields"]==["material"] and card(oid)["command"]=="clarify"
    admin.request("status",dict(id=oid,status="accepted",handover_mode="self",intake_version=info["version"]),expect=409)
    ask=admin.request("order-clarify",dict(id=oid,recipient_id=doctor.session()["id"],question="Уточните материал",
        intake_version=info["version"]))
    def reply(values,expect=200):
        doctor.request("order-clarification-answer",dict(id=oid,request_id=ask["id"],
            answers=[dict(item_id=missing["item_id"],**values)]),expect=expect)
    for invalid in [dict(material=""),dict(material="а"*81),dict(material="ПММА",shade="A2")]:
        reply(invalid,422)
    reply(dict(material="ПММА"))
    actual=intake()
    assert not actual["missing"]
    admin.request("status",dict(id=oid,status="accepted",handover_mode="self",intake_version=actual["version"]))
    assert doctor.request("order",id=oid)["items"][0]["material"]=="ПММА"
    print("PASS request held until the doctor answers only the missing material, acceptance preserves the answer")
    save(implant_mode="required",shade_rule="required",material_rule="hidden")
    work=row(implant_system="QA 1",shade="A3")
    for bad in [dict(shade=""),dict(implant_system=""),dict(material="ПММА")]:
        send(dict(work,**bad),422)
    later=send(work)["id"]
    unit,=card(later)["items"]
    assert (unit["shade"],unit["implant_system"],unit["material"])==("A3","QA 1","")
    review=admin.request("journal-repeat-preview",id=first)
    ident=review["items"][0]["id"]
    admin.request("journal-repeat",dict(id=first,version=review["version"],item_ids=[ident],keep_doctor=False,
                  parameters={ident:["material"]}),expect=422)
    save(shade_rule="optional",material="Полимер из каталога",material_rule="required",implant_mode="optional")
    fixed=send(row())["id"]
    assert card(fixed)["items"][0]["material"]=="Полимер из каталога"
    assert card(first)["items"][0]["material"]=="Полимер" and card(oid)["items"][0]["material"]=="ПММА"
    assert card(later)["items"][0]["shade"]=="A3"
    print("PASS required shade and implant, fixed material, no forbidden repeat or historical edits")
    f["work_fields_order"]=later
    return f


if __name__=="__main__":
    f=exercise()
    toggle(f["lab"],False)
