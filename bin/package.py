"""Build the isolated buyer-portal directory for Apache 2.4 shared hosting."""
from hashlib import sha256
import json
from pathlib import Path
import sqlite3
import sys
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

ROOT = Path(__file__).resolve().parents[1]
ASSETS = ["assets/mark.svg", "assets/portal.css", "assets/portal.js", "assets/fonts/OFL.txt"]
ASSETS.extend(f"assets/fonts/golos-{lang}{weight}.woff2"
              for lang in ("cyrillic", "latin") for weight in ("", "-500", "-600", "-700"))
ROUTES = ["index.php", "api.php", "invoice.php", "table.php"]
INTERNAL = [
    "src/start.php", "src/Store.php", "src/Order.php", "src/http.php", "src/ui.php",
    "views/buyer.php", "views/error.php", "views/header.php", "var/orders.sqlite",
]


def checked_files():
    db_file = ROOT / "var/orders.sqlite"
    if not db_file.is_file():
        raise SystemExit("Run php bin/build-db.php first.")
    doc = json.loads((ROOT / "data/invoice.json").read_text(encoding="utf-8"))
    pdf = (ROOT / "data/invoice-demo.pdf").read_bytes()
    if sha256(pdf).hexdigest() != doc["sha256"]:
        raise SystemExit("Unexpected PDF. Check the original file.")
    db = sqlite3.connect(db_file.as_uri() + "?mode=ro", uri=True)
    try:
        if db.execute("SELECT pdf FROM invoices").fetchall() != [(pdf,)]:
            raise SystemExit("Incorrect PDF in the database.")
        if db.execute("PRAGMA quick_check").fetchone() != ("ok",):
            raise SystemExit("Invalid database.")
        if db.execute("SELECT number, amount, checksum FROM invoices").fetchall() != [
            (doc["number"], doc["amount"], doc["sha256"])
        ] or db.execute("SELECT number FROM orders").fetchall() != [(doc["order"],)]:
            raise SystemExit("Use the training database only.")
    finally:
        db.close()

    for name in ROUTES:
        route = (ROOT / "public" / name).read_bytes()
        yield name, route.replace(b"__DIR__.'/../", b"__DIR__.'/_app/")
    for name in ASSETS:
        yield name, (ROOT / "public" / name).read_bytes()
    yield "_app/.htaccess", b"Require all denied\n"
    for name in INTERNAL:
        yield "_app/" + name, (ROOT / name).read_bytes()


def package(destination):
    entries = list(checked_files())
    with ZipFile(destination, "x") as archive:
        for name, contents in entries:
            entry = ZipInfo(name)
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, contents, compress_type=ZIP_DEFLATED, compresslevel=9)
    with ZipFile(destination) as archive:
        if archive.testzip() is not None:
            raise SystemExit("Damaged archive.")
    print(f"{destination}: {len(entries)} files, SHA-256 {sha256(destination.read_bytes()).hexdigest()}")


if __name__ == "__main__":
    package(Path(sys.argv[1]) if len(sys.argv) > 1 else Path("buyer-portal.zip"))
