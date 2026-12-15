"""Dental mailbox adapter. One operation per process, secrets only on stdin."""
import email.policy
import imaplib
import json
import re
import runpy
import smtplib
import ssl
import subprocess
import sys
from email.message import EmailMessage
from email.parser import BytesParser
from email.utils import formatdate
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SERVERS = {
    "netangels": ("mail.netangels.ru", "mail.netangels.ru", True),
    "yandex": ("smtp.yandex.ru", "imap.yandex.ru", False),
    "mailru": ("smtp.mail.ru", "imap.mail.ru", False),
    "gmail": ("smtp.gmail.com", "imap.gmail.com", False),
}


def submit(account, message=None):
    host, _, starttls = SERVERS[account["provider"]]
    address = account["address"]
    context = ssl.create_default_context()
    smtp = (smtplib.SMTP(host, 465, timeout=8) if starttls else
            smtplib.SMTP_SSL(host, 465, timeout=8, context=context))
    try:
        if starttls:
            smtp.starttls(context=context)
        smtp.login(address, account["password"])
        if message is None:
            return {"status": "ok"}
        mail = EmailMessage(policy=email.policy.SMTP)
        mail["From"] = mail["Reply-To"] = address
        mail["To"] = message["recipient"]
        mail["Subject"] = message["subject"]
        mail["Date"] = formatdate(usegmt=True)
        mail["Message-ID"] = "<{}@{}>".format(message["id"], address.rsplit("@", 1)[1])
        mail.set_content(message["body"])
        try:
            smtp.send_message(mail, from_addr=address, to_addrs=[message["recipient"]])
        except (smtplib.SMTPResponseException, smtplib.SMTPRecipientsRefused):
            return {"status": "failed"}
        except Exception:
            # DATA may already have been accepted. Never queue another copy.
            return {"status": "unknown"}
        return {"status": "ok"}
    finally:
        try:
            smtp.quit()
        except Exception:
            smtp.close()


def ok(response):
    status, data = response
    if status != "OK":
        raise RuntimeError("IMAP")
    return data


def fetch(box, uid, spec):
    parts = ok(box.uid("FETCH", str(uid), spec))
    for part in parts:
        if isinstance(part, tuple):
            return part
    if any(parts):
        raise RuntimeError("Missing message")
    return b"", b""  # Expunged between SEARCH and FETCH.


def inspect(box, account, cursor):
    version = int(box.response("UIDVALIDITY")[1][0])
    last = int(box.response("UIDNEXT")[1][0]) - 1
    result = dict(status="ok", version=version, uid=last, received=False)
    if not cursor or int(cursor["version"]) != version:
        return result  # A new mailbox starts at the end of INBOX.
    result["uid"] = int(cursor["uid"])
    if last <= result["uid"]:
        return result
    uids = ok(box.uid("SEARCH", None, "UID", "{}:{}".format(result["uid"]+1, last)))[0]
    reader = runpy.run_path(str(ROOT / "scripts" / "receive-supplier-mail.py"))
    for uid in sorted(int(v) for v in (uids or b"").split() if result["uid"] < int(v) <= last)[:15]:
        info, raw = fetch(box, uid, "(RFC822.SIZE BODY.PEEK[HEADER.FIELDS (FROM MESSAGE-ID IN-REPLY-TO)])")
        result["uid"] = uid
        if not raw:
            continue
        header = BytesParser(policy=email.policy.default).parsebytes(raw, headersonly=True)
        try:
            senders = header["From"].addresses
            if len(senders) != 1 or header["From"].defects:
                continue
            sender = senders[0].addr_spec.lower()
        except (AttributeError, ValueError, IndexError):
            continue
        if cursor.get("test") and sender == account["address"].lower():
            expected = "<dental-test-{}@{}>".format(cursor["test"], sender.rsplit("@", 1)[1])
            # A folded Message-ID can retain whitespace after the header colon.
            if str(header.get("Message-ID", "")).strip().lower() == expected:
                result["received"] = True
        refs = {ref.lower() for ref in reader["REPLY"].findall(str(header.get("In-Reply-To", "")))}
        if len(refs) != 1 or cursor["requested"].get(next(iter(refs))) != sender:
            continue
        size = re.search(rb"RFC822\.SIZE (\d+)", info)
        if not size or int(size[1]) > reader["MAX_MESSAGE"]:
            continue
        _, raw = fetch(box, uid, "(BODY.PEEK[])")
        if not raw or len(raw) > reader["MAX_MESSAGE"]:
            continue
        invoice = reader["parse_invoice"](raw)
        if not invoice or invoice["sender"].lower() != sender or set(invoice["replies"]) != refs:
            continue
        invoice.update(mailbox_lab=account["lab"], connection_id=cursor["connection"])
        subprocess.run(["php8.5", str(ROOT / "server" / "import-purchase-invoice.php")],
                       input=json.dumps(invoice).encode(), stdout=subprocess.DEVNULL, check=True, timeout=15)
    return result


def perform(request):
    account = request["account"]
    if request["operation"] == "send":
        return submit(account, request["message"])
    if request["operation"] == "probe":
        submit(account)
    host = SERVERS[account["provider"]][1]
    with imaplib.IMAP4_SSL(host, 993, timeout=8, ssl_context=ssl.create_default_context()) as box:
        ok(box.login(account["address"], account["password"]))
        ok(box.select("INBOX", readonly=True))
        return inspect(box, account, request.get("cursor"))


if __name__ == "__main__":
    try:
        output = perform(json.load(sys.stdin))
    except Exception:
        output = {"status": "failed"}
    print(json.dumps(output))
