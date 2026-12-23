"""
make_schema_comparison.py — renders the paper's file structure beside the
real schema (v8 before / v9 now) as images.

Reads the live column dump (/tmp/cols_live.txt, produced by psql) and the
paper's table definitions (typed in PAPER below, transcribed from
G17_Chapter 1-3_REVISED.docx). Writes one HTML file per table plus an
overview, to be screenshotted by the browser.

    python -I tools/make_schema_comparison.py <cols_live.txt> <outdir>
"""
import html
import sys
from collections import OrderedDict
from pathlib import Path

cols_path, out_dir = Path(sys.argv[1]), Path(sys.argv[2])
out_dir.mkdir(parents=True, exist_ok=True)

# ---------------------------------------------------------------- live schema
live: "OrderedDict[str, list[tuple]]" = OrderedDict()
for line in cols_path.read_text(encoding="utf-8").splitlines():
    if not line.strip():
        continue
    table, pos, name, typ, nul, mark = line.split("|")
    live.setdefault(table, []).append((name, typ, nul, mark))

V9_ADDED = {("orders", "failure_reason"), ("deliveries", "failure_reason"),
            ("delivery_orders", "failure_reason")}
V9_TABLE = {"demand_forecasts"}

def is_v9(table, col):
    return table in V9_TABLE or (table, col) in V9_ADDED

# v8 form of a type (before the v9 enum additions)
def v8_type(typ):
    if typ.startswith("ENUM("):
        inner = typ[5:-1].split(", ")
        inner = [v for v in inner if v not in ("upholstery_worker", "in_progress",
                                               "ready_for_delivery", "ready_for_pickup", "failed")]
        return "ENUM(" + ", ".join(inner) + ")"
    return typ

# ------------------------------------------------- the paper (as transcribed)
# field -> type as printed in the document. Only tables the paper actually has.
PAPER: "OrderedDict[str, list[tuple]]" = OrderedDict([
 ("users", [("id (PK)","UUID"),("role","ENUM(admin, inventory_staff, sales_staff, customer)"),
   ("first_name","VARCHAR(50)"),("last_name","VARCHAR(50)"),("email","VARCHAR(255)"),
   ("phone","CHAR(11)"),("password_hash","VARCHAR(100)"),("is_active","BOOLEAN"),
   ("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("categories", [("id (PK)","UUID"),("name","VARCHAR(100)"),("description","TEXT")]),
 ("materials", [("id (PK)","UUID"),("name","VARCHAR(100)"),("unit","ENUM(yard, meter, roll, piece)"),
   ("stock_quantity","NUMERIC(10,2)"),("reorder_level","NUMERIC(10,2)"),("is_active","BOOLEAN"),
   ("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("appointments", [("id (PK)","UUID"),("customer_id (FK)","UUID"),("handled_by (FK)","UUID"),
   ("business","ENUM(upholstery, rental)"),("customer_request","TEXT"),("service_details","TEXT"),
   ("appointment_date","TIMESTAMPTZ"),("status","ENUM(pending, approved, completed, cancelled)"),
   ("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("reservations", [("id (PK)","UUID (PK)"),("customer_id (FK)","UUID"),("handled_by (FK)","UUID"),
   ("start_date","DATE"),("end_date","DATE"),
   ("status","ENUM(pending, approved, completed, cancelled)"),("total_cost","NUMERIC(10,2)"),
   ("down_payment","NUMERIC(10,2)"),("balance_due","NUMERIC(10,2)"),("damage_notes","TEXT"),
   ("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("items", [("id (PK)","UUID"),("category_id (FK)","UUID"),("item_type","ENUM(product, rental)"),
   ("business","ENUM(upholstery, rental)"),("name","VARCHAR(100)"),("description","TEXT"),
   ("price","NUMERIC(10,2)"),("rental_cost","NUMERIC(10,2)"),("stock_quantity","INTEGER"),
   ("reorder_level","INTEGER"),("is_available","BOOLEAN"),("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("material_logs", [("id (PK)","UUID"),("material_id (FK)","UUID"),("changed_by (FK)","UUID"),
   ("change_type","ENUM(restock, used_in_service, adjustment, waste)"),("quantity_change","NUMERIC(10,2)"),
   ("note","TEXT"),("created_at","TIMESTAMPTZ")]),
 ("material_usages", [("id (PK)","UUID"),("material_log_id (FK)","UUID"),("item_id (FK)","UUID"),
   ("appointment_id (FK)","UUID"),("quantity_used","NUMERIC(10,2)"),("note","TEXT"),("created_at","TIMESTAMPTZ")]),
 ("reservation_items", [("id (PK)","UUID"),("reservation_id (FK)","UUID"),("item_id (FK)","UUID"),
   ("quantity","INTEGER"),("quantity_returned","INTEGER"),("quantity_damaged","INTEGER"),
   ("unit_cost","NUMERIC(10,2)")]),
 ("item_images", [("id (PK)","UUID"),("item_id (FK)","UUID"),("image_path","TEXT"),("caption","TEXT"),
   ("is_primary","BOOLEAN"),("sort_order","INTEGER"),("created_at","TIMESTAMPTZ")]),
 ("inventory_logs", [("id (PK)","UUID"),("item_id (FK)","UUID"),("changed_by (FK)","UUID"),
   ("change_type","ENUM(restock, sale, rental_out, return, adjustment)"),("quantity_change","INTEGER"),
   ("Note","TEXT"),("created_at","TIMESTAMPTZ")]),
 ("order_items", [("id (PK)","UUID"),("order_id (FK)","UUID"),("item_id (FK)","UUID"),("Quantity","INTEGER"),
   ("unit_price","NUMERIC(10,2)"),("Subtotal","NUMERIC(10,2)")]),
 ("transactions", [("id (PK)","UUID"),("order_id (FK)","UUID"),("total_due","NUMERIC(10,2)"),
   ("damage_penalty","NUMERIC(10,2)"),("amount_paid","NUMERIC(10,2)"),("balance_due","NUMERIC(10,2)"),
   ("payment_status","ENUM(unpaid, partial, paid)"),("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("damage_images", [("id (PK)","UUID"),("reservation_item_id (FK)","UUID"),("image_path","TEXT"),
   ("note","TEXT"),("created_at","TIMESTAMPTZ")]),
 ("notifications", [("id (PK)","UUID"),("user_id (FK)","UUID"),("appointment_id (FK)","UUID"),
   ("reservation_id (FK)","UUID"),("order_id (FK)","UUID"),("transaction_id (FK)","UUID"),
   ("notification_type","ENUM(booking_confirmed, reservation_approved, order_status_updated, transaction_completed)"),
   ("Channel","ENUM(sms, email, in_app)"),("Message","TEXT"),("Status","ENUM(pending, sent, failed)"),
   ("sent_at","TIMESTAMPTZ"),("created_at","TIMESTAMPTZ")]),
 ("payments", [("id (PK)","UUID"),("transaction_id (FK)","UUID"),
   ("payment_type","ENUM(full, down_payment, balance, penalty)"),("payment_method","ENUM(cash, gcash)"),
   ("Amount","NUMERIC(10,2)"),("Gateway","ENUM(none, paymongo)"),("gateway_intent_id","VARCHAR(100)"),
   ("gateway_charge_id","VARCHAR(100)"),("gateway_response","JSONB"),("checkout_url","TEXT"),
   ("Status","ENUM(pending, succeeded, failed, refunded)"),("processed_by","UUID"),
   ("receipt_number","VARCHAR(50)"),("paid_at","TIMESTAMPTZ"),("Note","TEXT"),
   ("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("deliveries", [("id (PK)","UUID"),("delivered_by (FK)","UUID"),("scheduled_date","DATE"),
   ("Status","ENUM(pending, scheduled, out_for_delivery, delivered, failed)"),("Note","TEXT"),
   ("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("delivery_orders", [("id (PK)","UUID"),("delivery_id (FK)","UUID"),("order_id (FK)","UUID"),
   ("recipient_name","VARCHAR(50)"),("Address","TEXT"),("nearest_landmark","VARCHAR(100)"),
   ("contact_number","CHAR(11)"),("contact_person","VARCHAR(100)"),
   ("Status","ENUM(pending, scheduled, out_for_delivery, delivered, failed)"),("delivered_at","TIMESTAMPTZ"),
   ("created_at","TIMESTAMPTZ"),("updated_at","TIMESTAMPTZ")]),
 ("delivery_items", [("id (PK)","UUID"),("delivery_order_id (FK)","UUID"),("order_item_id (FK)","UUID"),
   ("Quantity","INTEGER"),("created_at","TIMESTAMPTZ")]),
])
# The paper prints material_logs a second time as "TABLE 11"; one copy is enough here.
# Table numbers exactly as printed in the document (NOT renumbered).
PAPER_NUMBERS = {
    "users": 1, "categories": 2, "materials": 3, "appointments": 4, "reservations": 5,
    "items": 6, "material_logs": 7, "reservation_items": 8, "item_images": 9,
    "inventory_logs": 10, "material_usages": 12, "deliveries": 13, "delivery_orders": 14,
    "order_items": 15, "transactions": 16, "damage_images": 17, "notifications": 18,
    "payments": 19, "delivery_items": 20,
}

def norm(name):
    n = name.split(" (")[0].strip().lower()
    return {"note": "note", "channel": "channel", "message": "message", "status": "status",
            "quantity": "quantity", "subtotal": "subtotal", "amount": "amount",
            "gateway": "gateway"}.get(n, n)

def canon(typ: str) -> str:
    """Compare types ignoring case and spacing (DB reports 'uuid', paper prints 'UUID')."""
    t = typ.replace(" ", "").lower()
    return {"uuid(pk)": "uuid"}.get(t, t)

def compare(table):
    """Return per live column: (name, type_now, type_v8, status) + paper-only columns."""
    paper_cols = OrderedDict((norm(n), t) for n, t in PAPER.get(table, []))
    rows = []
    for name, typ, nul, mark in live[table]:
        key = norm(name)
        p = paper_cols.pop(key, None)
        if p is None:
            status = "new_v9" if is_v9(table, name) else "missing_in_paper"
        elif canon(p) != canon(typ):
            status = "changed_v9" if canon(v8_type(typ)) == canon(p) else "differs"
        else:
            status = "same"
        rows.append((name, typ, v8_type(typ), nul, mark, p, status))
    return rows, list(paper_cols.items())

CSS = """
body{margin:0;background:#fcfbf8;color:#3d3d35;font:14px/1.45 Arial,Helvetica,sans-serif;padding:28px 34px}
h1{font:400 34px/1.1 Georgia,'Times New Roman',serif;letter-spacing:-.02em;margin:0 0 4px}
h2{font:400 20px/1.2 Georgia,serif;margin:26px 0 10px}
.sub{color:#777269;font-size:13px;margin-bottom:18px}
.wrap{display:grid;grid-template-columns:1fr 1fr;gap:26px;align-items:start}
.pane{background:#fff;border:1px solid #e3ded5;border-radius:6px;padding:14px 16px}
.pane h3{font:600 12px Arial;letter-spacing:.08em;text-transform:uppercase;color:#777269;margin:0 0 8px}
table{border-collapse:collapse;width:100%}
th,td{padding:5px 8px;border-bottom:1px solid #eeeae2;text-align:left;vertical-align:top;font-size:13px}
th{font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;color:#777269;border-bottom:1px solid #d8d2c6}
td.t{font:12px Consolas,Menlo,monospace;color:#5b5144;word-break:break-word}
tr.miss td{background:#fdeee3} tr.diff td{background:#f5ecd2}
tr.new td{background:#e6efe3}
.legend{display:flex;gap:22px;font-size:12.5px;color:#5b5144;margin:14px 0 0;flex-wrap:wrap}
.sw{display:inline-block;width:13px;height:13px;border:1px solid #ccc;border-radius:3px;margin-right:6px;vertical-align:-2px}
.verdict{margin-top:16px;border-left:4px solid #8b7155;background:#fff;padding:10px 14px;font-size:13.5px}
.verdict b{color:#8b7155}
.absent{padding:22px;text-align:center;color:#a44334;font:400 17px Georgia,serif;border:1px dashed #a44334;border-radius:6px}
.ov td.name{font:600 13.5px Arial}
"""

def status_label(s):
    return {"same": "matches", "missing_in_paper": "not in paper", "new_v9": "added in v9",
            "changed_v9": "type grew in v9", "differs": "paper differs"}[s]

def cell_type(typ):
    return f'<td class="t">{html.escape(typ)}</td>'

def page(title, sub, body):
    return f"<!doctype html><html><head><meta charset='utf-8'><style>{CSS}</style></head><body><h1>{html.escape(title)}</h1><div class='sub'>{sub}</div>{body}</body></html>"

# ------------------------------------------------------------ per-table pages
tables_all = list(live.keys())
for t in tables_all:
    rows, extra = compare(t)
    num = PAPER_NUMBERS.get(t)
    in_paper = t in PAPER
    left = []
    left.append("<table><tr><th style='width:27%'>Field</th><th style='width:43%'>Type (v8 before)</th><th style='width:30%'>Status</th></tr>")
    for name, typ, t8, nul, mark, p, st in rows:
        cls = {"missing_in_paper": "miss", "new_v9": "new", "changed_v9": "diff", "differs": "diff"}.get(st, "")
        note = status_label(st)
        if st == "differs":
            note = f"paper says: {p}"
        marker = f" <span style='color:#8b7155'>({mark})</span>" if mark else ""
        left.append(f"<tr class='{cls}'><td><b>{html.escape(name)}</b>{marker}</td>{cell_type(t8)}<td style='font-size:12px'>{html.escape(note)}</td></tr>")
    for name, p in extra:
        left.append(f"<tr class='diff'><td><b>{html.escape(name)}</b></td><td class='t' style='color:#a44334'>— column does not exist</td><td style='font-size:12px'>paper says: {html.escape(p)}</td></tr>")
    left.append("</table>")

    right = []
    if in_paper:
        right.append("<table><tr><th style='width:38%'>Field (as printed)</th><th style='width:62%'>Type (as printed)</th></tr>")
        for name, p in PAPER[t]:
            right.append(f"<tr><td>{html.escape(name)}</td>{cell_type(p)}</td></tr>")
        right.append("</table>")
        for name, typ, t8, nul, mark, p, st in rows:
            if st == "changed_v9":
                right.append(f"<p style='font-size:12.5px;margin:10px 0 0;color:#4d6b3a'><b>Now (v9):</b> <span class='t' style='font-family:Consolas,Monaco,monospace'>{html.escape(typ)}</span></p>")
    else:
        right.append("<div class='absent'>This table is not in the document at all.</div>")

    issues = [r for r in rows if r[6] not in ("same",)] + [(",".join(n for n, _ in extra) or "extra", "", "", "", "", p, "paper-only") for p in [None]]
    n_miss = sum(1 for r in rows if r[6] == "missing_in_paper")
    n_new = sum(1 for r in rows if r[6] == "new_v9")
    n_chg = sum(1 for r in rows if r[6] == "changed_v9")
    n_dif = sum(1 for r in rows if r[6] == "differs")
    if not in_paper:
        verdict = "<b>Not in the paper.</b> The system has this table; the document's file structure does not list it."
    else:
        parts = []
        if n_dif: parts.append(f"{n_dif} field(s) whose type in the paper is different")
        if n_miss: parts.append(f"{n_miss} field(s) the paper is missing")
        if n_chg: parts.append(f"{n_chg} field(s) that grew when v9 was applied (not in the paper)")
        if n_new: parts.append(f"{n_new} field(s) added by v9 (not in the paper)")
        if extra: parts.append(f"the paper lists field(s) that <b>do not exist</b> in the database: {', '.join(n for n, _ in extra)}")
        verdict = "<b>The paper matches the database.</b>" if not parts else "<b>Differences: </b>" + "; ".join(parts) + "."
    legend = ("<div class='legend'>"
              "<span><i class='sw' style='background:#fdeee3'></i>in the database, missing from the paper</span>"
              "<span><i class='sw' style='background:#f5ecd2'></i>paper disagrees with the database</span>"
              "<span><i class='sw' style='background:#e6efe3'></i>added in v9 (after the paper)</span></div>")
    body = (f"<div class='wrap'><div class='pane'><h3>Database — schema v8 (before)</h3>{''.join(left)}</div>"
            f"<div class='pane'><h3>The document — {'TABLE ' + str(num) if in_paper else 'not listed'}</h3>{''.join(right)}</div></div>"
            f"{legend}<div class='verdict'>{verdict}</div>")
    sub = f"DARA schema &middot; table <b>{t}</b> &middot; {len(rows)} columns in the database &middot; left: before v9, right: what the paper says"
    (out_dir / f"table_{t}.html").write_text(page(f"Table: {t}", sub, body), encoding="utf-8")

# ------------------------------------------------------------- v9 after page
rows_rows = []
for t in ("orders", "deliveries", "delivery_orders"):
    rows_rows.append((t, "failure_reason", "— column did not exist —", "TEXT (nullable)"))
rows_rows.append(("demand_forecasts", "(whole table)", "— table did not exist —",
                  "item_id UUID FK, month DATE, predicted_quantity NUMERIC(10,2), "
                  "actual_quantity NUMERIC(10,2), model_info JSONB, created_at TIMESTAMPTZ"))
tb = ("<table><tr><th>Table</th><th>Change</th><th>Before (v8)</th><th>Now (v9)</th></tr>")
for t, n, a, b in rows_rows:
    tb += f"<tr class='new'><td><b>{t}</b></td><td>{html.escape(n)}</td><td class='t'>{html.escape(a)}</td><td class='t'>{html.escape(b)}</td></tr>"
# the two enum growths
tb += ("<tr class='new'><td><b>users</b></td><td>role (allowed values)</td>"
       "<td class='t'>ENUM(admin, inventory_staff, sales_staff, delivery_staff, customer)</td>"
       "<td class='t'>ENUM(admin, inventory_staff, sales_staff, delivery_staff, <b>upholstery_worker</b>, customer)</td></tr>")
tb += ("<tr class='new'><td><b>orders</b></td><td>status (allowed values)</td>"
       "<td class='t'>ENUM(pending, approved, complete, returned, cancelled)</td>"
       "<td class='t'>ENUM(pending, approved, <b>in_progress, ready_for_delivery, ready_for_pickup</b>, complete, returned, <b>failed</b>, cancelled)</td></tr>")
tb += "</table>"
body = (f"<div class='pane'><h3>Everything v9 changed (additive — nothing removed)</h3>{tb}</div>"
        "<div class='verdict'>These support the <b>Upholstery Worker</b> (production statuses, failure reasons) "
        "and the <b>AI forecast</b> (demand_forecasts). None of them are in the final document.</div>")
(out_dir / "v9_changes.html").write_text(page("Schema v9: before → after", "Applied 24 Nov 2026 on top of v8", body), encoding="utf-8")

# ---------------------------------------------------------------- overview
ov = "<table><tr><th>#</th><th>Table</th><th>Columns</th><th>In paper?</th><th>Paper vs database (v8)</th><th>v9 added</th></tr>"
for i, t in enumerate(tables_all, 1):
    rows, extra = compare(t)
    n_miss = sum(1 for r in rows if r[6] == "missing_in_paper")
    n_chg = sum(1 for r in rows if r[6] == "changed_v9")
    n_new = sum(1 for r in rows if r[6] == "new_v9")
    n_dif = sum(1 for r in rows if r[6] == "differs")
    if t not in PAPER:
        cls, verdict = "miss", "<b>not in the document</b>"
    else:
        bad = [x for x in (n_dif, n_miss, len(extra)) if x]
        if not bad and not n_chg:
            cls, verdict = "", "matches"
        elif not bad:
            cls, verdict = "", "matches v8 (v9 grew a type)"
        else:
            cls = "miss" if n_miss or len(extra) else "diff"
            bits = []
            if n_dif: bits.append(f"{n_dif} differs")
            if n_miss: bits.append(f"{n_miss} missing")
            if extra: bits.append(f"{len(extra)} not real")
            verdict = "<b>" + ", ".join(bits) + "</b>"
    v9 = (f"{n_new} col" if n_new else "") + (", " if n_new and n_chg else "") + (f"{n_chg} type" if n_chg else "")
    ov += f"<tr class='{cls}'><td>{i}</td><td class='name'><b>{t}</b></td><td>{len(rows)}</td><td>{'yes (Table '+str(PAPER_NUMBERS[t])+')' if t in PAPER else 'no'}</td><td>{verdict}</td><td>{v9 or '—'}</td></tr>"
ov += "</table>"
body = (f"<div class='pane'>{ov}</div>"
        f"<div class='legend'><span><i class='sw' style='background:#fdeee3'></i>paper is missing something</span>"
        "<span><i class='sw' style='background:#f5ecd2'></i>paper disagrees with the database</span></div>"
        "<div class='verdict'>Read from the live PostgreSQL database. The document prints 20 tables; "
        "the v8 database has 20 as well, but they are not the same set: <b>orders</b> is missing from the document "
        "and <b>material_logs</b> is printed twice (Tables 7 and 11). v9 adds a 22nd, <b>demand_forecasts</b>, "
        "which is also not in the document.</div>")
(out_dir / "overview.html").write_text(page("DARA schema: document vs database", "All tables in the live database, compared with G17 Chapter 1–3 (Revised)", body), encoding="utf-8")

print("wrote", len(tables_all) + 2, "pages to", out_dir)
for t in tables_all:
    rows, extra = compare(t)
    c = {s: sum(1 for r in rows if r[6] == s) for s in ("same", "missing_in_paper", "new_v9", "changed_v9", "differs")}
    print(f"  {t:20s} same={c['same']:2d} missing={c['missing_in_paper']:2d} new_v9={c['new_v9']} grew_v9={c['changed_v9']} differs={c['differs']} paper_only={len(extra)} {'[NOT IN PAPER]' if t not in PAPER else ''}")
