"""Run in the disposable CGI root of v3_blockers only. Never contacts an update server."""
import json
import os
from pathlib import Path
import time
from journal_shift import setup
from supply_roles import sign_in


def run():
    base = Path.cwd()
    if (os.environ.get("DENTAL_TEST_ORIGIN") != "https://dental.invalid"
        or base.parent != Path("/tmp") or not base.name.startswith("dental-check-")):
        raise RuntimeError("Requires disposable CGI test root")
    f = setup()
    owner = sign_in(f["email"], f["password"])
    tech = sign_in(f["technician"], f["password"])
    def status():
        return owner.request("notifications", summary="1", cad="1")["cad"]
    assert status()["issue"] == "unavailable"
    private = base / "server/private"
    config = private / "cad-scanner.ini"
    record = private / "cad/updates.json"
    app = base / "tooling/clamav"
    app.mkdir(parents=True)
    (base / "scripts").mkdir()
    trigger = base / "scripts/update-cad-signatures.sh"
    trigger.write_text('test "$1" = "--activity" && echo one >> tooling/clamav/count\n', encoding="ascii")
    (app / "on-activity").touch()
    db = app / "db"
    db.mkdir()
    config.write_text('binary="/usr/bin/false"\n' + "".join(k+'="'+str(db)+'"\n' for k in ("certs","library_path","database")))
    now = int(time.time())
    def header(stamp):
        return f"ClamAV-VDB:TEST:51:1:90:hash:sig:builder:{stamp}".encode().ljust(512) + b"fixture"
    (db / "main.cvd").write_bytes(header(now-366*86400))
    daily = db / "daily.cvd"
    daily.write_bytes(header(now-600))
    assert status()["issue"] == "overdue"
    for _ in range(25):
        if (app / "count").exists():
            break
        time.sleep(0.1)
    assert (app / "count").read_text().splitlines() == ["one"]
    assert "cad" not in tech.request("notifications",summary="1",cad="1")
    assert "cad" not in owner.request("notifications",summary="1")
    state = dict(started=now,checked=now,channel="image",version=51,released=now-600,result="checked")
    def check(**attrs):
        record.write_text(json.dumps({**state,**attrs}))
        return status()
    ok = check()
    assert ok["available"] and ok["issue"] is None and ok["source"]=="image" and str(base) not in str(ok)
    assert check(channel="freshclam")["source"]=="freshclam"
    assert check(version=52)["issue"]=="overdue"
    assert check(result="running")["running"]
    assert check(result="running",started=now-900)["issue"]=="failed"
    assert check(result="failed")["issue"]=="failed"
    assert check(checked=now-172810)["issue"]=="overdue"
    os.utime(daily, (now-30*86400, now-30*86400))
    assert check()["available"]
    daily.write_bytes(header(now-4*86400))
    assert check(released=now-4*86400)["issue"]=="old"
    daily.write_bytes(header(now-12*86400))
    assert check()["issue"]=="expiring"
    daily.write_bytes(header(now-14*86400))
    os.utime(daily,(now,now))
    assert check()["issue"]=="expired" and not check()["available"]
    daily.write_bytes(header(now+86400))
    assert not status()["available"]
    daily.write_bytes(b"malformed")
    assert not status()["available"]
    daily.write_bytes(header(now-600))
    other = db / "daily.cld"
    other.write_bytes(daily.read_bytes())
    assert not status()["available"]
    daily.unlink()
    assert status()["available"]
    assert (app / "count").read_text().splitlines()==["one"]
    for file in (record,config,trigger,app / "on-activity",private / "cad/dispatch.lock"):
        file.unlink(missing_ok=True)
    print("CAD OK. One activity trigger. Owner scope, signed release time field, mtime independent, CLD, missing, expired, failed, overdue, stalled and fallback status.")


if __name__=="__main__":
    run()
