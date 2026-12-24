"""Strict logical dump comparison for the synthetic CI restore rehearsal."""
import re
import sys
from pathlib import Path

# Only the redundant charset/collation pair observed on MySQL 8.0,
# on a column definition inside CREATE TABLE. No row-data normalization.
COLUMN = re.compile(
    rb"^(\s+\x60[^\x60]+\x60\s+(?:varchar\(\d+\)|char\(\d+\)|(?:tiny|medium|long)?text|enum\([^\r\n]*?\)))"
    rb" CHARACTER SET utf8mb4(?= COLLATE utf8mb4_unicode_ci(?:[ ,\r\n]|$))"
)

def normalize(data):
    result = []
    table = False
    for line in data.splitlines(keepends=True):
        if line.startswith(b"CREATE TABLE "):
            table = True
        if table:
            line = COLUMN.sub(rb"\1", line, count=1)
        if table and line.startswith(b")"):
            table = False
        result.append(line)
    return b"".join(result)

def self_test():
    a = b"CREATE TABLE x (\n  \x60name\x60 varchar(255) COLLATE utf8mb4_unicode_ci,\n);\n"
    b = a.replace(b" COLLATE", b" CHARACTER SET utf8mb4 COLLATE")
    assert normalize(a) == normalize(b)
    assert normalize(a) != normalize(b.replace(b"unicode_ci", b"general_ci"))
    assert normalize(a) != normalize(b.replace(b"varchar(255)", b"varchar(254)"))
    assert normalize(a + b"INSERT INTO x VALUES ('a');\n") != normalize(b + b"INSERT INTO x VALUES ('b');\n")
    row = b"INSERT INTO x VALUES (' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');\n"
    assert normalize(row) == row

if __name__ == "__main__":
    self_test()
    left, right = (normalize(Path(p).read_bytes()) for p in sys.argv[1:])
    if left != right:
        print("FAIL: normalized dumps differ; row values withheld.")
        raise SystemExit(1)
    print("PASS: normalized dumps match byte for byte.")
