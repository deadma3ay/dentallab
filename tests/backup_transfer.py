import argparse
import hashlib
import io
import json
import subprocess
import sys
import tarfile
import tempfile
from pathlib import Path


script = Path(__file__).resolve().parents[1] / "scripts" / "backup-transfer.py"


def describe(data):
    return {"bytes": len(data), "sha256": hashlib.sha256(data).hexdigest()}


def test(age, keygen, scratch):
    with tempfile.TemporaryDirectory(prefix="dental-transfer-test-", dir=scratch) as directory:
        root = Path(directory)
        bundle = root / "source"
        bundle.mkdir()
        identity = root / "identity.txt"
        wrong_key = root / "wrong.txt"
        for key in (identity, wrong_key):
            subprocess.run([keygen, "-o", str(key)], check=True, capture_output=True)
        recipient = subprocess.check_output([keygen, "-y", str(identity)], text=True).strip()
        db = b"synthetic database backup"
        cad = b"v 0 0 0\nv 1 0 0\nv 0 1 0\nf 1 2 3\n"
        lab = "10000000-0000-4000-8000-000000000001"
        version = "10000000-0000-4000-8000-000000000002"
        relative = f"cad/{lab}/{version}"
        cad_file = bundle / relative
        cad_file.parent.mkdir(parents=True)
        cad_file.write_bytes(cad)
        (bundle / "database.dump").write_bytes(db)
        raw = json.dumps(dict(format=1, database=describe(db),
                              cad=[dict(lab_id=lab, id=version, **describe(cad))])).encode()
        (bundle / "manifest.json").write_bytes(raw)
        command = [sys.executable, str(script), "--age", age]

        def run(*args, expected=0):
            result = subprocess.run(command + list(map(str, args)), capture_output=True, text=True)
            assert result.returncode == expected, (result.stdout, result.stderr)

        encrypted = root / "archive.tar.age"
        restored = root / "restored"
        run("seal", bundle, encrypted, "--recipient", recipient)
        run("open", encrypted, restored, "--identity", identity)
        assert (restored / "manifest.json").read_bytes() == raw
        assert (restored / "database.dump").read_bytes() == db
        assert (restored / relative).read_bytes() == cad
        original_ciphertext = encrypted.read_bytes()
        run("seal", bundle, encrypted, "--recipient", recipient, expected=2)
        assert encrypted.read_bytes() == original_ciphertext
        run("open", encrypted, restored, "--identity", identity, expected=2)

        for archive, key in ((encrypted, wrong_key), (root / "interrupted.tar.age", identity)):
            if archive != encrypted:
                # The final authenticated chunk has to be checked before publishing the directory.
                archive.write_bytes(original_ciphertext[:-1])
            failed = root / "failed"
            run("open", archive, failed, "--identity", key, expected=1)
            assert not failed.exists()

        cad_file.write_bytes(b"?" * len(cad))
        invalid = root / "invalid.tar.age"
        run("seal", bundle, invalid, "--recipient", recipient, expected=1)
        assert not invalid.exists()

        with tarfile.open(root / "unexpected.tar", "w") as archive:
            for name, contents in [("manifest.json", raw), ("database.dump", db), (relative, cad)]:
                info = tarfile.TarInfo(name)
                info.size = len(contents)
                archive.addfile(info, io.BytesIO(contents))
            link = tarfile.TarInfo("unexpected-link")
            link.type = tarfile.SYMTYPE
            link.linkname = "database.dump"
            archive.addfile(link)
        subprocess.run([age, "--encrypt", "--recipient", recipient, "--output", str(invalid),
                        str(root / "unexpected.tar")], check=True, capture_output=True)
        run("open", invalid, root / "unexpected", "--identity", identity, expected=1)
        assert not (root / "unexpected").exists()
    print("OK encrypted backup, authentication, wrong key, truncated data, corrupt source, unexpected link, and no overwrite")


if __name__ == "__main__":
    args = argparse.ArgumentParser()
    args.add_argument("--age", default="age")
    args.add_argument("--keygen", default="age-keygen")
    args.add_argument("--scratch", type=Path)
    parsed = args.parse_args()
    test(parsed.age, parsed.keygen, parsed.scratch)
