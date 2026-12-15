"""Verify Dental's release guide against the checkout without opening any services."""
from collections import Counter
from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parents[1]
REQUIRED = """README AGENTS SPECIFICATION ARCHITECTURE REUSE_MAP DATABASE API
EXOCAD_INTEGRATION ROUTING_INTEGRATION SECURITY TEST_PLAN DEPLOYMENT CHANGELOG ROADMAP""".split()
GUIDES = [f"{name}.md" for name in REQUIRED] + ["FIRST_SHIFT.md", "DESIGN.md"]


def verify():
    errors = []
    texts = {}
    for guide in GUIDES:
        path = ROOT / guide
        if not path.is_file():
            errors.append(f"missing {guide}")
            continue
        texts[guide] = path.read_text(encoding="utf-8-sig")
        if not texts[guide].strip().startswith("# "):
            errors.append(f"missing title in {guide}")
    links = set()
    for name, text in texts.items():
        for href in re.findall(r"\]\(([^)\s]+)\)", text):
            if href.startswith(("https://", "http://", "#", "mailto:")):
                continue
            target = href.split("#", 1)[0]
            local = (ROOT / target).resolve()
            if not local.is_relative_to(ROOT) or not local.is_file():
                errors.append(f"{name}: missing local file {target}")
            links.add(target)
    for guide in GUIDES:
        if guide != "README.md" and f"]({guide})" not in texts.get("README.md", ""):
            errors.append(f"missing README entry: {guide}")
    # Count only the inventory at the end of DATABASE.md, not the diagram or examples.
    schema = (ROOT / "server/schema.sql").read_text(encoding="utf-8")
    tables = set(re.findall(
        r"^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(\w+)",
        schema, re.I | re.M))
    inventory = texts.get("DATABASE.md", "").partition("## Указатель таблиц")[2]
    names = Counter(re.findall(r"`([a-z0-9_]+)`", inventory))
    if not tables or names != Counter(tables):
        errors.append(f"schema inventory: missing {sorted(tables-set(names))}, "
                      f"extra/duplicate {sorted(n for n,v in names.items() if n not in tables or v!=1)}")
    ids = re.findall(r"^\| (T\d+) \|", texts.get("TEST_PLAN.md", ""), re.M)
    if ids != [f"T{i:02}" for i in range(1,26)]:
        errors.append("expected one ordered matrix T01 through T25")
    # Catch command renames in the overview. Handler behaviour needs separate tests.
    api = texts.get("API.md", "").partition("## Путь одного наряда")[2].split("## ", 1)[0]
    actions = set(re.findall(r"`([a-z][a-z0-9-]+)`", api))
    code = "\n".join(p.read_text(encoding="utf-8") for p in (ROOT / "server").glob("*.php"))
    if not actions:
        errors.append("missing API guide")
    for action in sorted(actions):
        if f"'{action}'" not in code and f'"{action}"' not in code:
            errors.append(f"unknown action name: {action}")
    if errors:
        sys.exit("\n".join(errors))
    print(f"PASS {len(REQUIRED)} required guides, {len(links)} linked files, "
          f"{len(tables)} table names, {len(actions)} action names and {len(ids)} cases")


if __name__ == "__main__":
    verify()
