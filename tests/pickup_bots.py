import json
import subprocess
import uuid

from smoke import Client, owner_token


def fixture(email, channel, action, **data):
    return json.loads(subprocess.check_output(
        ["php8.5", "tests/pickup_bot_fixture.php"],
        input=json.dumps(dict(email=email, channel=channel, action=action, **data)).encode(),
    ))


def telegram(sender, number, value, chat_type="private"):
    return dict(update_id=number, message=dict(
        chat=dict(type=chat_type, id=sender), text=value, **{"from": dict(id=sender, is_bot=False)},
    ))


def max_message(sender, number, value, chat_type="dialog"):
    return dict(update_type="message_created", message=dict(
        recipient=dict(chat_type=chat_type), sender=dict(user_id=sender, is_bot=False),
        body=dict(mid=f"message-{number}", text=value),
    ))


def max_start(sender, number, code):
    return dict(update_type="bot_started", timestamp=1700000000000 + number,
                user=dict(user_id=sender, is_bot=False), payload=code)


def main():
    with open("server/private/browser-fixture.json", encoding="utf-8") as file:
        password = json.load(file)["password"]
    alpha, beta, buyer = Client(), Client(), Client()
    alpha.register("QA бот A", owner_token(), password)
    beta.register("QA бот B", owner_token(), password)
    first = alpha.request("clinic", dict(name="QA клиника A"))["id"]
    second = beta.request("clinic", dict(name="QA клиника B"))["id"]
    buyer.register("QA оператор", alpha.request("invite", dict(id=first))["token"], password)
    who = buyer.session()
    invitation = beta.request("clinic-workspace-invite", dict(clinic=second, email=who["email"]))["token"]
    buyer.request("workspace-accept", dict(token=invitation))
    membership = buyer.session()
    for label in ("A", "B"):
        beta.request("clinic-branch", dict(clinic=second, name=f"QA филиал {label}", address=f"QA адрес {label}",
            contact=f"QA контакт {label}", opens_at="10:00", closes_at="12:00"))
    alpha.request("pickup-bot-settings", expect=403)
    statuses = buyer.request("pickup-bot-settings")
    assert {row["channel"] for row in statuses} == {"telegram", "max"}
    for status in statuses:
        assert not status["linked"]
        if not status["enabled"]:
            buyer.request("pickup-bot-connect", dict(channel=status["channel"]), expect=409)
            buyer.request("pickup-bot-webhook", {"ignored": True}, channel=status["channel"], expect=404)

    sender = uuid.uuid4().int % 2_000_000_000 + 1
    for channel, message, start in (
        ("telegram", telegram, lambda sender, number, code: telegram(sender, number, "/start " + code)),
        ("max", max_message, max_start),
    ):
        expired = fixture(who["email"], channel, "code", expired=True)
        used = fixture(who["email"], channel, "updates", updates=[start(sender, 1, expired)])
        assert "недействительна" in used[0]
        code = fixture(who["email"], channel, "code")
        pickup = ["/pickup", "2", "2", "01.12.2038", "1", "1", "2", "Подтвердить"]
        updates = [start(sender, 2, code), start(sender + 1, 3, code),
                   message(sender, 4, "/pickup", "chat")]
        updates.extend(message(sender, i, value) for i, value in enumerate(pickup, 5))
        updates += [updates[-1], message(sender, 13, "Подтвердить")]
        replies = fixture(who["email"], channel, "updates", updates=updates)
        assert "подключён" in replies[0] and "недействительна" in replies[1] and replies[2] is None
        assert "QA бот A" in replies[3] and "QA бот B" in replies[3]
        assert "QA филиал A" in replies[4] and "QA филиал B" in replies[4]
        assert "QA адрес B" in replies[5] and "10:00–12:00" in replies[6] and "QA контакт B" in replies[7]
        assert "Отправлений: 2" in replies[9]
        assert "создана" in replies[10] and replies[10] == replies[11] and "уже создана" in replies[12]
        rows = [row for row in beta.request("logistics") if row["pickup_channel"] == channel]
        assert len(rows) == 1
        row = rows[0]
        assert row["address"] == "QA адрес B" and row["contact"] == "QA контакт B"
        assert row["shipment_count"] == 2 and row["order_id"] is None
        assert not alpha.request("logistics")
        assert next(row for row in buyer.request("pickup-bot-settings") if row["channel"] == channel)["linked"]
        if channel == "telegram":
            buyer.request("pickup-bot-disconnect", dict(channel=channel))
            detached = fixture(who["email"], channel, "updates", updates=[message(sender, 14, "/pickup")])
            assert "привяжите" in detached[0]

    sequence = ["/pickup", "2", "1", "02.12.2038", "1", "1", "1"]
    fixture(who["email"], "max", "updates", updates=[max_message(sender, i, value) for i, value in enumerate(sequence, 20)])
    beta.request("clinic-workspace-revoke", dict(clinic=second, id=membership["id"]))
    fixture(who["email"], "max", "updates", updates=[max_message(sender, 27, "Подтвердить")])
    assert len(beta.request("logistics")) == 2
    print("OK: Telegram and MAX envelopes, private chats, one-time codes, workspace and branch choice, deduplication, revocation")


if __name__ == "__main__":
    main()
