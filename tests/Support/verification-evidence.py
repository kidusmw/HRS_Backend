"""Build minimal, sanitized execution evidence; never override test exit status."""
import argparse
import hashlib
import json
import os
import re
import subprocess
import xml.etree.ElementTree as ET
from pathlib import Path


def write_json(path, value):
    path.write_text(json.dumps(value, indent=2, sort_keys=True) + "\n")


def failure_details(node):
    # Do not export assertion operands, raw SQL, stack traces, or response payloads.
    raw = node.get("message", "") + "\n" + (node.text or "")
    result = {"kind": node.tag, "type": node.get("type", "")}
    match = re.search(r"Expected response status code \[(\d{3})\] but received (\d{3})", raw)
    if match:
        result.update(expected_http=int(match[1]), actual_http=int(match[2]))
    elif "Failed asserting" in raw:
        result["category"] = "assertion_mismatch"
    locations = re.findall(r"(tests/(?:Feature|Unit|Regression)/[A-Za-z0-9_/-]+\.php):(\d+)", raw)
    if locations:
        result["source"] = locations[0][0]
        result["line"] = int(locations[0][1])
    return result


def parse_report(path):
    root = ET.parse(path).getroot()
    cases = {}
    for case in root.iter("testcase"):
        identity = "::".join(case.get(key, "") for key in ("class", "classname", "name"))
        if not case.get("name") or identity in cases:
            raise ValueError("Missing or duplicate JUnit testcase identity")
        item = {"id": identity, "name": case.get("name"),
                "class": case.get("class", case.get("classname", "")),
                "assertions": int(case.get("assertions", "0")),
                "seconds": float(case.get("time", "0")), "status": "passed"}
        for status in ("error", "failure", "skipped"):
            node = case.find(status)
            if node is not None:
                item["status"] = status
                item["detail"] = failure_details(node)
                break
        cases[identity] = item
    if not cases:
        raise ValueError("No executed JUnit cases")
    # Publish native JUnit structure with sensitive failure bodies removed.
    for element in root.iter():
        for child in list(element):
            if child.tag in ("system-out", "system-err", "properties"):
                element.remove(child)
        if element.tag in ("failure", "error", "skipped"):
            detail = failure_details(element)
            element.attrib.clear()
            element.set("message", json.dumps(detail, sort_keys=True))
            element.text = None
        # Absolute runner paths are unnecessary in artifacts.
        if element.get("file"):
            name = element.get("file")
            element.set("file", name[name.find("tests/"):] if "tests/" in name else Path(name).name)
    return root, cases


def collect(raw, out):
    out.mkdir(parents=True, exist_ok=True)
    suite = os.environ["EVIDENCE_SUITE"]
    db = os.environ["DB_CONNECTION"]
    outcomes = {name: os.environ.get(name.upper().replace("-", "_") + "_OUTCOME", "")
                for name in ("baseline", "cached-config", "regression", "mutation", "routes", "style")}
    required = [suite] if suite in ("baseline", "regression") else []
    if suite == "baseline" and db in ("pgsql", "sqlite"):
        required.append("cached-config")
    manifest = {"revision": os.environ.get("GITHUB_SHA"), "ref": os.environ.get("GITHUB_REF"),
                "run_id": os.environ.get("GITHUB_RUN_ID"), "attempt": os.environ.get("GITHUB_RUN_ATTEMPT"),
                "suite": suite, "database": db, "database_target": os.environ.get("DB_DATABASE"),
                "php": subprocess.check_output(["php", "-r", "echo PHP_VERSION;"], text=True),
                "composer_lock_sha256": hashlib.sha256(Path("composer.lock").read_bytes()).hexdigest(),
                "outcomes": outcomes, "reports": {}, "missing": []}
    packages = json.loads(Path("composer.lock").read_text())
    manifest["versions"] = {p["name"]: p["version"] for p in packages["packages"] + packages["packages-dev"]
                            if p["name"] in ("laravel/framework", "pestphp/pest", "phpunit/phpunit")}
    failures, timings = [], {}
    for name in required:
        path = raw / (name + ".xml")
        try:
            root, cases = parse_report(path)
            ET.ElementTree(root).write(out / (name + ".junit.xml"), encoding="utf-8", xml_declaration=True)
            write_json(out / (name + ".cases.json"), cases)
            counts = {status: sum(c["status"] == status for c in cases.values())
                      for status in ("passed", "failure", "error", "skipped")}
            counts["assertions"] = sum(c["assertions"] for c in cases.values())
            manifest["reports"][name] = counts
            timings[name] = sum(c["seconds"] for c in cases.values())
            failures.extend(dict(c, report=name) for c in cases.values() if c["status"] != "passed")
        except (OSError, ET.ParseError, ValueError) as exc:
            manifest["missing"].append({"report": name, "reason": type(exc).__name__})
    for name in ("mutation", "routes"):
        filename = "mutations.json" if name == "mutation" else "routes.json"
        if suite == name and not (out / filename).is_file():
            manifest["missing"].append({"report": filename, "reason": "missing"})
    if outcomes[suite] not in ("success", "failure"):
        manifest["missing"].append({"report": suite, "reason": "verification_not_executed"})
    manifest["complete"] = not manifest["missing"]
    write_json(out / "manifest.json", manifest)
    write_json(out / "failures.json", failures)
    write_json(out / "timings.json", timings)
    summary = ["# Verification evidence", "", f"Revision: {manifest['revision']}", f"Suite: {suite}",
               f"Complete: {manifest['complete']}", f"Command outcome: {outcomes[suite]}"]
    summary.extend(f"{name}: {json.dumps(counts, sort_keys=True)}" for name, counts in manifest["reports"].items())
    (out / "summary.md").write_text("\n".join(summary) + "\n")
    print("EVIDENCE_MANIFEST " + json.dumps(manifest, sort_keys=True))
    for item in failures:
        print("EVIDENCE_FAILURE " + json.dumps(item, sort_keys=True))
    if not manifest["complete"]:
        raise SystemExit("Incomplete structured verification evidence")


def compare(old, new):
    before, after = [json.loads(path.read_text()) for path in (old, new)]
    changes = {"newly_failing": [], "newly_passing": [], "changed_failure": [],
               "missing": [], "added": [], "unchanged": []}
    for key in sorted(before.keys() | after.keys()):
        if key not in after:
            kind = "missing"
        elif key not in before:
            kind = "added"
        else:
            a, b = before[key], after[key]
            if a["status"] == "passed" and b["status"] != "passed":
                kind = "newly_failing"
            elif a["status"] != "passed" and b["status"] == "passed":
                kind = "newly_passing"
            elif a["status"] != b["status"] or a.get("detail") != b.get("detail"):
                kind = "changed_failure"
            else:
                kind = "unchanged"
        changes[kind].append(key)
    print(json.dumps(changes, indent=2))


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("command", choices=("collect", "compare"))
    parser.add_argument("first", type=Path)
    parser.add_argument("second", type=Path)
    args = parser.parse_args()
    (collect if args.command == "collect" else compare)(args.first, args.second)
