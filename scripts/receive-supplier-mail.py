import argparse
import base64
import email.policy
import fcntl
import hashlib
import imaplib
import json
import os
import re
import ssl
import subprocess
import sys
from email.errors import MessageError
from email.parser import BytesParser
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
PRIVATE = ROOT / "server" / "private"
CONFIG = PRIVATE / "procurement-inbox.json"
CURSOR = PRIVATE / "procurement-inbox-cursor.json"
MAX_PDF = 4 * 1024 * 1024
MAX_MESSAGE = 24 * 1024 * 1024
UUID = r"[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}"
MARKER = re.compile(r"\[DL-(" + UUID + r")\]", re.I)
REPLY = re.compile(r"<(" + UUID + r")@[^<>\s]+>", re.I)


def parse_invoice(raw):
    try:
        message = BytesParser(policy=email.policy.default).parsebytes(raw)
        sender = message.get_all("From", [])
        if len(sender) != 1 or len(sender[0].addresses) != 1 or sender[0].defects:
            return None
        sender = sender[0].addresses[0].addr_spec
        if not re.fullmatch(r"[^\s<>@]+@[^\s<>@]+", sender) or len(sender) > 254:
            return None
        batches = sorted({match.lower() for match in MARKER.findall(str(message.get("Subject", "")))})
        replies = sorted({match.lower() for match in REPLY.findall(str(message.get("In-Reply-To", "")))})
        if len(batches) > 4 or len(replies) > 4:
            batches, replies = [], []
        files = []
        for part in pdf_parts(message):
            name = part.get_filename() or "invoice.pdf"
            name = re.sub(r"[\x00-\x1f\x7f/\\]", "_", name).strip() or "invoice.pdf"
            pdf = part.get_payload(decode=True)
            if not pdf or len(pdf) > MAX_PDF or not pdf.startswith(b"%PDF-") or not pdf.rstrip().endswith(b"%%EOF"):
                continue
            files.append({"name": name[:160], "base64": base64.b64encode(pdf).decode("ascii")})
            if len(files) == 4:
                break
        return {"sender": sender, "batches": batches, "replies": replies, "files": files,
                "message_hash": hashlib.sha256(raw).hexdigest()}
    except (AttributeError, MessageError, ValueError, RecursionError):
        return None


def pdf_parts(message):
    if message.get_content_maintype() == "multipart":
        for part in message.iter_parts():
            yield from pdf_parts(part)
    elif message.get_content_type() == "application/pdf":
        yield message
    elif (message.get_content_type() == "application/octet-stream"
          and (message.get_filename() or "").lower().endswith(".pdf")):
        yield message


def import_message(raw, lab_id=None):
    data = parse_invoice(raw) if len(raw) <= MAX_MESSAGE else None
    if data is None:
        return 0
    if lab_id:
        data["mailbox_lab"] = lab_id
    elif not data["batches"] and not data["replies"]:
        return 0
    result = subprocess.run(["php8.5", str(ROOT / "server" / "import-purchase-invoice.php")],
                            input=json.dumps(data).encode(), stdout=subprocess.PIPE, check=True, timeout=30)
    return int(result.stdout)


def require_ok(result):
    status, data = result
    if status != "OK":
        raise RuntimeError("IMAP operation failed")
    return data


def poll(config):
    with (PRIVATE / "procurement-inbox.lock").open("a") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return
        with imaplib.IMAP4_SSL(config["host"], config.get("port", 993), timeout=15,
                              ssl_context=ssl.create_default_context()) as mailbox:
            require_ok(mailbox.login(config["username"], config["password"]))
            require_ok(mailbox.select("INBOX", readonly=True))
            uid_version = mailbox.response("UIDVALIDITY")[1][0]
            if not uid_version or not uid_version.isdigit():
                raise RuntimeError("IMAP UIDVALIDITY is unavailable")
            version = int(uid_version)
            cursor = json.loads(CURSOR.read_text()) if CURSOR.exists() else {}
            source = [config["host"], config.get("port", 993), config["username"], version]
            last_uid = cursor["uid"] if cursor.get("source") == source else 0
            uids = require_ok(mailbox.uid("SEARCH", None, "UID", f"{last_uid+1}:*"))[0]
            added = 0
            for uid in sorted(int(value) for value in (uids or b"").split() if int(value) > last_uid)[:15]:
                response = require_ok(mailbox.uid("FETCH", str(uid), "(RFC822.SIZE)"))
                description = b" ".join(part for part in response if isinstance(part, bytes))
                size = re.search(rb"RFC822\.SIZE (\d+)", description)
                if size is None:
                    if any(part for part in response):
                        raise RuntimeError("IMAP message size is unavailable")
                elif int(size[1]) <= MAX_MESSAGE:
                    response = require_ok(mailbox.uid("FETCH", str(uid), f"(BODY.PEEK[]<0.{MAX_MESSAGE+1}>)"))
                    payloads = [part[1] for part in response if isinstance(part, tuple)]
                    if len(payloads) != 1 or len(payloads[0]) != int(size[1]):
                        raise RuntimeError("IMAP message data is incomplete")
                    added += import_message(payloads[0], config.get("lab_id"))
                staged = CURSOR.with_suffix(".next")
                staged.write_text(json.dumps({"source": source, "uid": uid}))
                staged.replace(CURSOR)
            print(f"Supplier invoice files added: {added}")


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser()
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--check", action="store_true")
    mode.add_argument("--poll", action="store_true")
    mode.add_argument("--file", type=Path)
    args = parser.parse_args()
    if args.file is not None:
        with args.file.open("rb") as file:
            print(f"Supplier invoice files added: {import_message(file.read(MAX_MESSAGE+1))}")
        return
    if not CONFIG.exists():
        if args.check:
            print("Supplier invoice mailbox: not configured")
            return
        raise RuntimeError("Supplier invoice mailbox is not configured")
    config = json.loads(CONFIG.read_text())
    if "lab_id" in config and not re.fullmatch(UUID, str(config["lab_id"])):
        raise RuntimeError("Invalid lab for the dedicated inbox")
    if CONFIG.stat().st_mode & 0o077 or not all(isinstance(config.get(key), str) and config[key]
                                                for key in ("host", "username", "password")):
        raise RuntimeError("Mailbox configuration is invalid or accessible to other users")
    if args.check:
        print("Supplier invoice mailbox: configured")
    else:
        poll(config)


if __name__ == "__main__":
    try:
        main()
    except (OSError, RuntimeError, ValueError, imaplib.IMAP4.error, subprocess.SubprocessError) as error:
        print(f"Supplier invoice worker failed: {type(error).__name__}", file=sys.stderr)
        raise SystemExit(1)
