# Medical treatment revenue classification

Read-only local database audit on 2026-10-12 found the following jasa masters.
No application database migration was run while preparing this change.

| Category | Item | Current account | Account after ordinary classification migration |
| --- | --- | --- | --- |
| Consultation | JSA001 — KONSULTASI DOKTER | 412 | 412 |
| Treatment | JSA002 — TINDAKAN: NEBULIZER | 412 | 418 |
| Treatment | JSA003 — TINDAKAN: RAWAT LUKA | 412 | 418 |
| Treatment | JSA004 — TINDAKAN: SUNTIK IM | 412 | 418 |
| Lab | JSA005 — LAB: CEK GULA DARAH | 412 | 412 |
| Lab | JSA006 — LAB: CEK KOLESTEROL | 412 | 412 |
| Lab | JSA007 — LAB: CEK ASAM URAT | 412 | 412 |
| Immunization | JSA008 — IMUNISASI: VAKSIN ANAK | 412 | 412 |
| Immunization | JSA009 — IMUNISASI: VAKSIN DEWASA | 412 | 412 |
| Other jasa: racik | JSA010 — JASA RACIK | 415 | 415 |

There were no additional jasa masters in the audited application database.
The lab/immunization account choices remain a follow-up classification decision;
this phase intentionally preserves their persisted accounts.

## Account selection and root cause

413 is occupied by **Pendapatan Jasa Laboratorium**. Although the audited database
had zero Items, transaction details, or journal entries using it, the account is
reserved and is not renamed. Codes 414–417 are occupied as well. A separate query
confirmed 418 was absent across all account types.

The new account is **418 — Pendapatan Tindakan Medis**, active revenue with credit
normal balance under Pendapatan. The journal/ledger account lists query COA
normally and require no hard-coded account-list changes. Accounts 412, 413, 415,
416, and 417 retain their identities and names.

The old ItemSeeder mapped every jasa to 412. ItemService also defaults generic
jasa to 412, with no structured procedure subtype. ItemService and the Admin UI
keep that generic behavior; only the three explicit master identities are refined.

## Bounded master migration and seeding

`2026_10_12_020000_classify_medical_treatment_revenue.php` creates/validates 418 and
updates only JSA002/JSA003/JSA004 with their exact canonical names, type `jasa`,
and old account 412. Missing/renamed/retyped Items and custom mappings are skipped.
An occupied or inactive 418 aborts the migration transaction.

The migration changes no transaction detail, clinical service snapshot, payment,
journal, stock, queue, or doctor-fee data. Re-running is safe. Rollback retains the
correction and account because new historical snapshots may reference it.

ItemSeeder assigns the known procedures to 418 on fresh creation, normalizes
confirmed legacy 412 treatment masters on re-seeding, and preserves existing
jasa account assignments elsewhere, including custom lab/immunization assignments.

## RME and posting

New RME procedures capture the corrected Item master account. Older RME treatment
sources may retain 412; the read-only audit found such a JSA002 source. For an
editable POS cart, MedicalTreatmentRevenueService resolves this legacy 412 to 418
only when the exact known treatment master already uses 418. It does not mutate
the RME source. Explicit custom source accounts remain authoritative. Finalized
transactions cannot enter this synchronization path.

PaymentJournalService is unchanged. Only JSA001 receives the configured doctor /
facility split; other jasa credit their detail account snapshot at gross price,
with applicable discount shown separately. The ordinary master migration never
reposts or rewrites historical payment journals. Existing finalized treatment
detail snapshots on 412 remain 412.

For a new consultation Rp200.000 + nebulizer Rp35.000 + materials Rp16.500 with
the existing 60% doctor setting and no discount:

| Credit account | Amount |
| --- | --- |
| 212 — Utang Jasa Dokter | Rp120.000 |
| 412 — Pendapatan Jasa Konsultasi | Rp80.000 |
| 417 — Penjualan Bahan/Alat Medis | Rp16.500 |
| 418 — Pendapatan Tindakan Medis | Rp35.000 |

Total credit is Rp251.500. Cash debits 111 by that amount; QRIS debits settlement
113 by Rp249.739 and MDR 521 by Rp1.761 under the existing 0.7% MDR setting.
Obat remains 411, JSA010 remains 415, and ITM005 packaging remains 416.
