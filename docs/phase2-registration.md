# Phase 2: practice schedules and actual registration time

## Operation

Configure `APP_TIMEZONE` through Laravel configuration (default `Asia/Jakarta`). Keep this operational timezone consistent: schedule times and `registered_at` use local wall time in that timezone, stored without a database-session timezone conversion. `ApplicationDateTime` explicitly interprets the stored timestamp using this configuration.

Admin → Dokter → Edit Dokter → Kelola Jadwal Praktik Terstruktur provides weekly interval management. Every stored interval is active; remove an interval to stop using it. Inactive doctor accounts are never available. Multiple intervals per day and simultaneous practice by different doctors are supported. Existing `jadwal_praktek` text is retained as reference only and is never parsed into availability.

Weekdays use ISO numbering, Monday = 1 through Sunday = 7. Intervals include their start and exclude their end. An end earlier than the start means the following day. Monday 22:00–08:00 therefore covers Tuesday 02:00 but not Tuesday 08:00. Adjacent intervals are valid. Duplicate and overlapping intervals are rejected, including Sunday-to-Monday overlaps. Equal start/end times are invalid; a full day can be represented by adjacent intervals.

Cashier registration displays today's intervals (including previous-night carryover), their statuses, and a read-only weekly modal. The dropdown lists each active on-duty doctor once. Empty availability disables the form. The server checks availability again after acquiring the doctor's database lock. Admin interval writes acquire that same lock.

Registrations have no slots, capacity checks, duration assumptions, patient-overlap restrictions, or queue numbers. Each registration creates a separate RME. Both reachable creation paths use `VisitRegistrationService`:

- Cashier registration creates an assigned draft.
- Doctor → e-Resep → from patient creates a claimed RME for the logged-in doctor and its prescription atomically. The doctor must be on duty; there is no override.

Client date/time fields are ignored during creation. One server/application-time value supplies both `registered_at` and `tgl_kunjungan`. Subsequent RME update/finalization requests prohibit date/time fields. The registered timestamp and registered visit date cannot be changed through model updates. Existing Phase 1 doctor identity protection and cancellation rules remain in force.

Legacy RMEs retain null `registered_at`; views show the historical visit date and an unavailable time instead of treating `created_at` as the registration timestamp. The old `Registrasi/RmeDraftController` has no route in the current application and was not activated; any future activation must use the authoritative registration service.

## Deployment and verification

Both migrations are additive. No legacy schedule text is transformed and no historical timestamp is fabricated. Doctors must have structured intervals entered before new registrations can succeed. Schedule rows have a restrictive doctor foreign key and a unique interval key. Historical doctor protection remains effective after schedule rows are removed.

Run migrations through the normal deployment process after backup and validation; this development task did not migrate the persistent database.

Focused verification:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit tests/Feature/DoctorScheduleRegistrationTest.php tests/Feature/PrescriptionToPosImportTest.php tests/Feature/RmeWorkflowTest.php tests/Feature/RmeCancellationTest.php tests/Feature/SalesTransactionPostingLockTest.php tests/Feature/DoctorHistoricalReferenceTest.php tests/Feature/DoctorPrescriptionDeletionAuthorizationTest.php
```

Full suite:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit
```

SQLite tests cover application behavior and additive migration preservation. Laravel-generated SQL for the two new migrations also ran on a disposable MariaDB 10.4.28 instance in bootstrap mode, against minimal prerequisite tables matching the relevant existing key types. Checks covered legacy data/null timestamps, the unique interval constraint, doctor foreign keys/deletion restriction, and datetime storage. This was not a full-schema MariaDB application test: the sandbox denied Unix-socket binding. Live MariaDB application/concurrency validation remains a deployment checkpoint.

No accounting behavior or Phase 3 work is included.
