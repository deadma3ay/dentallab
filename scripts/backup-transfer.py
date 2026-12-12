#!/usr/bin/env python3
import argparse
import hashlib
import io
import json
import os
import re
import shutil
import subprocess
import tarfile
import tempfile
from pathlib import Path


MANIFEST = "manifest.json"
MANIFEST_LIMIT = 64 * 1024 * 1024
UUID = re.compile(r"[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\Z")
SHA256 = re.compile(r"[a-f0-9]{64}\Z")


def inventory(raw):
    if len(raw) > MANIFEST_LIMIT:
        raise ValueError("Backup manifest is too large.")
    manifest = json.loads(raw)
    if manifest.get("format") != 1 or not isinstance(manifest.get("cad"), list):
        raise ValueError("Unsupported backup manifest.")
    files = {"database.dump": manifest["database"]}
    for entry in manifest["cad"]:
        if not UUID.fullmatch(entry["lab_id"]) or not UUID.fullmatch(entry["id"]):
            raise ValueError("Invalid CAD identifier.")
        name = f"cad/{entry['lab_id']}/{entry['id']}"
        if name in files:
            raise ValueError("Duplicate CAD entry.")
        files[name] = entry
    for entry in files.values():
        if type(entry.get("bytes")) is not int or entry["bytes"] < 1 or not SHA256.fullmatch(entry["sha256"]):
            raise ValueError("Invalid backup file metadata.")
    return files


class CheckedReader:
    def __init__(self, source):
        self.source = source
        self.size = 0
        self.digest = hashlib.sha256()

    def read(self, size=-1):
        chunk = self.source.read(size)
        self.size += len(chunk)
        self.digest.update(chunk)
        return chunk

    def verify(self, name, entry):
        if self.size != entry["bytes"] or self.digest.hexdigest() != entry["sha256"]:
            raise ValueError(f"File differs from the backup manifest: {name}")


def regular_file(root, name):
    path = root / name
    if not path.is_file() or path.resolve() != path:
        raise ValueError(f"Backup entry is missing or is a link: {name}")
    return path


def archive_member(name, size):
    member = tarfile.TarInfo(name)
    member.size = size
    member.mode = 0o600
    return member


def seal(args):
    root = args.bundle.resolve(strict=True)
    with regular_file(root, MANIFEST).open("rb") as source:
        manifest = source.read(MANIFEST_LIMIT + 1)
    files = inventory(manifest)
    with tempfile.TemporaryDirectory(prefix=".dental-seal-", dir=args.output.parent) as stage:
        encrypted = Path(stage) / "bundle.tar.age"
        command = [args.age, "--encrypt", "--output", str(encrypted)]
        for recipient in args.recipient:
            command.extend(("--recipient", recipient))
        with subprocess.Popen(command, stdin=subprocess.PIPE) as age:
            try:
                with tarfile.open(fileobj=age.stdin, mode="w|") as archive:
                    archive.addfile(archive_member(MANIFEST, len(manifest)), io.BytesIO(manifest))
                    for name, entry in files.items():
                        with regular_file(root, name).open("rb") as source:
                            reader = CheckedReader(source)
                            archive.addfile(archive_member(name, entry["bytes"]), reader)
                            reader.verify(name, entry)
                            if source.read(1):
                                raise ValueError(f"File exceeds the expected size: {name}")
                age.stdin.close()
                if age.wait():
                    raise ValueError("age encryption failed.")
            except BaseException:
                if age.poll() is None:
                    age.kill()
                raise
        # A hard link publishes a completed file without replacing an existing backup.
        os.link(encrypted, args.output)


def extract_verified(stream, stage):
    with tarfile.open(fileobj=stream, mode="r|") as archive:
        manifest = archive.next()
        if not manifest or manifest.name != MANIFEST or manifest.type != tarfile.REGTYPE or manifest.size > MANIFEST_LIMIT:
            raise ValueError("The archive must begin with a regular backup manifest.")
        raw = archive.extractfile(manifest).read()
        pending = inventory(raw)
        (stage / MANIFEST).write_bytes(raw)
        while member := archive.next():
            entry = pending.pop(member.name, None)
            if not entry or member.type != tarfile.REGTYPE or member.size != entry["bytes"]:
                raise ValueError("Archive contains an unexpected, linked or incorrectly sized entry.")
            target = stage / member.name
            target.parent.mkdir(parents=True, exist_ok=True)
            with archive.extractfile(member) as source, target.open("xb") as destination:
                reader = CheckedReader(source)
                shutil.copyfileobj(reader, destination)
                reader.verify(member.name, entry)
        if pending:
            raise ValueError("Archive does not contain every file in the backup manifest.")


def unlock(args):
    with tempfile.TemporaryDirectory(prefix=".dental-open-", dir=args.output.parent) as scratch:
        stage = Path(scratch) / "bundle"
        stage.mkdir(mode=0o700)
        command = [args.age, "--decrypt", "--identity", str(args.identity.resolve(strict=True)), str(args.archive.resolve(strict=True))]
        with subprocess.Popen(command, stdout=subprocess.PIPE) as age:
            try:
                extract_verified(age.stdout, stage)
                # The tar end marker can precede age's final authentication check.
                while age.stdout.read(1024 * 1024):
                    pass
                if age.wait():
                    raise ValueError("age decryption or authentication failed.")
            except BaseException:
                if age.poll() is None:
                    age.kill()
                raise
        if args.output.exists() or args.output.is_symlink():
            raise FileExistsError(args.output)
        stage.rename(args.output)


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description="Encrypt or verify a Dental backup bundle using age.")
    parser.add_argument("--age", default="age", help="Path to the age executable")
    commands = parser.add_subparsers(dest="action", required=True)
    encrypt = commands.add_parser("seal")
    encrypt.add_argument("bundle", type=Path)
    encrypt.add_argument("output", type=Path)
    encrypt.add_argument("--recipient", required=True, action="append")
    decrypt = commands.add_parser("open")
    decrypt.add_argument("archive", type=Path)
    decrypt.add_argument("output", type=Path)
    decrypt.add_argument("--identity", required=True, type=Path)
    args = parser.parse_args()
    if args.output.exists() or args.output.is_symlink():
        parser.error("Output already exists.")
    try:
        (seal if args.action == "seal" else unlock)(args)
    except (OSError, ValueError, tarfile.TarError, KeyError, TypeError, AttributeError) as error:
        parser.exit(1, f"Backup transfer failed: {error}\n")
    print(f"Verified backup {'encrypted' if args.action == 'seal' else 'opened'}: {args.output}")


if __name__ == "__main__":
    main()
