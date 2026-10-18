<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DoctorFeeSettlement;
use App\Models\DoctorFeeSettlementDetail;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\DoctorFeeSettlementService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DoctorFeeSettlementEventTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private User $admin;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas', '112' => 'Bank', '212' => 'Utang Jasa Dokter', '412' => 'Pendapatan Jasa Konsultasi', '418' => 'Pendapatan Tindakan Medis'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => $code], ['nama_akun' => $name]);
        }
        $this->admin = User::factory()->create(['name' => 'Admin Pembayar', 'role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
        $this->doctor = $this->doctor('DOC-1', 'Dokter Asli');
        Setting::set('apotek_name', 'Kamari Farma Asli');
        Setting::set('apotek_address', 'Alamat Asli');
        Setting::set('apotek_phone', '021123456');
        Setting::set('apotek_sia', 'SIA-ASLI');
    }

    #[DataProvider('sources')]
    public function test_creates_exact_membership_snapshots_and_balanced_structurally_linked_journal(string $source, string $account): void
    {
        [$first, $payment, $trx, $patient] = $this->entitlement(120000);
        [$second] = $this->entitlement(120000);
        $before = JurnalEntry::whereIn('id', [$first->id, $second->id])->get()->toJson();
        $result = $this->settle($source, 'Catatan terpisah');
        $settlement = DoctorFeeSettlement::with('details', 'journalEntries')->findOrFail($result['settlement_id']);
        $this->assertSame(240000, $settlement->total_amount);
        $this->assertSame($source, $settlement->payment_source);
        $this->assertSame($account, $settlement->payment_account_code);
        $this->assertSame(Coa::findOrFail($account)->nama_akun, $settlement->payment_account_name_snapshot);
        $this->assertSame('Catatan terpisah', $settlement->note);
        $this->assertSame($this->admin->id, $settlement->created_by);
        $this->assertSame('Admin Pembayar', $settlement->payer_name_snapshot);
        $this->assertSame('DOC-1', $settlement->doctor_id);
        $this->assertSame('Dokter Asli', $settlement->doctor_name_snapshot);
        $this->assertSame(2026, $settlement->period_year);
        $this->assertSame(10, $settlement->period_month);
        $this->assertSame('Kamari Farma Asli', $settlement->facility_name_snapshot);
        $this->assertSame('Alamat Asli', $settlement->facility_address_snapshot);
        $this->assertSame('021123456', $settlement->facility_phone_snapshot);
        $this->assertSame('SIA-ASLI', $settlement->facility_sia_snapshot);
        $this->assertNotNull($settlement->paid_at);
        $this->assertLessThanOrEqual(30, strlen($settlement->settlement_reference));
        $this->assertSame([$first->id, $second->id], $settlement->details->pluck('entitlement_journal_entry_id')->all());
        $detail = $settlement->details->first();
        $this->assertSame($payment->id_pembayaran, $detail->payment_id);
        $this->assertSame($trx->id_transaksi, $detail->transaction_id);
        $this->assertSame($trx->no_transaksi, $detail->transaction_number_snapshot);
        $this->assertSame($patient->id_pasien, $detail->patient_id);
        $this->assertSame($patient->nama_pasien, $detail->patient_name_snapshot);
        $this->assertSame($patient->no_rm, $detail->patient_no_rm_snapshot);
        $this->assertSame(200000, $detail->consultation_gross_snapshot);
        $this->assertSame('2026-10-02', $detail->recognition_date->toDateString());
        $this->assertSame($settlement->total_amount, $settlement->details->sum('entitlement_amount'));
        $this->assertCount(2, $settlement->journalEntries);
        $this->assertSame(240000, $settlement->journalEntries->where('kode_akun', '212')->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(240000, $settlement->journalEntries->where('kode_akun', $account)->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame([$settlement->settlement_reference], $settlement->journalEntries->pluck('ref_id')->unique()->all());
        $this->assertSame(['doctor_fee_settlement'], $settlement->journalEntries->pluck('ref_type')->unique()->all());
        $this->assertSame($before, JurnalEntry::whereIn('id', [$first->id, $second->id])->get()->toJson());
    }

    public static function sources(): array
    {
        return [['cash', '111'], ['bank', '112']];
    }

    public function test_eligibility_uses_positive_payment_liability_and_exact_doctor_recognition_month(): void
    {
        [$valid, $payment] = $this->entitlement(120000);
        $this->entitlement(90000, $this->doctor('OTHER', 'Other Doctor'));
        $this->entitlement(80000, null, '2026-09-30');
        $this->entitlement(0);
        $this->entitlement(-1);
        [$unrelated] = $this->entitlement(70000);
        $unrelated->update(['kode_akun' => '418']);
        $legacy = $this->entitlement(60000)[0];
        $legacy->update(['ref_type' => 'revenue']);
        $debit = $this->entitlement(50000)[0];
        $debit->update(['posisi_dr_cr' => 'D']);
        // An unpaid patient transaction has no recognized payment journal.
        $absent = $this->entitlement(40000);
        $absent[0]->delete();
        $absent[1]->update(['status_pembayaran' => 'unpaid']);
        $payment->update(['tgl_pembayaran' => '2026-11-01']);
        $result = $this->settle();
        $this->assertSame(120000, $result['amount']);
        $this->assertSame([$valid->id], DoctorFeeSettlementDetail::pluck('entitlement_journal_entry_id')->all());
    }

    public function test_existing_posted_liability_remains_authority_not_item_reclassification_or_current_percentage(): void
    {
        [$entry, $payment, $trx] = $this->entitlement(12345);
        DB::table('detail_transaksis')->where('id_transaksi', $trx->id_transaksi)->update(['id_item' => 'JSA002']);
        Setting::set('doctor_fee_percent', '99');
        $this->assertSame(12345, $this->settle()['amount']);
        $detail = DoctorFeeSettlementDetail::sole();
        $this->assertSame($entry->id, $detail->entitlement_journal_entry_id);
        $this->assertSame(0, $detail->consultation_gross_snapshot);
        $this->assertArrayNotHasKey('doctor_fee_percent', $detail->getAttributes());
    }

    public function test_repeats_and_late_accrual_create_independent_events_without_changing_first_membership(): void
    {
        foreach (range(1, 3) as $i) {
            $this->entitlement(120000);
        }
        $first = $this->settle();
        $before = DoctorFeeSettlement::with('details', 'journalEntries')->findOrFail($first['settlement_id'])->toJson();
        $repeat = $this->settle('bank');
        $this->assertTrue($repeat['already_exists']);
        $this->assertSame(0, $repeat['amount']);
        $this->assertDatabaseCount('doctor_fee_settlements', 1);
        [$late] = $this->entitlement(120000);
        $this->report()->assertSee('data-can-pay="true"', false);
        $second = $this->settle('bank');
        $this->assertNotSame($first['ref_id'], $second['ref_id']);
        $this->assertSame(120000, $second['amount']);
        $this->assertSame([$late->id], DoctorFeeSettlementDetail::where('settlement_id', $second['settlement_id'])->pluck('entitlement_journal_entry_id')->all());
        $this->assertSame($before, DoctorFeeSettlement::with('details', 'journalEntries')->findOrFail($first['settlement_id'])->toJson());
        $card = $this->report()->viewData('reconciliations')['DOC-1'];
        $this->assertSame(480000, $card['honor_timbul']);
        $this->assertSame(480000, $card['honor_dibayar']);
        $this->assertSame(0, $card['sisa_honor']);
        $this->report()->assertSee('data-can-pay="false"', false);
        $this->assertSame(0, app(DoctorFeeSettlementService::class)->currentPayableForPeriod('DOC-1', 2026, 10));
    }

    public function test_each_credit_journal_is_a_member_even_when_several_share_one_payment(): void
    {
        [$first, $payment] = $this->entitlement(120000);
        $second = JurnalEntry::create(['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment',
            'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 1000]);
        $this->assertSame(121000, $this->settle()['amount']);
        $this->assertSame([$first->id, $second->id], DoctorFeeSettlementDetail::pluck('entitlement_journal_entry_id')->all());
        $this->assertSame(1, $this->report()->viewData('reconciliations')['DOC-1']['event_count']);
    }

    public function test_actual_configured_account_is_frozen_and_missing_patient_is_safe(): void
    {
        [$entry, $payment, $trx] = $this->entitlement(120000);
        $trx->update(['id_pasien' => null]);
        Coa::create(['kode_akun' => '119', 'nama_akun' => 'Kas Cabang']);
        Setting::set('coa_kas_code', '119');
        $result = $this->settle();
        Setting::set('coa_kas_code', '111');
        $settlement = DoctorFeeSettlement::findOrFail($result['settlement_id']);
        $this->assertSame('119', $settlement->payment_account_code);
        $this->assertSame('Kas Cabang', $settlement->payment_account_name_snapshot);
        $this->assertNull($settlement->details()->sole()->patient_id);
        $this->assertNull($settlement->details()->sole()->patient_name_snapshot);
        $this->assertSame('119', $settlement->journalEntries()->where('posisi_dr_cr', 'K')->sole()->kode_akun);
    }

    public function test_report_combines_legacy_and_new_events_without_double_counting(): void
    {
        $this->entitlement(120000);
        $this->settle();
        $other = $this->doctor('DOC-OTHER', 'Other doctor');
        $this->entitlement(70000, $other);
        $this->legacySettlement(30000, 'DOC-OTHER');
        $cards = $this->report()->viewData('reconciliations');
        $this->assertSame(120000, $cards['DOC-1']['honor_dibayar']);
        $this->assertSame(0, $cards['DOC-1']['sisa_honor']);
        $this->assertSame(30000, $cards['DOC-OTHER']['honor_dibayar']);
        $this->assertSame(40000, $cards['DOC-OTHER']['sisa_honor']);
        $this->assertDatabaseCount('doctor_fee_settlements', 1);
        $this->assertDatabaseCount('doctor_fee_settlement_details', 1);
    }

    public function test_legacy_totals_are_preserved_and_ambiguous_period_is_blocked_without_fake_membership(): void
    {
        $this->entitlement(120000);
        $this->legacySettlement(60000);
        $before = DB::table('jurnal_entries')->get()->toJson();
        $card = $this->report()->assertSee('data-can-pay="false"', false)->assertSee('Pembayaran otomatis diblokir')->viewData('reconciliations')['DOC-1'];
        $this->assertSame(120000, $card['honor_timbul']);
        $this->assertSame(60000, $card['honor_dibayar']);
        $this->assertSame(60000, $card['sisa_honor']);
        try {
            $this->settle();
            $this->fail('Legacy membership cannot be guessed.');
        } catch (RuntimeException $exception) {
            $this->assertSame(DoctorFeeSettlementService::LEGACY_BLOCK_REASON, $exception->getMessage());
        }
        $this->assertDatabaseCount('doctor_fee_settlements', 0);
        $this->assertDatabaseCount('doctor_fee_settlement_details', 0);
        $this->assertSame($before, DB::table('jurnal_entries')->get()->toJson());
    }

    public function test_legacy_block_matches_report_even_when_assignment_contains_additional_metadata(): void
    {
        $this->entitlement(120000);
        $this->legacySettlement(60000);
        DB::table('jurnal_entries')->where('ref_type', 'doctor_fee_settlement')
            ->update(['assignment' => 'doctor_id:DOC-1|extra:legacy|period:2026-10']);
        $card = $this->report()->viewData('reconciliations')['DOC-1'];
        $this->assertSame(60000, $card['honor_dibayar']);
        $this->assertNotNull($card['settlement_block_reason']);
        $this->expectExceptionMessage(DoctorFeeSettlementService::LEGACY_BLOCK_REASON);
        $this->settle();
    }

    public function test_new_paid_totals_use_structural_link_not_free_text_assignment(): void
    {
        $this->entitlement(120000);
        $result = $this->settle();
        // Simulate privileged metadata damage, outside ordinary immutable model writes.
        DB::table('jurnal_entries')->where('doctor_fee_settlement_id', $result['settlement_id'])->update(['assignment' => 'unrelated text']);
        $this->assertSame(0, app(DoctorFeeSettlementService::class)->currentPayableForPeriod('DOC-1', 2026, 10));
        $this->assertSame(120000, $this->report()->viewData('reconciliations')['DOC-1']['honor_dibayar']);
    }

    public function test_snapshots_survive_master_changes_and_percentage_change(): void
    {
        [$entry, $payment, $trx, $patient] = $this->entitlement(120000);
        $result = $this->settle('cash', str_repeat('n', 255));
        $settlement = DoctorFeeSettlement::with('details')->findOrFail($result['settlement_id']);
        $before = $settlement->toJson();
        $this->doctor->user->update(['name' => 'Doctor renamed']);
        $patient->update(['nama_pasien' => 'Renamed patient', 'no_rm' => 'RM-RENAMED']);
        $trx->update(['no_transaksi' => 'RENAMED-TRX']);
        Coa::findOrFail('111')->update(['nama_akun' => 'Renamed cash']);
        Setting::set('doctor_fee_percent', 1);
        Setting::set('apotek_name', 'Renamed facility');
        $this->travel(2)->days();
        $this->assertSame($before, $settlement->fresh('details')->toJson());
        $this->assertSame(str_repeat('n', 255), $settlement->note);
        $this->assertLessThanOrEqual(255, mb_strlen($settlement->journalEntries()->first()->keterangan));
    }

    public function test_immutable_models_prevent_edit_delete_append_and_entitlement_journal_mutation(): void
    {
        [$entitlement] = $this->entitlement(120000);
        $result = $this->settle();
        $settlement = DoctorFeeSettlement::findOrFail($result['settlement_id']);
        $detail = $settlement->details()->sole();
        $journal = $settlement->journalEntries()->first();
        $actions = [
            fn () => $settlement->update(['note' => 'changed']), fn () => $settlement->delete(),
            fn () => $detail->update(['entitlement_amount' => 1]), fn () => $detail->delete(),
            fn () => $entitlement->update(['nominal' => 1]), fn () => $entitlement->delete(),
            fn () => $journal->update(['nominal' => 1]), fn () => $journal->delete(),
            fn () => $settlement->details()->create($detail->getAttributes()),
        ];
        foreach ($actions as $action) {
            try {
                $action();
                $this->fail('Immutable settlement data accepted a change.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('settlement', $exception->errors());
            }
        }
        $this->assertSame(120000, $entitlement->fresh()->nominal);
    }

    public function test_database_unique_membership_prevents_same_entitlement_in_another_header(): void
    {
        $this->entitlement(120000);
        $result = $this->settle();
        $settlement = DoctorFeeSettlement::findOrFail($result['settlement_id']);
        $copy = $settlement->replicate();
        $copy->settlement_reference = 'SECOND-HEADER';
        $copy->save();
        $detail = $settlement->details()->sole()->getAttributes();
        unset($detail['id']);
        $detail['settlement_id'] = $copy->id;
        $this->expectException(QueryException::class);
        DB::table('doctor_fee_settlement_details')->insert($detail);
    }

    #[DataProvider('historicalTables')]
    public function test_restrict_foreign_keys_protect_provenance(string $table, string $key): void
    {
        $this->entitlement(120000);
        $this->settle();
        $detail = DoctorFeeSettlementDetail::sole();
        $id = match ($table) {
            'jurnal_entries' => $detail->entitlement_journal_entry_id,
            'doctor_fee_settlements' => $detail->settlement_id,
            'dokters' => 'DOC-1', 'users' => $this->admin->id,
            default => $detail->{$key},
        };
        $this->expectException(QueryException::class);
        DB::table($table)->where(match ($table) {
            'pembayarans' => 'id_pembayaran', 'transaksi_penjualans' => 'id_transaksi', 'pasiens' => 'id_pasien',
            'dokters' => 'id_dokter', default => 'id',
        }, $id)->delete();
    }

    public static function historicalTables(): array
    {
        return [['jurnal_entries', 'id'], ['doctor_fee_settlements', 'id'], ['pembayarans', 'payment_id'],
            ['transaksi_penjualans', 'transaction_id'], ['pasiens', 'patient_id'], ['dokters', 'doctor_id'], ['users', 'created_by']];
    }

    public function test_journal_insert_failure_rolls_back_header_details_and_journal_pair(): void
    {
        $this->entitlement(120000);
        $before = DB::table('jurnal_entries')->get()->toJson();
        DB::listen(function ($event) {
            if (str_starts_with(strtolower($event->sql), 'insert into') && str_contains($event->sql, 'jurnal_entries')
                && str_contains($event->sql, 'doctor_fee_settlement_id')) {
                throw new RuntimeException('Injected journal failure');
            }
        });
        try {
            $this->settle();
            $this->fail('Expected insert failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected journal failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('doctor_fee_settlements', 0);
        $this->assertDatabaseCount('doctor_fee_settlement_details', 0);
        $this->assertSame($before, DB::table('jurnal_entries')->get()->toJson());
    }

    public function test_second_detail_failure_rolls_back_all_prior_writes(): void
    {
        $this->entitlement(120000);
        $this->entitlement(120000);
        $count = 0;
        DoctorFeeSettlementDetail::creating(function () use (&$count) {
            if (++$count === 2) {
                throw new RuntimeException('Injected detail failure');
            }
        });
        try {
            $this->settle();
            $this->fail('Expected detail failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected detail failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('doctor_fee_settlements', 0);
        $this->assertDatabaseCount('doctor_fee_settlement_details', 0);
        $this->assertDatabaseMissing('jurnal_entries', ['ref_type' => 'doctor_fee_settlement']);
    }

    public function test_no_eligible_rows_rejects_without_any_writes(): void
    {
        $this->expectException(RuntimeException::class);
        $this->settle();
    }

    public function test_controller_records_paying_admin_and_repeat_has_clean_message(): void
    {
        $this->entitlement(120000);
        $payload = ['doctor_id' => 'DOC-1', 'year' => 2026, 'month' => 10, 'source' => 'cash', 'catatan' => 'From UI'];
        $this->actingAs($this->admin)->post(route('admin.laporan.jasa-dokter.cairkan'), $payload)->assertRedirect()->assertSessionHas('success');
        $this->assertSame($this->admin->id, DoctorFeeSettlement::sole()->created_by);
        $this->assertSame('From UI', DoctorFeeSettlement::sole()->note);
        $this->post(route('admin.laporan.jasa-dokter.cairkan'), $payload)->assertRedirect();
        $this->assertDatabaseCount('doctor_fee_settlements', 1);
    }

    public function test_mariadb_migration_compiles_with_restrict_links_and_unique_membership(): void
    {
        $connection = new class(fn () => throw new RuntimeException('Live connection forbidden'), 'compilation_only', '', ['driver' => 'mysql']) extends \Illuminate\Database\MySqlConnection
        {
            public function isMaria()
            {
                return true;
            }

            public function getServerVersion(): string
            {
                return '10.4.28';
            }
        };
        $original = Schema::getFacadeRoot();
        Schema::swap($connection->getSchemaBuilder());
        try {
            $queries = $connection->pretend(function () {
                $migration = require database_path('migrations/2026_10_18_000000_create_doctor_fee_settlements.php');
                $migration->up();
                $migration->down();
            });
        } finally {
            Schema::swap($original);
        }
        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertStringContainsString('doctor_fee_entitlement_unique', $sql);
        $this->assertStringContainsString('on delete restrict', $sql);
        $this->assertStringContainsString('doctor_fee_settlement_id', $sql);
    }

    private function settle(string $source = 'cash', ?string $note = null): array
    {
        return app(DoctorFeeSettlementService::class)->settle('DOC-1', 2026, 10, $source, $note, $this->admin);
    }

    private function report()
    {
        return $this->actingAs($this->admin)->get(route('admin.laporan.jasa-dokter', ['year' => 2026, 'month' => 10]))->assertOk();
    }

    private function doctor(string $id, string $name): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['name' => $name, 'role' => 'dokter'])->id]);
    }

    private function entitlement(int $amount, ?Dokter $doctor = null, string $date = '2026-10-02'): array
    {
        $n = ++$this->sequence;
        $patient = Pasien::create(['id_pasien' => 'PAT-'.$n, 'nama_pasien' => 'Patient '.$n, 'no_rm' => 'RM-'.$n, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-'.$n, 'no_transaksi' => 'NO-'.$n, 'id_pasien' => $patient->id_pasien,
            'id_dokter' => ($doctor ?? $this->doctor)->id_dokter, 'tgl_transaksi' => '2026-01-01']);
        $payment = Pembayaran::create(['id_pembayaran' => 'PAY-'.$n, 'id_transaksi' => $trx->id_transaksi, 'status_pembayaran' => 'paid_by_customer', 'tgl_pembayaran' => $date]);
        foreach (['JSA001', 'JSA002'] as $item) {
            DB::table('items')->insertOrIgnore(['id_item' => $item, 'nama_item' => $item, 'kode_akun_pendapatan' => '412']);
        }
        DB::table('detail_transaksis')->insert(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'JSA001', 'qty' => 1, 'harga_satuan' => 200000, 'subtotal' => 200000, 'kode_akun_pendapatan' => '412']);
        $entry = JurnalEntry::create(['tgl_jurnal' => $date, 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => $amount]);

        return [$entry, $payment, $trx, $patient];
    }

    private function legacySettlement(int $amount, string $doctorId = 'DOC-1'): void
    {
        foreach (['212' => 'D', '111' => 'K'] as $code => $side) {
            JurnalEntry::create([
                'tgl_jurnal' => '2026-11-01', 'ref_type' => 'doctor_fee_settlement', 'ref_id' => 'PAYFEE-LEGACY',
                'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'assignment' => 'doctor_id:'.$doctorId.'|period:2026-10',
            ]);
        }
    }
}
