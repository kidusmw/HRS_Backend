"""Compare the documented explicit API routes against Laravel's runtime inventory."""
import json
import re
import sys
from pathlib import Path

doc = Path("docs/stabilization/API-ROUTE-INVENTORY.md").read_text()
declared = set(re.findall(r"^\| (GET|POST|PUT|PATCH|DELETE) \| \x60(/api/[^ \x60]+)\x60 \|", doc, re.M))
assert len(declared) == 113, len(declared)
routes = json.loads(Path(sys.argv[1]).read_text())
actual = {(method, "/" + row["uri"].lstrip("/")) for row in routes
          for method in row["method"].split("|") if method != "HEAD"
          and row["uri"].startswith("api/")}
missing = declared - actual
extra = actual - declared
print(f"ROUTE INVENTORY: {len(declared)} documented, {len(actual)} runtime method/URI pairs")
print("Missing at runtime:", sorted(missing))
print("Additional runtime routes:", sorted(extra))
assert not missing and not extra, "Runtime route inventory differs; reconcile explicitly"
