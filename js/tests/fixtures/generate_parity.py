"""Generate parity.json: what the Python SDK computes and sends, for the TypeScript tests.

Run from the repository root with the Python SDK installed:
    python js/tests/fixtures/generate_parity.py

Every taxpayer PIN here is on the repository's synthetic allowlist.
"""
import json
from decimal import Decimal
from pathlib import Path

from kra_etims import calculate_item, build_invoice_totals, SaleInvoice
from kra_etims.models import (
    to_middleware_sale_payload,
    StockAdjustmentLine, StockAdjustmentRequest, StockMasterRequest, ItemRegistration, ReturnLine,
)
from kra_etims._base_client import _encode_json_body

SELLER, BUYER = "A000123456B", "P051234567A"
FIELDS = ["itemCd", "itemNm", "itemClsCd", "pkgUnitCd", "pkg", "qtyUnitCd", "qty", "uprc", "splyAmt",
          "dcRt", "dcAmt", "totAmt", "taxTyCd", "taxblAmt", "taxAmt"]

# (name, code, price, band, kwargs, itemClsCd)
ITEM_CASES = [
    ("Consulting", "SRV-001", "5800", "B", {}, None),
    ("Fee", "SKU2", "1000", "B", {"price_is_inclusive": False}, None),
    ("Widget", "SKU3", "100", "B", {"qty": "10"}, None),
    ("Measured service", "SKU4", "209.40", "B", {"qty": "15.456"}, None),
    ("Maize flour 2kg", "FLOUR-2KG", "200", "A", {"qty": "2"}, "10101601"),
    ("Soda 500ml", "SODA-500", "70", "B", {"qty": "2"}, "5059690800"),
    ("Service", "SVC-A", "650", "B", {"qty": "5", "discount": "50"}, "10101601"),
    ("Service pct", "SVC-B", "999.99", "B", {"qty": "3", "discount_rate": "12.5"}, "10101601"),
    ("Petrol", "PMS", "189.95", "E", {"qty": "31.579", "qty_unit_cd": "LTR"}, None),
    ("Export", "EXP-1", "12345.67", "C", {}, None),
    ("Non VAT", "NV-1", "0.01", "D", {"qty": "7"}, None),
    ("Odd", "ODD", "0.03", "B", {"qty": "3"}, None),
    ("Penny", "PNY", "0.05", "B", {"qty": "1.0001"}, None),
    ("Big", "BIG", "9999999.99", "B", {"qty": "3.3333"}, None),
    ("Exclusive", "EX-2", "123.45", "B", {"price_is_inclusive": False, "qty": "7"}, None),
    ("Int price", "INT", 250, "B", {"qty": 4}, None),
]

# Invoices: lists of item-case indexes, buyer, payment type
INVOICE_CASES = [
    {"invcNo": "INV-0001", "items": [0], "buyer": False, "pmt": "01"},
    {"invcNo": "INV-0002", "items": [2, 3], "buyer": False, "pmt": "06"},
    {"invcNo": "INV-0003", "items": [4, 5], "buyer": True, "pmt": "01"},
    {"invcNo": "INV-0004", "items": [6, 7], "buyer": True, "pmt": "02"},
    {"invcNo": "INV-0005", "items": [11, 11, 11, 11, 11, 11, 11], "buyer": False, "pmt": "01"},
    {"invcNo": "INV-0006", "items": [12, 13, 14, 15], "buyer": True, "pmt": "06"},
    {"invcNo": "INV-0007", "items": [9], "buyer": False, "pmt": "01"},
    {"invcNo": "INV-0008", "items": [10, 10], "buyer": False, "pmt": "01"},
]

UNICODE_NAME = "Chai ya Tangawizi — kikombe ☕ " + "x" * 210


def item(idx, *, name=None):
    n, code, price, band, kw, cls = ITEM_CASES[idx]
    detail = calculate_item(name or n, code, price, band, **kw)
    if cls:
        detail.itemClsCd = cls
    return detail


def dump_item(d):
    return {f: (None if getattr(d, f) is None else str(getattr(getattr(d, f), "value", getattr(d, f)))) for f in FIELDS}


def main():
    out = {"items": [], "invoices": [], "stock": [], "stockMaster": [], "registration": [], "creditNote": []}
    for idx, (n, code, price, band, kw, cls) in enumerate(ITEM_CASES):
        ts_kw = {"qty": kw.get("qty"), "priceIsInclusive": kw.get("price_is_inclusive"),
                 "qtyUnitCd": kw.get("qty_unit_cd"), "discount": kw.get("discount"),
                 "discountRate": kw.get("discount_rate")}
        out["items"].append({"args": [n, code, price, band, {k: v for k, v in ts_kw.items() if v is not None}],
                             "expected": dump_item(item(idx))})

    cases = INVOICE_CASES + [{"invcNo": "INV-UNICODE", "items": [0, 2], "buyer": False, "pmt": "01", "unicode": True}]
    for case in cases:
        details = [item(i, name=UNICODE_NAME if case.get("unicode") and pos == 0 else None)
                   for pos, i in enumerate(case["items"])]
        totals = build_invoice_totals(details)
        kwargs = dict(tin=SELLER, bhfId="00", invcNo=case["invcNo"], confirmDt="20261207145500",
                      pmtTyCd=case["pmt"], itemList=details, **totals)
        if case["buyer"]:
            kwargs.update(custPin=BUYER, custNm="Duka la Mfano Ltd")
        invoice = SaleInvoice(**kwargs)
        out["invoices"].append({
            "invoice": {
                "tin": SELLER, "bhfId": "00", "invcNo": case["invcNo"], "confirmDt": "20261207145500",
                "pmtTyCd": case["pmt"], **({"custPin": BUYER, "custNm": "Duka la Mfano Ltd"} if case["buyer"] else {}),
                "totItemCnt": totals["totItemCnt"], "totTaxblAmt": str(totals["totTaxblAmt"]),
                "totTaxAmt": str(totals["totTaxAmt"]), "totAmt": str(totals["totAmt"]),
                "itemList": [dump_item(d) for d in details],
            },
            "body": _encode_json_body(to_middleware_sale_payload(invoice)).decode("utf-8"),
        })

    for lines, extra in [
        ([dict(itemCd="KE1NTU0000001", itemNm="Flour", ioType="M", qty=Decimal("10"), prc=Decimal("180"), taxTyCd="A")], {}),
        ([dict(itemCd="KE1NTU0000002", itemNm="Soda", ioType="A", qty=Decimal("2.5"), prc=Decimal("70.00"),
               taxTyCd="B", barcode="6001234500012", totDcAmt=Decimal("5"))],
         dict(custTin=BUYER, custNm="Duka", remark="Spoilt crates", orgSarNo=3)),
    ]:
        request = StockAdjustmentRequest(lines=[StockAdjustmentLine(**l) for l in lines], **extra)
        ts_lines = [{k: str(v) if isinstance(v, Decimal) else v for k, v in l.items()} for l in lines]
        out["stock"].append({"input": {"lines": ts_lines, **extra},
                             "body": _encode_json_body(request.model_dump(mode="json", exclude_none=True)).decode()})

    master = StockMasterRequest(originalIoKey="stock-io-1", itemCd="KE1NTU0000001", rsdQty=Decimal("42.50"))
    out["stockMaster"].append({"input": {"originalIoKey": "stock-io-1", "itemCd": "KE1NTU0000001", "rsdQty": "42.50"},
                               "body": _encode_json_body(master.model_dump(mode="json")).decode()})

    reg = ItemRegistration(sku="FLOUR-2KG", itemNm="Maize flour 2kg", itemClsCd="10101601", taxTyCd="A",
                           unitPrice=Decimal("200.00"))
    out["registration"].append({"input": {"sku": "FLOUR-2KG", "itemNm": "Maize flour 2kg", "itemClsCd": "10101601",
                                          "taxTyCd": "A", "unitPrice": "200.00"},
                                "body": _encode_json_body(reg.model_dump(mode="json")).decode()})

    # Mirrors KRAeTIMSClient.issue_credit_note body construction.
    lines = [ReturnLine(originalItemSeq=1, qty=Decimal("1.50"))]
    body = {"clientReference": "CN-0001", "reason": "Damaged on delivery",
            "returnLines": [l.model_dump(mode="json") for l in lines], "reasonCode": "03"}
    out["creditNote"].append({"input": {"clientReference": "CN-0001", "reason": "Damaged on delivery",
                                        "returnLines": [{"originalItemSeq": 1, "qty": "1.50"}], "reasonCode": "03"},
                              "body": _encode_json_body(body).decode()})

    path = Path(__file__).with_name("parity.json")
    path.write_text(json.dumps(out, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
    print(f"wrote {path} ({len(out['items'])} items, {len(out['invoices'])} invoices)")


if __name__ == "__main__":
    main()
