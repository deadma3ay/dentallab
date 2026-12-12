"""Refresh Dental's private ClamAV signatures. No case files or Docker runtime needed."""
import argparse
import contextlib
import ctypes
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tarfile
import tempfile
import time
from urllib.request import HTTPRedirectHandler, Request, build_opener

APP = Path(__file__).resolve().parents[1]
HOME = APP / "tooling/clamav"
DB = HOME / "db"
ROOT = HOME / "root/usr/local"
STORE = APP / "server/private/cad"
STATE = STORE / "updates.json"
DAY = 86400
NAMES = ("daily", "main", "bytecode")
MAX_LAYER = 170 * 1024**2
REGISTRY = "https://registry-1.docker.io/v2/clamav/clamav/"
MEDIA = ("application/vnd.oci.image.index.v1+json, application/vnd.oci.image.manifest.v1+json, "
         "application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json")


class HttpsOnly(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if not newurl.startswith("https://"):
            raise ValueError("protocol")
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def fetch(url, token=None):
    req = Request(url, headers={"Accept": MEDIA if token else "application/json"})
    if token:
        req.add_unredirected_header("Authorization", "Bearer " + token)
    return build_opener(HttpsOnly()).open(req, timeout=30)


def digest(value):
    if not re.fullmatch("sha256:[a-f0-9]{64}", value):
        raise ValueError("digest")
    return value


def document(token, ref, expected=None):
    with fetch(REGISTRY + ref, token) as response:
        raw = response.read(1024**2)
        sha = digest(expected or response.headers.get("Docker-Content-Digest", ""))
        if "sha256:" + hashlib.sha256(raw).hexdigest() != sha:
            raise ValueError("manifest checksum")
        return json.loads(raw), sha


def image(token):
    # This vendor tag publishes the newest database snapshot. Never run its binaries.
    manifest, sha = document(token, "manifests/unstable")
    if "manifests" in manifest:
        ref = next(x for x in manifest["manifests"] if x.get("platform", {}).get("os") == "linux"
                   and x["platform"]["architecture"] == "amd64")
        sha = digest(ref["digest"])
        manifest, sha = document(token, "manifests/" + sha, sha)
    config_sha = digest(manifest["config"]["digest"])
    config, _ = document(token, "blobs/" + config_sha, config_sha)
    history = [h.get("created_by", "") for h in config["history"] if not h.get("empty_layer")]
    layers = [item for item, line in zip(manifest["layers"], history, strict=True)
              if "/var/lib/clamav" in line and 1_000_000 < item["size"] <= MAX_LAYER]
    if not layers:
        raise ValueError("database layer")
    return sha, max(layers, key=lambda x: x["size"])


def extract(archive, directory):
    wanted = {"var/lib/clamav/" + name + ".cvd": name + ".cvd" for name in NAMES}
    with tarfile.open(fileobj=archive, mode="r|gz") as payload:
        for i, member in enumerate(payload):
            if i > 100 or member.offset + member.size > MAX_LAYER:
                raise ValueError("layer limit")
            name = member.name.removeprefix("./")
            if name in wanted:
                if not member.isfile() or not 512 < member.size <= MAX_LAYER:
                    raise ValueError("invalid signature file")
                path = directory / wanted.pop(name)
                with payload.extractfile(member) as source, path.open("xb") as target:
                    shutil.copyfileobj(source, target)
    if wanted:
        raise ValueError("missing signature files")


def snapshot(token, layer, directory):
    sha = digest(layer["digest"])
    with tempfile.TemporaryFile(dir=directory) as archive:
        h = hashlib.sha256()
        with fetch(REGISTRY + "blobs/" + sha, token) as r:
            while chunk := r.read(1024**2):
                if archive.tell() + len(chunk) > min(MAX_LAYER, layer["size"]):
                    raise ValueError("archive limit")
                h.update(chunk)
                archive.write(chunk)
        if archive.tell() != layer["size"] or "sha256:" + h.hexdigest() != sha:
            raise ValueError("layer checksum")
        archive.seek(0)
        extract(archive, directory)


def database(directory, name):
    choices = [directory / (name + suffix) for suffix in (".cvd", ".cld")]
    path, = [p for p in choices if p.is_file()]
    return path


def header(path):
    with path.open("rb") as f:
        parts = f.read(512).split(b":")
    if len(parts) != 9 or parts[0] != b"ClamAV-VDB":
        raise ValueError("header")
    version, published = int(parts[2]), int(parts[8].strip())
    if version <= 0 or not 0 < published <= time.time() + 300:
        raise ValueError("invalid release")
    return version, published


def shell(args, timeout):
    return subprocess.run([str(x) for x in args], timeout=timeout, stdout=subprocess.PIPE,
                          stderr=subprocess.STDOUT, env={"PATH": "/usr/bin:/bin", "LC_ALL": "C",
                          "LD_LIBRARY_PATH": str(ROOT / "lib"), "CVD_CERTS_DIR": str(ROOT / "etc/certs")})


def verify(path):
    result = shell([ROOT / "bin/sigtool", "--info=" + str(path)], 45)
    if result.returncode or b"Verification OK." not in result.stdout.splitlines():
        raise ValueError("signature")


def save(data):
    temporary = STATE.with_suffix(".next")
    temporary.write_text(json.dumps(data), encoding="utf-8")
    os.replace(temporary, STATE)


def read():
    try:
        return json.loads(STATE.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}


@contextlib.contextmanager
def scan_lock():
    with (STORE / "scan.lock").open("ab") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        yield


def current():
    return {name: header(database(DB, name)) for name in NAMES}


def stage_candidate(folder, now):
    old = current()
    changed = False
    for name in NAMES:
        candidate = database(folder, name)
        new, released = header(candidate)
        existing, published = old[name]
        if candidate.suffix == ".cvd":
            verify(candidate)
        if new < existing or released < published or (new == existing and released != published):
            raise ValueError("older database")
        if name == "daily" and now - released >= 14 * DAY:
            raise ValueError("expired daily")
        if new > existing:
            changed = True
        elif database(DB, name).suffix == ".cvd":
            verify(database(DB, name))
    if not changed:
        return False

    # Test the set before replacing anything. Serialize the memory-heavy operations.
    with scan_lock():
        if old != current():
            raise ValueError("changed during staging")
        test = folder / "test.obj"
        test.write_text("v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n", encoding="ascii")
        if shell([ROOT / "bin/clamscan", "--database=" + str(folder), "--no-summary", test], 60).returncode:
            raise ValueError("scanner")
        test.unlink()
        for name in NAMES:
            replacement = database(folder, name)
            _, released = header(replacement)
            os.utime(replacement, (released, released))
            os.chmod(replacement, 0o600)
        # A Linux directory exchange keeps all three databases together, even across a crash.
        for item in DB.iterdir():
            if item.name == "freshclam.dat":
                shutil.copy2(item, folder / item.name)
            elif not re.fullmatch(r"(daily|main|bytecode)\.(cvd|cld)(\.sign)?", item.name) or not item.is_file():
                raise ValueError("unmanaged file in scanner database")
        libc = ctypes.CDLL(None, use_errno=True)
        if libc.renameat2(-100, os.fsencode(folder), -100, os.fsencode(DB), 2) != 0:
            raise OSError(ctypes.get_errno(), "atomic database exchange")
    return True


def primary(directory):
    for name in NAMES:
        path = database(DB, name)
        shutil.copy2(path, directory / path.name)
    # Share FreshClam's cooldown between daily runs, including failed attempts.
    info = DB / "freshclam.dat"
    if info.exists():
        shutil.copy2(info, directory / info.name)
    try:
        rc = shell([ROOT / "bin/freshclam", "--config-file=" + str(HOME / "freshclam.conf"),
                    "--datadir=" + str(directory)], 300).returncode
        print("FreshClam exit", rc, flush=True)
        return rc == 0
    finally:
        if (directory / info.name).is_file():
            os.replace(directory / info.name, info)


def vendor_image(state, directory):
    with fetch("https://auth.docker.io/token?service=registry.docker.io&scope=repository:clamav/clamav:pull") as r:
        token = json.loads(r.read(65536))["token"]
    sha, layer = image(token)
    if state.get("image") == sha and state.get("verified") == identity():
        if time.time() - current()["daily"][1] >= 14 * DAY:
            raise ValueError("expired")
        return False
    snapshot(token, layer, directory)
    changed = stage_candidate(directory, time.time())
    state["image"] = sha
    state["verified"] = identity()
    return changed


def identity():
    result = {}
    for name in NAMES:
        p = database(DB, name)
        stat = p.stat()
        result[name] = [p.name, *header(p), stat.st_ino, stat.st_mtime_ns, stat.st_size]
    return result


def update(state, image_only):
    if not image_only:
        try:
            with tempfile.TemporaryDirectory(prefix="primary-", dir=HOME) as stage:
                if primary(Path(stage)):
                    return "freshclam", stage_candidate(Path(stage), time.time())
        except Exception as error:
            print("FreshClam failed", type(error).__name__, flush=True)
    with tempfile.TemporaryDirectory(prefix="vendor-", dir=HOME) as stage:
        return "image", vendor_image(state, Path(stage))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--activity", action="store_true", help="Run after an authenticated visit")
    parser.add_argument("--image-only", action="store_true", help="After a recent FreshClam failure")
    args = parser.parse_args()
    os.umask(0o077)
    STORE.mkdir(exist_ok=True, mode=0o700, parents=True)
    with (STORE / "update.lock").open("ab") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 0
        state = read()
        now = int(time.time())
        if args.activity and not (HOME / "on-activity").is_file():
            return 0
        if now < state.get("started", 0) + DAY:
            return 0
        state.update(started=now, trigger="activity" if args.activity else "cli", result="running")
        save(state)
        print("Checking Dental CAD signatures", now, flush=True)
        try:
            # Respect a recent FreshClam attempt from the legacy hosting task.
            legacy = HOME / "last-update.log"
            recent = legacy.exists() and 0 <= now - legacy.stat().st_mtime < DAY
            channel, changed = update(state, args.image_only or recent)
            release = current()["daily"]
            state.update(result="updated" if changed else "checked", checked=int(time.time()),
                         channel=channel, version=release[0], released=release[1])
            if changed:
                state["installed"] = state["checked"]
            print(channel, state["result"], "daily", release, flush=True)
            return 0
        except Exception as error:
            print("Update failed", type(error).__name__, flush=True)
            state["result"] = "failed"
            return 1
        finally:
            state["finished"] = int(time.time())
            save(state)


if __name__ == "__main__":
    raise SystemExit(main())
