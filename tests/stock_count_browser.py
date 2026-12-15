"""Disposable --stock-count lab. One browser page throughout each check."""
import re
from uuid import uuid4


def fixture(f):
    from stock_search_browser import fixture as stock
    users,ctx=stock(f,include_foreign=True)
    owner,store,buyer=users["email"],users["store"],users["buyer"]
    def new(sku):
        return owner.request("material",dict(name="Материал "+sku,sku=sku,unit="г",minimum="3",target="10"))["id"]
    for i in range(5): new("QA-"+str(i))
    mid=new("QA-5")
    def count(sku,label,quantity):
        item=next(r for r in store.request("stock",count="1") if r["sku"]==sku and r["label"]==label)
        return dict(material=item["material"],lot_id=item["lot_id"],revision=item["revision"],quantity=quantity)
    outsider=users.pop("foreign")
    first=count("QA-5",None,"2,502")
    body=dict(lines=[first])
    buyer.request("stock",count="1",expect=403)
    buyer.request("stock-count",body,expect=403)
    outsider.request("stock-count",body,expect=409)
    store.request("stock-count",dict(lines=[first,first]),expect=422)
    store.request("stock-count",dict(lines=[dict(first,quantity="-1")]),expect=422)
    store.request("stock-count",dict(lines=[dict(first,quantity="1,0001")]),expect=422)
    bad=count("SYN-ZR","A","2")
    store.request("stock-count",dict(lines=[count("ZZ-PMM","M","4"),bad]),expect=409)
    assert next(r for r in store.request("stock") if r["sku"]=="ZZ-PMM")["stock"]==1000
    key=str(uuid4())
    for _ in range(2):
        assert store.request("stock-count",body,key=key)==dict(saved=1)
    owner.request("stock-count",body,expect=409)
    material=store.request("material",id=mid)
    assert material["stock"]==2502 and len(material["lots"])==1
    assert material["lots"][0]["unit_cost"] is None
    old=count("SYN-ZR","A","10")
    b=count("SYN-ZR","B","1")
    assert owner.request("stock-count",dict(lines=[b,old]))==dict(saved=2)
    store.request("stock-count",dict(lines=[old]),expect=409)
    zr=store.request("material",id=ctx["zr"])
    assert zr["stock"]==11000 and zr["reserved"]==3000 and int(zr["blocked_quantity"])==1000
    assert {x["label"]:x["remaining_cost"] for x in zr["lots"]}=={"A":120000,"B":12500}
    assert sorted(x["kind"] for x in zr["movements"] if x["kind"].startswith("count_"))==["count_in","count_out"]
    latest=owner.request("notifications")
    assert len(latest["rows"])>5 and latest["rows"][0]["type"]=="stock"
    ctx.update(notices=latest["rows"][:5],unread=latest["unread"])
    print("PASS stock count permissions, stale versions, rollback, replay, lots, values and reserves",flush=True)
    return users,ctx


def run(pw,peer,folder):
    from isolated_browser_client import session,expect,button
    f,visit,saved,errors,browser=session(pw,peer)
    try:
        p=visit("email","stock")
        button(p,"Внести остатки").click()
        expect(p.get_by_role("navigation",name="Разделы склада")).to_have_count(0)
        expect(button(p,"Добавить материал")).to_have_count(0)
        expect(p.get_by_role("dialog")).to_have_count(0)
        register=p.get_by_role("region",name="Остатки",exact=True)
        expect(register.locator('table.stock-register td[data-label="На складе"] input')).to_have_count(10)
        fields=register.get_by_role("textbox",name=re.compile("^По факту"))
        expect(fields).to_have_count(10)
        for width in (1440,390,320):
            p.set_viewport_size(dict(width=width,height=820))
            assert register.evaluate("e=>e.scrollWidth<=e.clientWidth+1"),width
            p.screenshot(path=folder/f"Dental-count-{width}.png",animations="disabled")
        search=register.get_by_role("searchbox")
        search.fill("QA")
        expect(fields).to_have_count(6)
        fields.first.fill("1,234")
        fields.first.press("Enter")
        expect(fields.nth(1)).to_be_focused()
        fields.nth(1).fill("12")
        fields.nth(1).press("Shift+Enter")
        expect(fields.first).to_be_focused()
        fields.last.fill("-1")
        expect(register.get_by_text(re.compile("Введите 0"))).to_be_visible()
        expect(button(register,"Сохранить · 2")).to_be_disabled()
        fields.last.fill("0")
        button(register,"Отмена").click()
        button(p,"Продолжить ввод").click()
        search.fill("QA-0")
        expect(fields.first).to_have_value("1,234")
        with p.expect_response(lambda r:"action=stock-count" in r.url) as reply:
            button(register,"Сохранить · 3").click()
        assert reply.value.json()==dict(saved=3),reply.value.json()
        expect(fields).to_have_count(0)
        expect(button(p,"Внести остатки")).to_be_visible()
        table=p.locator("table.stock-register")
        def row(sku):return table.locator("tbody tr").filter(has_text=sku)
        expect(row("QA-0").locator('[data-label="На складе"]')).to_have_text("1,234 г")
        expect(row("QA-1").locator('[data-label="Статус"]')).to_have_text("В наличии")
        expect(row("QA-5").locator('[data-label="На складе"]')).to_have_text("0 г")
        assert row("QA-1").locator("progress").evaluate("e=>e.value")==1
        p.set_viewport_size(dict(width=1440,height=900))
        p.get_by_role("searchbox",name="Найти материал").fill("SYN-ZR")
        button(p,"Внести остатки").click()
        expect(fields).to_have_count(2)
        button(register,"Сбросить фильтры").click()
        expect(fields).to_have_count(10)  # Zero-balance materials still have an input.
        button(register,"Отмена").click()
        for role in ("store","buyer"):
            p.context.close()
            p=visit(role,"stock")
            expect(p.get_by_role("searchbox",name="Найти материал")).to_be_visible()
            expect(button(p,"Внести остатки")).to_have_count(int(role=="store"))
        assert not errors,errors
        print("PASS multi-line counts, focus, filters, zero, decimal, cancel, phone, owner and staff",flush=True)
    except Exception:
        print(errors,p.locator("body").inner_text()[-450:],flush=True)
        p.screenshot(path=folder/"Dental-count-error.png")
        raise
    finally:
        browser.close()


if __name__=="__main__":
    from isolated_browser_client import launch
    launch(run)
