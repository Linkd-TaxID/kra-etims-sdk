"""
KRA eTIMS SDK — Reporting Interface
=====================================
Exposes X (interim) and Z (daily end-of-day) reporting endpoints as strictly
typed Pydantic models so an accountant's ERP system can consume them without
parsing raw JSON.

Middleware endpoints (ground truth):
  GET  /v2/reports/daily-x?date=YYYY-MM-DD   — X Report (read-only)
  POST /v2/reports/daily-z?date=YYYY-MM-DD   — local day aggregate (no remote close)

The Z Report is deliberately POST because it finalises local day state. Calling it
twice after completion returns HTTP 409 with Z_REPORT_ALREADY_ISSUED.
Only that conflict raises ``ZReportAlreadyIssuedError``. Unresolved work
retains its middleware conflict code for recovery.

Usage (sync):
    x = client.reports.get_x_report("2026-03-11")
    print(x.band_b.taxable_amount)   # Decimal("43103.45")  # Band B = Standard VAT 16%

    z = client.reports.get_daily_z("2026-03-11")  # finalises the local aggregate
    print(z.vscu_acknowledged)       # False for local aggregation

Usage (async):
    x = await client.reports.get_x_report("2026-03-11")
    z = await client.reports.get_daily_z("2026-03-11")

KRA eTIMS Tax Band Mapping — KRA TIS for OSCU/VSCU v2.0 §4.1 (★ RESEARCH-VALIDATED):
    A = Exempt (0%)          — exempt supplies; no input credit allowed
    B = Standard VAT (16%)   — standard-rated goods and services ← B is the 16% band
    C = Zero-Rated (0%)      — exports, certain zero-rated supplies; input credit allowed
    D = Non-VAT (0%)         — supplies outside the VAT Act entirely
    E = Special Rate (8%)    — petroleum products, LPG per Kenya VAT Act
"""

from __future__ import annotations

from decimal import Decimal
from typing import Any, Dict, Optional, TYPE_CHECKING

from pydantic import BaseModel, Field

from .exceptions import KRAConflictError, ZReportAlreadyIssuedError


def _z_already_issued(date: Any, conflict: KRAConflictError) -> ZReportAlreadyIssuedError:
    """Typed Z-report conflict that keeps the original 409's response details."""
    error = ZReportAlreadyIssuedError(
        f"Z-Report already issued for date={date}: {conflict}", report_date=str(date))
    for attr in ("response_metadata", "request_id", "environment", "retry_after",
                 "http_status", "idempotency_key"):
        if hasattr(conflict, attr):
            setattr(error, attr, getattr(conflict, attr))
    return error

if TYPE_CHECKING:
    from .client import KRAeTIMSClient
    from .async_client import AsyncKRAeTIMSClient


# ---------------------------------------------------------------------------
# Strictly-Typed Report Models
# ---------------------------------------------------------------------------

class TaxBreakdown(BaseModel):
    """Per-band taxable (net) and VAT amounts for a single KRA tax band."""
    taxable_amount: Decimal = Field(default=Decimal("0"), description="Net taxable amount (excl. VAT)")
    tax_amount:     Decimal = Field(default=Decimal("0"), description="VAT / levy amount")


class XReport(BaseModel):
    """
    X-Report — interim (mid-day) totals.

    Safe to pull at any time during the business day.
    Does NOT reset VSCU counters or close the fiscal period.

    KRA eTIMS Tax Band Mapping (★ RESEARCH-VALIDATED — KRA TIS v2.0 §4.1):
        band_a = Exempt (0%)          band_b = Standard VAT (16%)
        band_c = Zero-Rated (0%)      band_d = Non-VAT (0%)
        band_e = Special Rate (8%)
    """
    report_date:   str
    report_time:   str = ""   # ISO-8601 timestamp of report generation (generatedAt)
    cu_serial:     str = ""   # VSCU serial number (not returned by current middleware)
    branch_id:     str
    tin:           str
    invoice_count: int
    band_a: TaxBreakdown = Field(default_factory=TaxBreakdown)  # A = Exempt (0%)
    band_b: TaxBreakdown = Field(default_factory=TaxBreakdown)  # B = Standard VAT (16%)
    band_c: TaxBreakdown = Field(default_factory=TaxBreakdown)  # C = Zero-Rated (0%)
    band_d: TaxBreakdown = Field(default_factory=TaxBreakdown)  # D = Non-VAT (0%)
    band_e: TaxBreakdown = Field(default_factory=TaxBreakdown)  # E = Special Rate (8%)
    total_taxable: Decimal
    total_vat:     Decimal
    total_amount:  Decimal
    raw:           Optional[Dict[str, Any]] = Field(None, exclude=True)

    @classmethod
    def from_api(cls, data: dict) -> "XReport":
        """
        Construct from the middleware JSON response.

        Actual middleware response shape (DailyReportService.generateXReport):
          {
            "reportType":  "X",
            "reportDate":  "2026-03-20",
            "tin":         "A000123456B",
            "branchId":    "00",
            "generatedAt": "2026-03-20T10:00:00Z",
            "summary": {
              "totalCount":     10,
              "totalAmount":    100000.00,
              "totalTaxAmount": 12000.00,
              "currency":       "KES",
              "taxBands": {
                "B": { "count": 5, "taxableAmount": 43103.45,
                       "taxAmount": 6896.55, "totalAmount": 50000.00 },
                ...
              }
            },
            "vscuSyncRequired": false
          }
        """
        payload = data.get("data", data)
        summary = payload.get("summary", {})
        bands   = summary.get("taxBands", {})

        def _band(code: str) -> TaxBreakdown:
            b = bands.get(code, {})
            return TaxBreakdown(
                taxable_amount=Decimal(str(b.get("taxableAmount", "0"))),
                tax_amount=Decimal(str(b.get("taxAmount", "0"))),
            )

        total_amt = Decimal(str(summary.get("totalAmount", "0")))
        total_tax = Decimal(str(summary.get("totalTaxAmount", "0")))

        return cls(
            report_date=payload.get("reportDate", ""),
            report_time=payload.get("generatedAt", ""),
            cu_serial=payload.get("cuSn", ""),
            branch_id=payload.get("branchId", payload.get("bhfId", "")),
            tin=payload.get("tin", ""),
            invoice_count=int(summary.get("totalCount", 0)),
            band_a=_band("A"),
            band_b=_band("B"),
            band_c=_band("C"),
            band_d=_band("D"),
            band_e=_band("E"),
            # totalTaxable is not a top-level field in the middleware response;
            # derived as totalAmount − totalTaxAmount (algebraically exact because
            # ∑taxableAmt + ∑taxAmt = ∑totalAmt across all transactions).
            total_taxable=total_amt - total_tax,
            total_vat=total_tax,
            total_amount=total_amt,
            raw=payload,
        )


class ZReport(BaseModel):
    """
    Z-Report — daily end-of-day totals.

    Finalises a local aggregate after admitted and unresolved work has settled.
    No supported remote fiscal-close endpoint is called. Local closure does not
    establish device or central KRA acknowledgement.

    Call once per day after close of trade; a second call for the same date
    raises ``ZReportAlreadyIssuedError`` (middleware returns HTTP 409 Conflict).

    KRA eTIMS Tax Band Mapping (★ RESEARCH-VALIDATED — KRA TIS v2.0 §4.1):
        band_a = Exempt (0%)          band_b = Standard VAT (16%)
        band_c = Zero-Rated (0%)      band_d = Non-VAT (0%)
        band_e = Special Rate (8%)
    """
    report_date:       str
    report_time:       str = ""   # ISO-8601 timestamp of report generation
    cu_serial:         str = ""   # VSCU serial number (not returned by current middleware)
    branch_id:         str
    tin:               str
    invoice_count:     int
    band_a: TaxBreakdown = Field(default_factory=TaxBreakdown)  # A = Exempt (0%)
    band_b: TaxBreakdown = Field(default_factory=TaxBreakdown)  # B = Standard VAT (16%)
    band_c: TaxBreakdown = Field(default_factory=TaxBreakdown)  # C = Zero-Rated (0%)
    band_d: TaxBreakdown = Field(default_factory=TaxBreakdown)  # D = Non-VAT (0%)
    band_e: TaxBreakdown = Field(default_factory=TaxBreakdown)  # E = Special Rate (8%)
    total_taxable:     Decimal
    total_vat:         Decimal
    total_amount:      Decimal
    period_number:     Optional[int]  = None   # VSCU Z-counter (increments each daily close)
    vscu_acknowledged: bool           = False  # Retained device acknowledgement, absent for local aggregates
    kra_acknowledged: bool = False
    closure_scope: str = "UNKNOWN"
    device_fiscal_close_supported: bool = False
    raw:               Optional[Dict[str, Any]] = Field(None, exclude=True)

    @classmethod
    def from_api(cls, data: dict) -> "ZReport":
        payload = data.get("data", data)
        summary = payload.get("summary", {})
        bands   = summary.get("taxBands", {})

        def _band(code: str) -> TaxBreakdown:
            b = bands.get(code, {})
            return TaxBreakdown(
                taxable_amount=Decimal(str(b.get("taxableAmount", "0"))),
                tax_amount=Decimal(str(b.get("taxAmount", "0"))),
            )

        total_amt = Decimal(str(summary.get("totalAmount", "0")))
        total_tax = Decimal(str(summary.get("totalTaxAmount", "0")))

        return cls(
            report_date=payload.get("reportDate", ""),
            report_time=payload.get("generatedAt", ""),
            cu_serial=payload.get("cuSn", ""),
            branch_id=payload.get("branchId", payload.get("bhfId", "")),
            tin=payload.get("tin", ""),
            invoice_count=int(summary.get("totalCount", 0)),
            band_a=_band("A"),
            band_b=_band("B"),
            band_c=_band("C"),
            band_d=_band("D"),
            band_e=_band("E"),
            total_taxable=total_amt - total_tax,
            total_vat=total_tax,
            total_amount=total_amt,
            period_number=payload.get("zReportNo") or payload.get("periodNo"),
            vscu_acknowledged=bool(payload.get("vscuAcknowledged", False)),
            kra_acknowledged=bool(payload.get("kraAcknowledged", False)),
            closure_scope=payload.get("closureScope", "UNKNOWN"),
            device_fiscal_close_supported=bool(payload.get("deviceFiscalCloseSupported", False)),
            raw=payload,
        )


# ---------------------------------------------------------------------------
# Sync Interface (attached to KRAeTIMSClient)
# ---------------------------------------------------------------------------

class ReportsInterface:
    """
    Reporting interface attached to ``KRAeTIMSClient.reports``.

    client.reports.get_x_report("2026-03-11")  → GET  /v2/reports/daily-x?date=
    client.reports.get_daily_z("2026-03-11")   → POST /v2/reports/daily-z?date=
    """

    def __init__(self, client: "KRAeTIMSClient") -> None:
        self._client = client

    def get_x_report(self, date: str) -> XReport:
        """
        Fetch an interim X-report for the given date (YYYY-MM-DD).

        Safe to call at any point during the business day — does not
        reset VSCU counters or close the fiscal period.
        """
        raw = self._client._request("GET", f"/v2/reports/daily-x?date={date}")
        return XReport.from_api(raw)

    def get_daily_z(self, date: str) -> ZReport:
        """
        Finalise the local day aggregate for the given date (YYYY-MM-DD).

        Unresolved admissions, prerequisites, dispatch and stock block closure.
        This endpoint does not invoke a device fiscal close or prove KRA acceptance.
        A completed local report raises ``ZReportAlreadyIssuedError`` on repetition;
        other conflicts retain their middleware code for supported recovery.
        """
        try:
            raw = self._client._request("POST", f"/v2/reports/daily-z?date={date}")
        except KRAConflictError as exc:
            if exc.code != "Z_REPORT_ALREADY_ISSUED":
                raise
            raise _z_already_issued(date, exc) from exc
        return ZReport.from_api(raw)


# ---------------------------------------------------------------------------
# Async Interface (attached to AsyncKRAeTIMSClient)
# ---------------------------------------------------------------------------

class AsyncReportsInterface:
    """
    Async reporting interface attached to ``AsyncKRAeTIMSClient.reports``.

    await client.reports.get_x_report("2026-03-11")
    await client.reports.get_daily_z("2026-03-11")
    """

    def __init__(self, client: "AsyncKRAeTIMSClient") -> None:
        self._client = client

    async def get_x_report(self, date: str) -> XReport:
        """Fetch an interim X-report (YYYY-MM-DD). Does not reset VSCU counters."""
        raw = await self._client._request("GET", f"/v2/reports/daily-x?date={date}")
        return XReport.from_api(raw)

    async def get_daily_z(self, date: str) -> ZReport:
        """
        Finalise the local day aggregate (YYYY-MM-DD), subject to unresolved work.

        No device fiscal close or KRA acknowledgement is implied. Only an already
        completed report raises ``ZReportAlreadyIssuedError``; other conflicts propagate.
        """
        try:
            raw = await self._client._request("POST", f"/v2/reports/daily-z?date={date}")
        except KRAConflictError as exc:
            if exc.code != "Z_REPORT_ALREADY_ISSUED":
                raise
            raise _z_already_issued(date, exc) from exc
        return ZReport.from_api(raw)
