<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DoctorFeeSettlement;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\DoctorFeeSettlementService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorHonorDetailStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Dokter $doctor;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-11-04 10:30:00', 'Asia/Jakarta'));
        foreach (['111' => 'Kas', '112' => 'Bank', '212' => 'Utang Jasa Dokter', '412' => 'Pendapatan Jasa Konsultasi'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => $code], ['nama_akun' => $name]);
        }
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
        $user = User::factory()->create(['name' => 'Dokter Rincian', 'role' => 'dokter', 'status' => 'active']);
        $this->doctor = Dokter::create(['id_dokter' => 'DOC-HONOR', 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    public function test_individual_membership_separates_paid_and_outstanding_even_when_both_patients_have_paid(): void
    {
        [$paid] = $this->entitlement(120000);
        $this->settle();
        [$unpaid] = $this->entitlement(108000);
        $before = $this->state();
        $response = $this->report();
        $card = $response->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame(['paid', 'outstanding'], $card['rows']->pluck('honor_status')->all());
        $this->assertSame('2026-11-04 10:30:00', $card['rows']->first()->honor_paid_at);
        $this->assertNull($card['rows']->last()->honor_paid_at);
        $this->assertSame(228000, $card['honor_timbul']);
        $this->assertSame(120000, $card['honor_lunas']);
        $this->assertSame(108000, $card['honor_belum_lunas']);
        $this->assertTrue($card['status_totals_reconcile']);
        $this->assertSame($card['honor_dibayar'], $card['honor_lunas']);
        $this->assertSame($card['sisa_honor'], $card['honor_belum_lunas']);
        $summary = $response->viewData('transactions')->getCollection()->sole();
        $this->assertSame($summary->honor_timbul, $card['honor_lunas'] + $card['honor_belum_lunas']);
        $this->assertSame(108000, $summary->sisa_honor);
        $response->assertSee('Status Honor')->assertSee('Lunas')->assertSee('Belum Lunas')->assertSee('04/11/2026')
            ->assertSee('Total Honor Dokter')->assertSee('Honor Lunas')->assertSee('Honor Belum Lunas');
        $this->assertSame($before, $this->state());
        $this->assertNotSame($paid->id, $unpaid->id);
    }

    public function test_october_filter_shows_current_status_of_a_settlement_paid_in_november(): void
    {
        $this->entitlement(120000, '2026-10-31');
        $settlement = $this->settle();
        $card = $this->report()->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame('2026-10-31', $card['rows']->sole()->recognition_date);
        $this->assertSame('paid', $card['rows']->sole()->honor_status);
        $this->assertSame($settlement->getRawOriginal('paid_at'), $card['rows']->sole()->honor_paid_at);
        $this->assertSame(120000, $card['honor_lunas']);
        $this->assertTrue($card['status_totals_reconcile']);
        $this->report(['month' => 11])->assertViewHas('reconciliations', fn ($cards) => $cards->isEmpty());
    }

    public function test_multiple_settlements_and_repeated_report_reads_do_not_duplicate_membership_or_totals(): void
    {
        $this->entitlement(120000);
        $first = $this->settle();
        $this->entitlement(60000);
        $this->travelTo(CarbonImmutable::parse('2026-11-06 09:00:00', 'Asia/Jakarta'));
        $second = $this->settle('bank');
        $repeat = app(DoctorFeeSettlementService::class)->settle('DOC-HONOR', 2026, 10, 'cash', null, $this->admin);
        $this->assertTrue($repeat['already_exists']);
        $this->entitlement(30000);
        $before = $this->state();
        foreach (range(1, 2) as $_) {
            $card = $this->report()->viewData('reconciliations')['DOC-HONOR'];
            $this->assertSame(['paid', 'paid', 'outstanding'], $card['rows']->pluck('honor_status')->all());
            $this->assertSame(210000, $card['honor_timbul']);
            $this->assertSame(180000, $card['honor_lunas']);
            $this->assertSame(30000, $card['honor_belum_lunas']);
            $this->assertSame(3, $card['event_count']);
            $this->assertTrue($card['status_totals_reconcile']);
        }
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, DB::table('doctor_fee_settlements')->count());
        $this->assertSame(2, DB::table('doctor_fee_settlement_details')->count());
        $this->assertSame($before, $this->state());
    }

    public function test_multiple_journal_obligations_for_one_payment_are_grouped_once_and_fully_paid_date_is_last_settlement(): void
    {
        [$entry, $payment] = $this->entitlement(120000);
        $this->settle();
        JurnalEntry::create(['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran,
            'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 30000]);
        $card = $this->report()->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame('review', $card['rows']->sole()->honor_status);
        $this->assertNull($card['rows']->sole()->honor_paid_at);
        $this->assertSame(120000, $card['honor_lunas']);
        $this->assertSame(30000, $card['honor_belum_lunas']);
        $this->assertSame(1, $card['status_review_count']);
        $this->assertTrue($card['status_totals_reconcile']);
        $this->report()->assertSee('Bukti pelunasan hanya mencakup sebagian jurnal honor transaksi ini.')->assertDontSee('>Sebagian<', false);
        $this->travelTo(CarbonImmutable::parse('2026-11-12 12:00:00', 'Asia/Jakarta'));
        $second = $this->settle();
        $card = $this->report()->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame(1, $card['event_count']);
        $this->assertSame(200000, $card['consultation_gross']);
        $this->assertSame(150000, $card['rows']->sole()->honor);
        $this->assertSame('paid', $card['rows']->sole()->honor_status);
        $this->assertSame($second->getRawOriginal('paid_at'), $card['rows']->sole()->honor_paid_at);
        $this->assertSame(2, DB::table('doctor_fee_settlement_details')->count());
    }

    public static function invalidEvidence(): array
    {
        return array_map(fn ($value) => [$value], ['no-journal', 'missing-credit', 'voided-journal', 'cancelled-journal',
            'wrong-ref', 'wrong-amount', 'wrong-account', 'wrong-detail-amount', 'wrong-recognition', 'invalid-paid-at',
            'wrong-payment', 'wrong-transaction', 'wrong-doctor', 'wrong-period']);
    }

    #[DataProvider('invalidEvidence')]
    public function test_incomplete_invalid_or_retired_settlement_evidence_is_never_presented_as_paid(string $corruption): void
    {
        $this->entitlement(120000);
        $settlement = $this->settle();
        $journals = DB::table('jurnal_entries')->where('doctor_fee_settlement_id', $settlement->id);
        $details = DB::table('doctor_fee_settlement_details')->where('settlement_id', $settlement->id);
        $header = DB::table('doctor_fee_settlements')->where('id', $settlement->id);
        if (in_array($corruption, ['wrong-payment', 'wrong-transaction'], true)) {
            [, $otherPayment, $otherTransaction] = $this->entitlement(50000);
        }
        if ($corruption === 'wrong-doctor') {
            $otherUser = User::factory()->create(['role' => 'dokter', 'status' => 'active']);
            Dokter::create(['id_dokter' => 'OTHER-DOCTOR', 'user_id' => $otherUser->id, 'spesialisasi' => 'umum']);
        }
        match ($corruption) {
            'no-journal' => $journals->delete(),
            'missing-credit' => $journals->where('posisi_dr_cr', 'K')->delete(),
            'voided-journal' => $journals->update(['ref_type' => 'doctor_fee_void']),
            'cancelled-journal' => $journals->update(['ref_type' => 'doctor_fee_cancelled']),
            'wrong-ref' => $journals->update(['ref_id' => 'UNRELATED']),
            'wrong-amount' => $journals->update(['nominal' => 1]),
            'wrong-account' => $journals->where('posisi_dr_cr', 'K')->update(['kode_akun' => '212']),
            'wrong-detail-amount' => $details->update(['entitlement_amount' => 1]),
            'wrong-recognition' => $details->update(['recognition_date' => '2026-09-30']),
            'invalid-paid-at' => $header->update(['paid_at' => 'invalid-date']),
            'wrong-payment' => $details->update(['payment_id' => $otherPayment->id_pembayaran]),
            'wrong-transaction' => $details->update(['transaction_id' => $otherTransaction->id_transaksi]),
            'wrong-doctor' => $header->update(['doctor_id' => 'OTHER-DOCTOR']),
            'wrong-period' => $header->update(['period_month' => 9]),
        };
        $before = $this->state();
        $response = $this->report();
        $card = $response->viewData('reconciliations')['DOC-HONOR'];
        $row = $card['rows']->first();
        $this->assertSame('review', $row->honor_status);
        $this->assertNull($row->honor_paid_at);
        $this->assertSame(0, $row->honor_paid);
        $this->assertSame(120000, $row->honor_unverified);
        $this->assertFalse($card['status_totals_reconcile']);
        $response->assertSee('Perlu Rekonsiliasi')->assertSee('Rincian belum dapat direkonsiliasi');
        $this->assertSame($before, $this->state());
    }

    public function test_duplicate_entitlement_membership_is_rejected_by_the_existing_unique_key(): void
    {
        $this->entitlement(120000);
        $this->settle();
        $detail = (array) DB::table('doctor_fee_settlement_details')->first();
        unset($detail['id']);
        try {
            DB::table('doctor_fee_settlement_details')->insert($detail);
            $this->fail('Duplicate membership must be rejected.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('UNIQUE', $exception->getMessage());
        }
        $card = $this->report()->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame(120000, $card['honor_lunas']);
        $this->assertSame(1, $card['event_count']);
        $this->assertTrue($card['status_totals_reconcile']);
    }

    public function test_a_zero_value_invalid_obligation_is_not_hidden_by_matching_aggregate_amounts(): void
    {
        [, $payment] = $this->entitlement(120000);
        $this->settle();
        JurnalEntry::create(['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran,
            'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 0]);
        $card = $this->report()->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame(120000, $card['honor_lunas']);
        $this->assertSame('review', $card['rows']->sole()->honor_status);
        $this->assertSame(1, $card['rows']->sole()->honor_unverified_count);
        $this->assertFalse($card['status_totals_reconcile']);
    }

    public function test_historical_discount_allocations_are_not_recalculated_from_consultation_gross_or_settings(): void
    {
        $this->entitlement(108000);
        $this->settle();
        Setting::set('doctor_fee_percent', 99);
        $card = $this->report()->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame(200000, $card['consultation_gross']);
        $this->assertSame(108000, $card['honor_timbul']);
        $this->assertSame(108000, $card['honor_lunas']);
        $this->assertSame(0, $card['honor_belum_lunas']);
    }

    public function test_details_modal_is_read_only_and_existing_settlement_action_is_separate(): void
    {
        $this->entitlement(120000);
        $html = $this->report()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//*[@id="honor-detail-modal"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="honor-detail-modal"]//form | //*[@id="honor-detail-modal"]//input | //*[@id="honor-detail-modal"]//*[@data-pay-honor]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-open-honor-details]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-open-settlement]')->length);
        $this->assertSame(7, $xpath->query('//table[@data-honor-detail-table]/thead/tr/th')->length);
        $this->assertSame('Status Honor', trim($xpath->query('//table[@data-honor-detail-table]/thead/tr/th[last()]')->item(0)->textContent));
        $this->assertSame(0, $xpath->query('//table[@data-honor-detail-table]/tbody/tr[contains(@class,"bg-")]')->length);
    }

    public static function summaryStates(): array
    {
        return [
            ['unpaid', 'Belum Dibayar', 0, 120000, 'Bayar Honor Bulan Ini'],
            ['partial', 'Belum Lunas', 120000, 60000, 'Bayar Honor Bulan Ini'],
            ['paid', 'Sudah Dibayar', 120000, 0, 'Lihat Rincian'],
        ];
    }

    #[DataProvider('summaryStates')]
    public function test_summary_status_and_single_action_follow_amounts_and_details_remain_accessible(
        string $state, string $status, int $paid, int $outstanding, string $action
    ): void {
        $this->entitlement(120000);
        if ($state !== 'unpaid') {
            $this->settle();
        }
        if ($state === 'partial') {
            $this->entitlement(60000);
        }
        $before = $this->state();
        $response = $this->report();
        $summary = $response->viewData('transactions')->getCollection()->sole();
        $this->assertSame($status, $summary->status_honor);
        $this->assertSame($paid, $summary->honor_dibayar);
        $this->assertSame($outstanding, $summary->sisa_honor);
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $row = '//table[thead/tr/th[normalize-space(.)="Aksi"]]/tbody/tr[1]';
        $this->assertSame($status, trim($xpath->query($row.'/td[5]')->item(0)->textContent));
        $actions = $xpath->query($row.'/td[6]/button');
        $this->assertSame(1, $actions->length);
        $this->assertSame($action, trim($actions->item(0)->textContent));
        $nameLinks = $xpath->query($row.'/td[1]/button[@data-open-honor-details]');
        $this->assertSame($outstanding > 0 ? 1 : 0, $nameLinks->length);
        $detailTrigger = $outstanding > 0 ? $nameLinks->item(0) : $actions->item(0);
        $this->assertSame('button', $detailTrigger->tagName); // Native Enter and Space activation.
        $this->assertSame('button', $detailTrigger->getAttribute('type'));
        $this->assertSame('dialog', $detailTrigger->getAttribute('aria-haspopup'));
        $this->assertSame('honor-detail-modal', $detailTrigger->getAttribute('aria-controls'));
        $this->assertFalse($detailTrigger->hasAttribute('disabled'));
        $this->assertSame(1, $xpath->query('//template[@id="'.$detailTrigger->getAttribute('data-reconciliation-id').'"]')->length);
        if ($outstanding > 0) {
            $this->assertTrue($actions->item(0)->hasAttribute('data-open-settlement'));
            $this->assertFalse($actions->item(0)->hasAttribute('disabled'));
            $this->assertStringContainsString('underline', $detailTrigger->getAttribute('class'));
            $this->assertStringContainsString('focus-visible:outline', $detailTrigger->getAttribute('class'));
        } else {
            $this->assertTrue($actions->item(0)->hasAttribute('data-open-honor-details'));
            $this->assertSame(0, $xpath->query($row.'/td[6]/button[@data-open-settlement]')->length);
        }
        $card = $response->viewData('reconciliations')['DOC-HONOR'];
        $this->assertSame(match ($state) {
            'paid' => ['paid'], 'partial' => ['paid', 'outstanding'], default => ['outstanding'],
        }, $card['rows']->pluck('honor_status')->all());
        $this->assertSame($before, $this->state());
    }

    public function test_legacy_blocked_outstanding_keeps_details_accessible_and_payment_disabled(): void
    {
        $this->entitlement(120000);
        JurnalEntry::create(['tgl_jurnal' => '2026-11-01', 'ref_type' => 'doctor_fee_settlement', 'ref_id' => 'LEGACY',
            'kode_akun' => '212', 'posisi_dr_cr' => 'D', 'nominal' => 30000,
            'assignment' => 'doctor_id:DOC-HONOR|period:2026-10']);
        $before = $this->state();
        $response = $this->report();
        $this->assertSame('Belum Lunas', $response->viewData('transactions')->getCollection()->sole()->status_honor);
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $row = '//table[thead/tr/th[normalize-space(.)="Aksi"]]/tbody/tr[1]';
        $this->assertSame(1, $xpath->query($row.'/td[1]/button[@data-open-honor-details and not(@disabled)]')->length);
        $this->assertSame(1, $xpath->query($row.'/td[6]/button')->length);
        $this->assertSame(1, $xpath->query($row.'/td[6]/button[@data-open-settlement and @disabled and @data-can-pay="false"]')->length);
        $this->assertSame('review', $response->viewData('reconciliations')['DOC-HONOR']['rows']->sole()->honor_status);
        $this->assertSame($before, $this->state());
    }

    public function test_payment_action_settles_only_new_outstanding_obligations_and_repeated_submission_is_safe(): void
    {
        $this->entitlement(120000);
        $first = $this->settle();
        $firstBefore = $first->load('details', 'journalEntries')->toJson();
        [$outstanding] = $this->entitlement(108000);
        $paymentsBefore = DB::table('pembayarans')->get()->toJson();
        $this->report()->assertViewHas('transactions', fn ($rows) => $rows->getCollection()->sole()->status_honor === 'Belum Lunas');
        $payload = ['doctor_id' => 'DOC-HONOR', 'year' => 2026, 'month' => 10, 'source' => 'bank'];
        $this->post(route('admin.laporan.jasa-dokter.cairkan'), $payload)->assertRedirect();
        $second = DoctorFeeSettlement::where('id', '!=', $first->id)->sole();
        $this->assertSame(108000, $second->total_amount);
        $this->assertSame([$outstanding->id], $second->details->pluck('entitlement_journal_entry_id')->all());
        $this->assertSame($firstBefore, $first->fresh()->load('details', 'journalEntries')->toJson());
        $this->assertSame($paymentsBefore, DB::table('pembayarans')->get()->toJson());
        $beforeRepeat = $this->state();
        $this->post(route('admin.laporan.jasa-dokter.cairkan'), $payload)->assertRedirect();
        $this->assertSame($beforeRepeat, $this->state());
        $this->report()->assertViewHas('transactions', fn ($rows) => $rows->getCollection()->sole()->status_honor === 'Sudah Dibayar');
    }

    private function entitlement(int $amount, string $date = '2026-10-02'): array
    {
        $n = ++$this->sequence;
        $patient = Pasien::create(['id_pasien' => 'PAT-'.$n, 'nama_pasien' => 'Pasien '.$n, 'no_rm' => 'RM-'.$n, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-'.$n, 'no_transaksi' => 'NO-'.$n,
            'id_pasien' => $patient->id_pasien, 'id_dokter' => $this->doctor->id_dokter, 'tgl_transaksi' => '2026-01-01', 'status_pembayaran' => 'paid']);
        $payment = Pembayaran::create(['id_pembayaran' => 'PAY-'.$n, 'id_transaksi' => $trx->id_transaksi,
            'status_pembayaran' => 'paid_by_customer', 'metode_pembayaran' => 'cash', 'tgl_pembayaran' => '2026-10-02']);
        DB::table('items')->insertOrIgnore(['id_item' => 'JSA001', 'nama_item' => 'Konsultasi', 'kode_akun_pendapatan' => '412']);
        DB::table('detail_transaksis')->insert(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'JSA001', 'qty' => 1, 'harga_satuan' => 200000, 'subtotal' => 200000, 'kode_akun_pendapatan' => '412']);
        $entry = JurnalEntry::create(['tgl_jurnal' => $date, 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran,
            'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => $amount]);
        // Match MariaDB's DATE column storage; SQLite otherwise retains the model's midnight suffix.
        DB::table('jurnal_entries')->where('id', $entry->id)->update(['tgl_jurnal' => $date]);

        return [$entry->refresh(), $payment, $trx];
    }

    private function settle(string $source = 'cash'): DoctorFeeSettlement
    {
        $result = app(DoctorFeeSettlementService::class)->settle('DOC-HONOR', 2026, 10, $source, null, $this->admin);

        return DoctorFeeSettlement::findOrFail($result['settlement_id']);
    }

    private function report(array $filters = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.laporan.jasa-dokter', $filters + ['year' => 2026, 'month' => 10]))->assertOk();
    }

    private function state(): string
    {
        return json_encode(collect(['doctor_fee_settlements', 'doctor_fee_settlement_details', 'jurnal_entries', 'pembayarans', 'transaksi_penjualans'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->all()])->all(), JSON_THROW_ON_ERROR);
    }
}
