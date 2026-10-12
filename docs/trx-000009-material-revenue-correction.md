# TRX-000009 bounded historical correction

Read-only application database audit on 2026-10-12 confirmed the following
persisted structure. The correction has **not** been applied to the application
database.

Transaction: `TRX-000009`, RME `RME20260922012223BEXPJZ`, paid and finalized at
`2026-10-06 18:41:19`; subtotal/total Rp251.500, discount zero.

| Detail ID | Item | Snapshot | Qty | Price/subtotal | Provenance | Account before → after |
| --- | --- | --- | --- | --- | --- | --- |
| 27 | JSA001 | KONSULTASI DOKTER | 1 | Rp200.000 | Manual consultation | 412 → 412 |
| 28 | JSA002 | TINDAKAN: NEBULIZER | 1 | Rp35.000 | RME service 2 | 412 → 412 |
| 29 | ITM001 | Masker Nebulizer Dewasa | 1 | Rp15.000 | RME material 7, service 2 | 411 → 417 |
| 30 | ITM004 | Sarung Tangan Medis | 1 | Rp1.500 | RME material 8, service 2 | 411 → 417 |

Both material rows have `item_type_snapshot = lainnya`, stock factor 1,
`billing_resolution = automatic`, and matching `lainnya` Item masters. Their
units are `pcs` and `pasang`. Both masters already use 417; no master updates
are needed here.

QRIS payment: `PB261006184119VTFWYR`, `paid_by_customer`, gross Rp251.500,
net Rp249.739, fee/MDR Rp1.761. The audit found these payment journal rows:

| Journal ID | Side | Account before → after | Amount |
| --- | --- | --- | --- |
| 39 | Credit | 412 → 412 Pendapatan Jasa Konsultasi | Rp115.000 |
| 40 | Credit | 212 → 212 Utang Jasa Dokter | Rp120.000 |
| 41 | Credit | 411 Penjualan Obat → 417 Penjualan Bahan/Alat Medis | Rp16.500 |
| 42 | Debit | 113 → 113 Dana QRIS dalam Settlement | Rp249.739 |
| 43 | Debit | 521 → 521 Beban MDR QRIS | Rp1.761 |
| Total | Debit / Credit | | Rp251.500 / Rp251.500 |

## Mechanism

`database/corrections/2026_10_12_010000_correct_trx_000009_material_revenue.php`
is an explicit opt-in Laravel data migration, outside `database/migrations`.
Ordinary application migrations and fresh test schemas do not run it. This
also allows the correction to fail clearly when the target transaction is absent.

It locks and verifies the audited transaction, exact detail/Item/provenance IDs,
source amounts, active revenue account 417, QRIS payment, and five journal rows.
It accepts only a completely original 411 state or a completely corrected 417
state. Partial corrections, unexpected accounts, missing/extra payment journals,
and different financial/provenance structures abort without correction writes.

The database transaction updates only detail accounts 29/30 and journal 41's
account and description. It preserves journal IDs, amounts, references,
timestamps, all other detail columns, and all payment/lifecycle records. A second
execution verifies the corrected structure and makes no writes. Automatic
rollback is deliberately rejected rather than restoring an incorrect account.

For a future separately authorized application, the explicit command is:

```sh
php artisan migrate --path=database/corrections/2026_10_12_010000_correct_trx_000009_material_revenue.php
```

Do not run this command as part of review or commit preparation. Re-audit before
application; any mismatch must be investigated instead of loosening the guards.
