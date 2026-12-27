PRAGMA foreign_keys=ON;

CREATE TABLE orders (
    number TEXT PRIMARY KEY,
    currency TEXT NOT NULL,
    payer_name TEXT NOT NULL,
    inn TEXT NOT NULL,
    kpp TEXT NOT NULL,
    address TEXT NOT NULL,
    email TEXT NOT NULL
);
CREATE TABLE request_lines (
    order_no TEXT NOT NULL REFERENCES orders(number),
    line_no INTEGER NOT NULL,
    requested_name TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    unit TEXT NOT NULL,
    PRIMARY KEY (order_no, line_no)
);
CREATE TABLE offers (
    order_no TEXT NOT NULL,
    line_no INTEGER NOT NULL,
    sku TEXT NOT NULL,
    product TEXT NOT NULL,
    price INTEGER NOT NULL CHECK (price > 0),
    shipment TEXT,
    available_step INTEGER NOT NULL CHECK (available_step IN (2,3)),
    PRIMARY KEY (order_no, line_no),
    FOREIGN KEY (order_no, line_no) REFERENCES request_lines(order_no, line_no)
);
CREATE TABLE invoices (
    number TEXT PRIMARY KEY,
    order_no TEXT NOT NULL REFERENCES orders(number),
    payment TEXT NOT NULL CHECK (payment IN ('unpaid','paid')),
    amount INTEGER NOT NULL CHECK (amount > 0),
    checksum TEXT NOT NULL,
    pdf BLOB NOT NULL CHECK (typeof(pdf) = 'blob'),
    UNIQUE (number, order_no)
);
-- Snapshot at issue time. Changing a live offer must not change an issued invoice.
CREATE TABLE invoice_lines (
    invoice_no TEXT NOT NULL,
    order_no TEXT NOT NULL,
    line_no INTEGER NOT NULL,
    product TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    price INTEGER NOT NULL CHECK (price > 0),
    PRIMARY KEY (invoice_no, line_no),
    FOREIGN KEY (invoice_no, order_no) REFERENCES invoices(number, order_no),
    FOREIGN KEY (order_no, line_no) REFERENCES request_lines(order_no, line_no)
);

-- Historical examples are complete purchases, not alternate states of the current order.
CREATE TABLE history_events (
    order_no TEXT NOT NULL REFERENCES orders(number),
    name TEXT NOT NULL,
    occurred_at TEXT NOT NULL,
    PRIMARY KEY (order_no, name)
);
