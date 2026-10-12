# TRX-000009 treatment revenue correction

Read-only application database audit on 2026-10-12 confirmed that the first
medical-material correction is already present. This second correction has
**not** been executed against the application database.

Transaction: `TRX-000009`, RME `RME20260922012223BEXPJZ`, paid, finalized at
`2026-10-06 18:41:19`, subtotal/total Rp251.500, discount zero.

| Detail ID | Item | Snapshot | Qty | Price/subtotal | Provenance | Account before → after |
| --- | --- | --- | --- | --- | --- | --- |
| 27 | JSA001 | KONSULTASI DOKTER | 1 | Rp200.000 | Manual consultation | 412 → 412 |
| 28 | JSA002 | TINDAKAN: NEBULIZER | 1 | Rp35.000 | RME service 2 | **412 → 418** |
| 29 | ITM001 | Masker Nebulizer Dewasa | 1 | Rp15.000 | RME material 7, service 2 | 417 → 417 |
| 30 | ITM004 | Sarung Tangan Medis | 1 | Rp1.500 | RME material 8, service 2 | 417 → 417 |

Service 2 is `tindakan`, quantity 1, tariff Rp35.000, with historical source account
412. It remains unchanged. Item JSA002 already uses 418. Account 418 exists as
active revenue **Pendapatan Tindakan Medis**; neither master is updated here.

QRIS payment `PB261006184119VTFWYR` is `paid_by_customer`: gross Rp251.500,
net Rp249.739, fee/MDR Rp1.761. Its current payment journal has exactly five rows:

| Journal ID | Side | Account | Before | After |
| --- | --- | --- | --- | --- |
| 39 | Credit | 412 — Pendapatan Jasa Konsultasi | Rp115.000 | **Rp80.000** |
| 40 | Credit | 212 — Utang Jasa Dokter | Rp120.000 | Rp120.000 |
| 41 | Credit | 417 — Penjualan Bahan/Alat Medis | Rp16.500 | Rp16.500 |
| 42 | Debit | 113 — Dana QRIS dalam Settlement | Rp249.739 | Rp249.739 |
| 43 | Debit | 521 — Beban MDR QRIS | Rp1.761 | Rp1.761 |
| New, automatic ID | Credit | 418 — Pendapatan Tindakan Medis | — | **Rp35.000** |
| Total debit / credit | | | Rp251.500 / Rp251.500 | Rp251.500 / Rp251.500 |

The consultation facility/doctor allocation remains Rp80.000 / Rp120.000. No
doctor allocation applies to the Rp35.000 treatment.

## Opt-in mechanism

The new file is:

`database/corrections/2026_10_12_030000_correct_trx_000009_treatment_revenue.php`

It is outside the automatic migration directory and requires separate explicit
execution. It does not edit or invoke the previous material correction artifact.

Within one database transaction it locks/verifies the exact transaction, four
detail IDs and their values/provenance, RME service/material sources, Item types,
active account 418, the single audited QRIS payment, and audited journal IDs
39–43. Material details 29/30 and journal 41 must already be 417. Unexpected
legacy revenue journals are rejected.

Only the complete original treatment state or complete corrected state is
accepted. Partial detail changes, a reduced 412 credit without a matching 418
credit, duplicate/malformed treatment credits, changed amounts, and unexpected
payment structures abort without correction writes.

The mutation changes only detail 28's account and journal 39's amount, then
appends one 418 credit with an automatically allocated journal ID. The inserted
row uses `Pendapatan Tindakan Medis`, credit position `K`, Rp35.000, and copies
the original payment journal's date, reference, assignment, and posting timestamps.
Existing row IDs, descriptions, timestamps, and all other fields are preserved.
The journal must balance at Rp251.500 before and after the correction. A complete
corrected state is verified and becomes a no-op; automatic rollback is rejected.

No Item/COA master, ordinary migration, clinical source, payment/lifecycle,
doctor-fee, stock, queue, or other transaction is updated. The previous material
correction remains intact. Tests compare every persisted table and cover an
insertion failure rolling back both preceding updates and the inserted row.

For a future separately authorized application, the explicit command is:

```sh
php artisan migrate --path=database/corrections/2026_10_12_030000_correct_trx_000009_treatment_revenue.php
```

Do not execute this command during review or commit preparation. Re-audit the
target before application rather than relaxing guards around unexpected data.
