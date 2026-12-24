"""Report actual Clover line/method counters, retain path coverage XML separately."""
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

root = Path(sys.argv[1])
project = ET.parse(root / "clover.xml").getroot().find("project")
assert project is not None
metrics = project.find("metrics")
assert metrics is not None
for label, covered, total in [
    ("Executable statements", "coveredstatements", "statements"),
    ("Methods", "coveredmethods", "methods"),
]:
    n, d = int(metrics.attrib[covered]), int(metrics.attrib[total])
    assert 0 <= n <= d and d > 0
    print(f"COVERAGE {label}: {n}/{d} ({100*n/d:.2f}%)")
# The PHPUnit XML report is retained in full. Do not infer branch coverage
# from Clover's conditional counters, which depend on exporter semantics.
index = ET.parse(root / "xml/index.xml").getroot()
for element in index.iter():
    if element.tag.rsplit("}", 1)[-1] == "totals":
        print("PHPUNIT XML TOTALS:", ET.tostring(element, encoding="unicode")[:2000])
        break
