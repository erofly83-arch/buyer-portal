"""Build the isolated buyer-portal directory for Apache 2.4 shared hosting."""
from datetime import datetime, timezone
from hashlib import sha256
import os
import time
import json
from pathlib import Path
import sqlite3
import sys
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

ROOT = Path(__file__).resolve().parents[1]
ASSETS = ["assets/mark.svg", "assets/portal.css", "assets/portal.js", "assets/actions.js", "assets/fonts/OFL.txt"]
ASSETS.extend(f"assets/fonts/golos-{lang}{weight}.woff2"
              for lang in ("cyrillic", "latin") for weight in ("", "-500", "-600", "-700"))
ROUTES = ["index.php", "api.php", "invoice.php"]
INTERNAL = [
    "src/start.php", "src/Workflow.php", "src/Journal.php", "src/Store.php", "src/Order.php", "src/http.php", "src/ui.php",
    "views/buyer.php", "views/error.php", "views/header.php", "views/requests.php",
    "views/download.php", "views/actions.php", "var/orders.sqlite",
]


def checked_files():
    db_file = ROOT / "var/orders.sqlite"
    if not db_file.is_file():
        raise SystemExit("Run php bin/build-db.php first.")
    doc = json.loads((ROOT / "data/invoice.json").read_text(encoding="utf-8"))
    pdf = (ROOT / "data/invoice-demo.pdf").read_bytes()
    if sha256(pdf).hexdigest() != doc["sha256"]:
        raise SystemExit("Unexpected PDF. Check the original file.")
    history = json.loads((ROOT / "data/history/history.json").read_text(encoding="utf-8"))
    expected = {doc["number"]: (doc["order"], doc["amount"], doc["sha256"], pdf)}
    for record in history:
        inv = record["invoice"]
        name = inv["number"]
        body = (ROOT / "data/history" / (name + ".pdf")).read_bytes()
        if sha256(body).hexdigest() != inv["sha256"] or record["paymentStatus"] != "paid":
            raise SystemExit("Incorrect archive invoice.")
        expected[name] = (record["number"], inv["amount"], inv["sha256"], body)
    db = sqlite3.connect(db_file.as_uri() + "?mode=ro", uri=True)
    try:
        if db.execute("PRAGMA quick_check").fetchone() != ("ok",):
            raise SystemExit("Invalid database.")
        documents = {row[0]: row[1:] for row in db.execute(
            "SELECT number, order_no, amount, checksum, pdf FROM invoices"
        )}
        numbers = {row[0] for row in db.execute("SELECT number FROM orders")}
        if documents != expected or numbers != {row[0] for row in expected.values()}:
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
    # Using ZipInfo's fixed 1980 default would leave a stale PHP opcode cache on some hosts.
    epoch = int(os.environ.get("SOURCE_DATE_EPOCH", time.time()))
    build_time = datetime.fromtimestamp(epoch, timezone.utc).timetuple()[:6]
    with ZipFile(destination, "x") as archive:
        for name, contents in entries:
            entry = ZipInfo(name, date_time=build_time)
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, contents, compress_type=ZIP_DEFLATED, compresslevel=9)
    with ZipFile(destination) as archive:
        if archive.testzip() is not None:
            raise SystemExit("Damaged archive.")
    print(f"{destination}: {len(entries)} files, SHA-256 {sha256(destination.read_bytes()).hexdigest()}")


if __name__ == "__main__":
    package(Path(sys.argv[1]) if len(sys.argv) > 1 else Path("buyer-portal.zip"))
