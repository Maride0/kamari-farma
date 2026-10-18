# Doctor honor settlement events (Phase 2)

New honor payments persist `doctor_fee_settlements`, exact `doctor_fee_settlement_details`, and a balanced journal pair linked by `jurnal_entries.doctor_fee_settlement_id`. No PDF is implemented.

## Authority and period

An entitlement is a positive `payment` credit to the account named `Utang Jasa Dokter`, linked through payment → transaction → selected doctor. The period uses the entitlement journal date. The paid amount copies the journal nominal; current percentages and Item master prices are never used.

Membership is one detail per journal entry, not per consultation or patient. `consultation_gross_snapshot` is the sum of positive JSA001 subtotals for that payment's transaction. If several credits belong to one payment, this gross snapshot repeats: a future PDF must group gross by payment rather than summing duplicated gross across entitlement lines. Missing patient relations remain nullable. No percentage, net-base, or discount-allocation history is invented.

## Transactions and concurrency

The service first locks the doctor row inside its transaction, before any consistent read. This serializes competing payments for that doctor, including empty periods, and avoids establishing a stale MySQL repeatable-read snapshot before waiting. Eligible entitlement rows are then selected with locking reads. A unique constraint on the entitlement journal ID independently prevents duplicate membership.

Header, membership, and debit-liability/credit-asset journal pair commit together. Deadlocks retry the entire transaction up to three times. Each event uses its own 29-character `HF-` + ULID reference; later recognized liabilities in the same period create another event, never modify the first.

## Legacy compatibility

Migration only adds schema: it does not create legacy headers/details or modify old journals.

Historical settlement journals with no structural settlement link still contribute to report paid totals using their original doctor/period assignments. New settlement totals use the linked header's doctor/period, not free text. Do not count both header totals and their journal debits.

If a doctor/period has an unlinked positive historical settlement debit, automatic payout for that period is blocked and the card explains why. Exact prior membership is unknown; subtracting an aggregate amount from unlinked entitlements cannot identify which rows remain payable. This phase does not resolve or invent that membership, including apparently late rows in such periods. Other periods and all new-model-only periods can settle normally.

## Immutability and provenance

Model events reject ordinary header/detail edits and deletes, appending details after journal posting, and changes/deletes to linked settlement journals or included entitlement journals. Historical FK references use RESTRICT. There is no edit/delete UI. Privileged raw SQL can bypass model guards; this is application-level immutability, not a tamper-proof database or electronic signature.

Doctor/payer/facility names, selected asset account name/code, paid time, note, and detail patient/RM/transaction/recognition values are captured at settlement time. Existing master data may still be updated without changing the snapshots. A future proof must render snapshots rather than replacing them with live names or percentages.

## Verification

Ordinary tests use SQLite in memory. The migration also has a no-connection MariaDB SQL compilation test.

`DoctorFeeSettlementMariaDbTest` is opt-in and never migrates a database. It requires a separately migrated disposable database, MySQL connection, and `HONOR_MYSQL_TEST_DATABASE` matching the connection database and beginning with `honor_phase2_`. Its worker processes exercise overlapping same-doctor requests under REPEATABLE READ, then late-accrual overlap, database uniqueness, and RESTRICT constraints. Never point it at the application database.
