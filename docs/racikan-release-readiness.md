# Racikan release readiness (R5)

## Scope

R5 hardens R0–R4. Clinical per-output quantities, batch billing, one fee,
automatic canonical packaging, payment/accounting timing, and pharmacy statuses are unchanged.
No historical purchase backfill or production database mutation is performed.

## Authoritative mutation and lock audit

All operations below run inside database transactions. Model/request relationships
read before the transaction are not the authority for mutation.

| Entry point | Authoritative lock/read order and behavior |
| --- | --- |
| `RacikanIngredientImportService::import` (automatic/manual) | Sales transaction reload + editability → relevant Items sorted by ID → final prescription → clinical groups/ingredients sorted → group state → owned units. Existing ingredient source rows are reused; removed groups stay removed. |
| `RacikanPosComponentService::selectGroups/synchronize` | Sales transaction reload + editability → relevant Items sorted → authoritative clinical/group state → persisted detail rows. Fee ensure/remove and marker/totals writes remain atomic. Selection reloads supplied clinical models. |
| Packaging reconciliation | Sales transaction → sorted Items including ITM005 → clinical/group state → persisted details. Exact output units `bungkus`/`puyer` (trimmed, case-insensitive) automatically receive `qty_hasil` lembar. Other forms receive none. The old selection endpoint rejects all requests. |
| `removeGroup` | Sales transaction → sorted relevant Items → clinical group/state → delete only its ingredient/packaging details → synchronize fee/marker/totals. Removal state survives retries. |
| `TransaksiPostingService::finalize` | Sales transaction → early finalized-marker return, or sorted racikan Items → identity/completeness guards → persisted details → sorted stock Items → deduct stock and mark finalized atomically. |
| `PaymentService::payCash` | Sales transaction → valid finalization → existing/new payment → invoice/journal → pharmacy reconciliation. Existing successful cash returns unchanged; another successful method rejects. |
| `PaymentService::payQris` | Sales transaction → authoritative cart/finalization → payment attempt → existing gateway token reuse or gateway creation. No payment journal/queue before customer success. |
| `MidtransWebhookService::handle` | Unlocked order lookup identifies transaction only → sales transaction → payment reload → revalidate order/method → successful payment/journal/queue. Paid status cannot be downgraded by late pending/failed notifications. |
| `handleMidtransSettlement` | Unlocked payment ID lookup → sales transaction → payment reload. Terminal state/journal preserved. Racikan must already be finalized. A second successful payment is rejected. |
| `syncQrisStatus` | Sales transaction → current payment attempt → remote status validation → webhook reconciliation using the same locks. |
| `ensureForPaidTransaction` | Sales transaction → existing transaction queue → date sequence only when creating → queue insert. Queue uniqueness is authoritative. |
| `PharmacyPickupQueueService::transition` | Unlocked queue lookup identifies transaction only → sales transaction → queue reload → current qualification/status guard → timestamps/actor writes. Duplicate/stale actions reject. |

Shared Item locks intentionally precede clinical/group locks. Locking an ingredient
Item first and a packaging Item later could invert finalization's sorted stock
order across two transactions. Relevant Items include the attached prescription's
components, current details, canonical ITM005 and fee; unrelated inventory is not locked.

Customer journal writers now reload transaction → payment → detail state and
reject unfinalized racikan even when invoked directly. Bank payout retains its
existing payment-only terminal leaf lock; it does not acquire a transaction lock
afterward. Revenue classification uses persisted racikan Item-type snapshots so subsequent
master-type changes cannot move fee/packaging revenue into medicine revenue.
Ordinary classification and accounting calculations remain unchanged.

Racikan database failures roll back and produce a bounded reload/retry message at
the HTTP boundary. They are logged internally. Uniqueness errors are not ignored,
and money/gateway operations are not automatically replayed after database errors.

## Authoritative unique indexes

| Index | Columns |
| --- | --- |
| `detail_racikan_ingredient_unique` | `id_transaksi, e_resep_racikan_ingredient_id` |
| `detail_racikan_packaging_unique` | `id_transaksi, e_resep_racikan_id, id_item` |
| `detail_racikan_fee_unique` | `id_transaksi, racikan_fee_slot` |
| `racikan_pos_group_unique` | `id_transaksi, e_resep_racikan_id` |
| `prescription_pickup_queues_id_transaksi_unique` | `id_transaksi` |
| `pharmacy_queue_date_number_unique` | `queue_date, queue_number` |
| `detail_transaksi_rme_layanan_unique` | `id_transaksi, rme_layanan_id` |
| `pembayarans_order_id_unique` | `order_id` |

Ingredient/packaging/group clinical FKs use DELETE RESTRICT. Group-state ownership
uses transaction DELETE CASCADE; pharmacy queues restrict transaction deletion.
Ordinary prescription FK deletion behavior is unchanged. Nullable unique source
keys preserve legacy/manual rows. The database generates fee slot 1 only for fee
components, otherwise NULL; callers cannot omit that discriminator to duplicate fees.

There is no unique “one active attempt” payment index or unique journal-reference
index (journals have multiple entries). Transaction serialization, payment locks,
existing-attempt reuse, and under-lock journal checks enforce those boundaries.

## Read-only readiness check

```
php artisan racikan:check
php artisan racikan:check --without-packaging
```

The command reports schema fields, generated fee rule, unique indexes, clinical
RESTRICT FKs, database/version, InnoDB engines on MySQL/MariaDB, accounts 415/416,
and selected master configuration. It exits nonzero for blockers, including zero
price, missing/ambiguous units, inactive/wrong-type Items/accounts, or unavailable
packaging stock. It never seeds, writes, fixes configuration, or infers a packaging
choice. `--without-packaging` explicitly checks a no-additional-packaging deployment.
Stock sufficiency for the actual purchase quantity is still checked during POS
resolution and finalization. Existing snapshots retain resolved price/unit/factor.

JSA010 (JASA RACIK) is the dedicated jasa Item, default account 415.
The TA/demo seed price is Rp10.000; transaction pricing still reads Item master. ITM005 is the
canonical Kertas Perkamen identity, account 416; the normal master is reused.
Only ITM005 is supported; legacy packaging mappings are ignored. Packaging seeder defaults remain zero price/stock and must be configured before sale. No JSA001 fallback exists.

## Database/migration evidence and limits

SQLite tests create the complete schema, verify uniqueness/RESTRICT semantics,
and roll back R3 then R1 before reapplying R1 then R3, preserving legacy purchases
and clinical tables. MariaDB 10.4.28 grammar compiles both migrations up/down with
explicit FKs and an indexed generated nullable fee discriminator. Laravel omits
`VIRTUAL` in that SQL; virtual is MariaDB's default for generated columns.

MariaDB documentation supports indexed virtual generated columns:
https://mariadb.com/docs/server/reference/sql-statements/data-definition/create/generated-columns
Indexed virtual columns can require table-copy ALTER operations. Plan migration
maintenance time; no online/in-place DDL guarantee is made.

The bundled client identifies 10.4.28-MariaDB. Live application DB access was
blocked by sandbox `SQLSTATE[HY000] [2002] Operation not permitted`. No live
migration, engine inspection, destructive command, or contention test ran.
Sequential SQLite stale/interleaving simulations and uniqueness tests are not
proof of real InnoDB blocking/deadlock behavior. Live MariaDB verification remains
required before release.

## Owner's manual release checklist

1. Back up the database; prepare a restore plan before migration.
2. Apply the approved migrations; verify R1 provenance and R3 group-state indexes/FKs.
3. Run the master seeder only through the project's approved deployment process.
4. Configure active JSA010, its positive price, valid default unit, and account 415.
5. Configure ITM005 as active lainnya, positive price, default lembar with factor 1,
   opening stock, and account 416 when divided racikan is sold.
6. Run the read-only readiness command for the automatic ITM005 policy.
7. In an isolated MariaDB test database, verify fresh migrations, reverse-order
   rollback/reapply, unique fee slot, and overlapping import/packaging/removal/payment requests.
8. Test a cash racikan purchase and a QRIS racikan purchase (including duplicate callback/recovery).
9. Verify snapshot-based ingredient/packaging stock reduction occurs exactly once;
   Jasa Racik does not deduct stock.
10. Verify one pharmacy queue per paid transaction and pharmacist completion
    through waiting → preparing → ready → completed.

A rollback removes the introduced provenance fields/table by design. Do not use
schema rollback as a purchase reversal; after operational use, preserve/restore
historical provenance through the deployment backup plan.

## Remaining limits

No process-level InnoDB contention evidence is available in this sandbox. Existing
QRIS gateway HTTP calls remain inside transaction locks, so gateway latency holds
locks; remote success followed by local rollback is an existing reconciliation
risk. No distributed lock, gateway redesign, refund/reversal, partial pharmacy
status, or new business-feature phase is introduced.

### Jasa Racik master normalization

Apply `2026_10_06_030000_normalize_racikan_fee_master_identity` before running master seeders.
It moves legacy JSA_RACIK to JSA010 with all actual Item foreign-key references,
sets the approved TA/demo master price to Rp10.000, and uses a normal jasa unit.
Transaction name/unit/price/account snapshots and payment records remain unchanged.
An occupied JSA010 or invalid legacy master aborts the migration rather than merging Items.
Back up the database and apply during maintenance; the data migration changes master identity.
Rollback restores the legacy code and references, retaining the configured price/unit/name.
The old application version must be deployed together with rollback. Seeding never overwrites a subsequently configured price.

### Kertas Perkamen master normalization

`racikan:check` now defaults to **Packaging ITM005**. Existing ITM005 must be active,
`lainnya`, assigned to active revenue account 416, and have valid selling units,
a positive configured price, and available stock. The command remains read-only.
Seeder reruns preserve administrator-configured price, stock, active state, and units.
They do not create a second Kertas Perkamen when another code already owns that name.

Apply `2026_10_06_040000_normalize_racikan_packaging_master_identity` during maintenance,
after a backup. If ITM005 already exists, reuse it and assign account 416 only when needed.
If only legacy ITM_PERKAMEN exists, move its master and every actual Item foreign-key
reference to ITM005, retaining configured prices, stock, units, and historical purchase
snapshots. Exact `id_item` entries in `racikan_packaging_mappings` are remapped and the
settings cache is invalidated; unrelated mappings stay unchanged.
If both codes exist, or the target is another Item, abort without merging or deleting either.
Account 416 must already be valid; resolve conflicts explicitly before retrying.
This is forward-only data normalization: `down()` intentionally does not rename an
administrator's existing ITM005 or reset configuration. No schema is added.
Older application code can use `racikan:check --packaging=ITM005` after rollback.
No live migration or master-data write is performed by the implementation/tests.

### Automatic packaging policy

The cashier cannot select, omit, or change packaging. Exact trimmed, case-insensitive
output units `bungkus` and `puyer` use one ITM005 lembar per output unit. `qty_hasil`
must be a positive whole quantity; unsupported/fractional counts fail without rounding.
Other output units receive no packaging. Missing/inactive/misconfigured ITM005 fails
atomically; no other Item is substituted. Existing editable group decisions are
reconciled to this rule; removed groups stay removed and finalized carts stay frozen.
Valid resolved packaging snapshots survive retries and later master-factor changes.
Legacy mapping settings are neither consulted nor newly seeded.
