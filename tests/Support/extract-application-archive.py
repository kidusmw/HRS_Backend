"""Read exact expected archive entries without extracting arbitrary filesystem paths."""
import sys
import zipfile
from pathlib import Path, PurePosixPath

work = Path(sys.argv[1])
with zipfile.ZipFile(work / "application.zip") as archive:
    assert archive.testzip() is None
    entries = archive.infolist()
    assert len({entry.filename for entry in entries}) == len(entries)
    for entry in entries:
        path = PurePosixPath(entry.filename)
        assert not path.is_absolute() and ".." not in path.parts and "\\" not in entry.filename
        assert entry.file_size < 50_000_000
    files = [e for e in entries if not e.is_dir()]
    sql = [e for e in files if e.filename.endswith(".sql")]
    marker = [e for e in files if e.filename.endswith("/recovery-marker.txt")]
    assert len(sql) == 1 and len(marker) == 1 and len(files) == 2, [e.filename for e in files]
    assert archive.read(marker[0]) == (work / "fixture/recovery-marker.txt").read_bytes()
    data = archive.read(sql[0])
    assert data and b"restore-fixture" in data
    # No database-switching DDL in the isolated single-schema dump.
    assert not any(line.upper().startswith((b"CREATE DATABASE ", b"USE ", b"DROP DATABASE ")) for line in data.splitlines())
    (work / "archive.sql").write_bytes(data)
print("PASS: archive CRC, exact entry set and synthetic file contents verified.")
