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
use App\Services\DoctorHonorSettlementPrintPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorHonorSettlementPrintTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Dokter $doctor;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas Asli', '112' => 'Bank Asli', '212' => 'Utang Jasa Dokter', '412' => 'Pendapatan Jasa Konsultasi'] as $code => $name) {
            Coa::updateOrCreate(['kode_akun' => $code], ['nama_akun' => $name]);
        }
        $this->admin = User::factory()->create(['name' => 'Pembayar Asli', 'role' => 'admin', 'status' => 'active']);
        $this->doctor = Dokter::create(['id_dokter' => 'DOC-PRINT', 'user_id' => User::factory()->create(['name' => 'Dokter Asli', 'role' => 'dokter'])->id]);
        Setting::set('apotek_name', 'Apotek Asli');
        Setting::set('apotek_address', 'Alamat Asli');
        Setting::set('apotek_phone', '021-ASLI');
        Setting::set('apotek_sia', 'SIA-ASLI');
        $this->travelTo(\Carbon\Carbon::parse('2026-10-18 10:30:00'));
    }

    #[DataProvider('sources')]
    public function test_admin_streams_real_a4_pdf_for_exact_cash_or_bank_event(string $source, string $label): void
    {
        $this->entitlement();
        $settlement = $this->settle($source);
        $response = $this->actingAs($this->admin)->get($this->url($settlement))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('bukti-honor-'.$settlement->settlement_reference.'.pdf', $response->headers->get('content-disposition'));
        $html = $this->html($settlement);
        $this->assertStringContainsString('Sumber Pembayaran: '.$label, $html);
        $this->assertStringContainsString($settlement->payment_account_code.' — '.$label.' Asli', $html);
        preg_match('~/MediaBox \[([^\]]+)\]~', $response->getContent(), $pageSize);
        $this->assertSame('0.000 0.000 595.280 841.890', $pageSize[1]);
    }

    public static function sources(): array
    {
        return [['cash', 'Kas'], ['bank', 'Bank']];
    }

    #[DataProvider('nonAdminRoles')]
    public function test_other_roles_cannot_print(string $role): void
    {
        $this->entitlement();
        $settlement = $this->settle();
        $this->actingAs(User::factory()->create(['role' => $role]))->get($this->url($settlement))->assertForbidden();
    }

    public static function nonAdminRoles(): array
    {
        return [['kasir'], ['dokter'], ['apoteker']];
    }

    public function test_unverified_admin_can_print_while_guest_and_missing_event_are_rejected(): void
    {
        $this->entitlement();
        $settlement = $this->settle();
        $this->get($this->url($settlement))->assertRedirect(route('login'));
        $this->admin->forceFill(['email_verified_at' => null])->save();
        $response = $this->actingAs($this->admin)->get($this->url($settlement))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->get(route('admin.laporan.jasa-dokter.settlement.cetak', 999999))->assertNotFound();
    }

    public function test_detail_content_and_summaries_render_from_persisted_details_only(): void
    {
        $this->entitlement();
        $this->entitlement(80000);
        $settlement = $this->settle();
        $document = app(DoctorHonorSettlementPrintPresenter::class)->present($settlement);
        $this->assertSame(2, $document['eventCount']);
        $this->assertSame(400000, $document['consultationGross']);
        $this->assertSame(200000, $document['honorTotal']);
        $html = $this->html($settlement);
        foreach (['BUKTI PEMBAYARAN HONOR DOKTER', $settlement->settlement_reference, 'Oktober 2026',
            '18/10/2026 10:30', '02/10/2026', 'NO-1', 'NO-2', 'Pasien 1', 'RM-1',
            'Rp 200.000', 'Rp 120.000', 'Rp 80.000', 'Rp 400.000', 'Jumlah transaksi honor: 2',
            'Catatan: Catatan pembayaran', 'Penerima / Dokter', 'Pembayar / Pihak Apotek', 'Pembayar Asli',
            'Apotek Asli', 'Alamat Asli', '021-ASLI', 'SIA-ASLI'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['Sisa Utang', 'Honor Timbul', 'doctor_fee_percent', 'Persentase', 'ditandatangani secara elektronik'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    public function test_late_accrual_and_second_settlement_never_change_first_print_data(): void
    {
        $this->entitlement();
        $first = $this->settle();
        $before = $this->html($first);
        $this->entitlement(70000);
        $this->assertSame($before, $this->html($first));
        $second = $this->settle('bank');
        $this->assertSame($before, $this->html($first));
        $this->assertStringNotContainsString('NO-2', $before);
        $this->assertStringContainsString('NO-2', $this->html($second));
        $this->assertStringNotContainsString('NO-1', $this->html($second));
        $this->assertSame(1, $first->details()->count());
        $response = $this->report()->assertSee($first->settlement_reference)->assertSee($second->settlement_reference)
            ->assertSee($this->url($first), false)->assertSee($this->url($second), false)->assertSee('data-can-pay="false"', false);
        $card = $response->viewData('reconciliations')['DOC-PRINT'];
        $this->assertSame(190000, $card['honor_dibayar']);
        $this->assertCount(2, $card['settlements']);
    }

    public function test_all_identity_and_payment_snapshots_survive_live_master_changes_without_live_queries_or_writes(): void
    {
        [$entry, $payment, $trx, $patient] = $this->entitlement();
        $settlement = $this->settle();
        $before = $this->html($settlement);
        $this->doctor->user->update(['name' => 'RENAMED DOCTOR']);
        $patient->update(['nama_pasien' => 'RENAMED PATIENT', 'no_rm' => 'RENAMED-RM']);
        $trx->update(['no_transaksi' => 'RENAMED-TRX']);
        $this->admin->update(['name' => 'RENAMED PAYER']);
        Coa::whereKey('111')->update(['nama_akun' => 'RENAMED ACCOUNT']);
        foreach (['apotek_name', 'apotek_address', 'apotek_phone', 'apotek_sia', 'doctor_fee_percent', 'coa_kas_code'] as $key) {
            Setting::set($key, 'RENAMED SETTING');
        }
        $this->travel(3)->days();
        $queries = [];
        DB::listen(function ($event) use (&$queries) {
            $queries[] = $event->sql;
        });
        $this->assertSame($before, $this->html($settlement));
        $this->assertCount(2, $queries); // only details and structurally linked journals
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^select /i', $sql);
            $this->assertDoesNotMatchRegularExpression('/\b(users|dokters|pasiens|settings|coas|transaksi_penjualans|detail_transaksis)\b/i', $sql);
        }
    }

    public function test_optional_note_facility_and_payer_missing_are_omitted_or_neutral_and_legacy_patient_is_safe(): void
    {
        [$entry, $payment, $trx] = $this->entitlement();
        $trx->update(['id_pasien' => null]);
        foreach (['apotek_address', 'apotek_phone', 'apotek_sia'] as $key) {
            Setting::set($key, '');
        }
        $result = app(DoctorFeeSettlementService::class)->settle('DOC-PRINT', 2026, 10, 'cash');
        $html = $this->html(DoctorFeeSettlement::findOrFail($result['settlement_id']));
        foreach (['Catatan:', 'Telp:', 'SIA:', 'Pembayar Asli'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
        $this->assertStringContainsString('Pihak Apotek', $html);
        $this->assertStringContainsString('No. RM: -', $html);
    }

    public function test_multiple_entitlements_for_one_payment_render_once_each_with_transparent_gross_note(): void
    {
        [$entry, $payment] = $this->entitlement();
        JurnalEntry::create(['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran,
            'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => 1000]);
        $settlement = $this->settle();
        $document = app(DoctorHonorSettlementPrintPresenter::class)->present($settlement);
        $this->assertSame(2, $document['eventCount']);
        $this->assertSame(121000, $document['honorTotal']);
        $this->assertSame(400000, $document['consultationGross']);
        $html = $this->html($settlement);
        $this->assertSame(2, substr_count($html, 'NO-1'));
        $this->assertStringContainsString('nilai bruto konsultasi berulang', $html);
    }

    #[DataProvider('corruptions')]
    public function test_inconsistent_persisted_event_fails_safely_without_render_or_repair(string $corruption): void
    {
        $this->entitlement();
        $settlement = $this->settle();
        $header = DB::table('doctor_fee_settlements')->where('id', $settlement->id);
        $details = DB::table('doctor_fee_settlement_details')->where('settlement_id', $settlement->id);
        $journals = DB::table('jurnal_entries')->where('doctor_fee_settlement_id', $settlement->id);
        match ($corruption) {
            'no-details' => $details->delete(),
            'detail-total' => $details->update(['entitlement_amount' => 1]),
            'nonpositive-detail' => $details->update(['entitlement_amount' => 0]),
            'no-journal' => $journals->delete(),
            'missing-side' => $journals->where('posisi_dr_cr', 'K')->delete(),
            'wrong-debit-account' => $journals->where('posisi_dr_cr', 'D')->update(['kode_akun' => '412']),
            'wrong-credit-account' => $journals->where('posisi_dr_cr', 'K')->update(['kode_akun' => '112']),
            'wrong-journal-total' => $journals->update(['nominal' => 1]),
            'wrong-ref' => $journals->update(['ref_id' => 'OTHER']),
            'wrong-type' => $journals->update(['ref_type' => 'payment']),
            'invalid-paid-at' => $header->update(['paid_at' => 'invalid-date']),
            'invalid-recognition-date' => $details->update(['recognition_date' => '2026-02-30']),
            'invalid-journal-date' => $journals->update(['tgl_jurnal' => 'invalid-date']),
            'wrong-date' => $journals->update(['tgl_jurnal' => '2026-10-19']),
            'broken-link' => $journals->update(['doctor_fee_settlement_id' => null]),
            'zero-total' => $header->update(['total_amount' => 0]),
            'missing-account-snapshot' => $header->update(['payment_account_name_snapshot' => ' ']),
            'missing-doctor-snapshot' => $header->update(['doctor_name_snapshot' => ' ']),
            'missing-facility-snapshot' => $header->update(['facility_name_snapshot' => ' ']),
        };
        $before = [$header->get()->toJson(), $details->get()->toJson(), DB::table('jurnal_entries')->get()->toJson()];
        $pdf = \Mockery::mock();
        $pdf->shouldNotReceive('loadView');
        $this->app->instance('dompdf.wrapper', $pdf);
        $this->actingAs($this->admin)->get($this->url($settlement))->assertStatus(422)
            ->assertSee('data settlement atau jurnal pembayarannya tidak lengkap atau tidak sesuai');
        $this->assertSame($before, [$header->get()->toJson(), $details->get()->toJson(), DB::table('jurnal_entries')->get()->toJson()]);
    }

    public static function corruptions(): array
    {
        return array_map(fn ($value) => [$value], ['no-details', 'detail-total', 'nonpositive-detail', 'no-journal',
            'missing-side', 'wrong-debit-account', 'wrong-credit-account', 'wrong-journal-total', 'wrong-ref', 'wrong-type',
            'invalid-paid-at', 'invalid-recognition-date', 'invalid-journal-date', 'wrong-date', 'broken-link', 'zero-total', 'missing-account-snapshot', 'missing-doctor-snapshot', 'missing-facility-snapshot']);
    }

    public function test_legacy_remains_in_report_without_fake_membership_or_itemized_print_action_and_monthly_pdf_still_works(): void
    {
        $this->entitlement();
        foreach (['212' => 'D', '111' => 'K'] as $code => $side) {
            JurnalEntry::create(['tgl_jurnal' => '2026-10-18', 'ref_type' => 'doctor_fee_settlement', 'ref_id' => 'PAYFEE-LEGACY',
                'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => 60000,
                'assignment' => 'doctor_id:DOC-PRINT|period:2026-10']);
        }
        $response = $this->report()->assertSee('tidak memiliki bukti rincian per transaksi')->assertDontSee('Cetak Bukti Honor');
        $this->assertSame(60000, $response->viewData('reconciliations')['DOC-PRINT']['honor_dibayar']);
        $this->assertDatabaseCount('doctor_fee_settlements', 0);
        $this->assertDatabaseCount('doctor_fee_settlement_details', 0);
        $this->get(route('admin.laporan.jasa-dokter.cetak', ['year' => 2026, 'month' => 10]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_long_escaped_content_wraps_and_real_multi_page_pdf_renders(): void
    {
        foreach (range(1, 40) as $i) {
            $this->entitlement();
        }
        $note = str_repeat('Catatan panjang <script>alert(1)</script> & ', 5);
        $settlement = $this->settle('cash', $note);
        $html = $this->html($settlement);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('table-header-group', $html);
        $response = $this->actingAs($this->admin)->get($this->url($settlement))->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        preg_match_all('~/Type /Page\b~', $response->getContent(), $matches);
        $this->assertGreaterThan(1, count($matches[0]));
    }

    private function html(DoctorFeeSettlement $settlement): string
    {
        return view('admin.laporan.doctor-honor-settlement-pdf', app(DoctorHonorSettlementPrintPresenter::class)->present($settlement))->render();
    }

    private function url(DoctorFeeSettlement $settlement): string
    {
        return route('admin.laporan.jasa-dokter.settlement.cetak', $settlement);
    }

    private function report()
    {
        return $this->actingAs($this->admin)->get(route('admin.laporan.jasa-dokter', ['year' => 2026, 'month' => 10]))->assertOk();
    }

    private function settle(string $source = 'cash', ?string $note = 'Catatan pembayaran'): DoctorFeeSettlement
    {
        $result = app(DoctorFeeSettlementService::class)->settle('DOC-PRINT', 2026, 10, $source, $note, $this->admin);

        return DoctorFeeSettlement::findOrFail($result['settlement_id']);
    }

    private function entitlement(int $amount = 120000): array
    {
        $n = ++$this->sequence;
        $patient = Pasien::create(['id_pasien' => 'PAT-'.$n, 'nama_pasien' => 'Pasien '.$n, 'no_rm' => 'RM-'.$n, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-'.$n, 'no_transaksi' => 'NO-'.$n, 'id_pasien' => $patient->id_pasien,
            'id_dokter' => $this->doctor->id_dokter, 'tgl_transaksi' => '2026-01-01']);
        $payment = Pembayaran::create(['id_pembayaran' => 'PAY-'.$n, 'id_transaksi' => $trx->id_transaksi, 'status_pembayaran' => 'paid_by_customer', 'tgl_pembayaran' => '2026-10-02']);
        DB::table('items')->insertOrIgnore(['id_item' => 'JSA001', 'nama_item' => 'Konsultasi', 'kode_akun_pendapatan' => '412']);
        DB::table('detail_transaksis')->insert(['id_transaksi' => $trx->id_transaksi, 'id_item' => 'JSA001', 'qty' => 1, 'harga_satuan' => 200000, 'subtotal' => 200000, 'kode_akun_pendapatan' => '412']);
        $entry = JurnalEntry::create(['tgl_jurnal' => '2026-10-02', 'ref_type' => 'payment', 'ref_id' => $payment->id_pembayaran, 'kode_akun' => '212', 'posisi_dr_cr' => 'K', 'nominal' => $amount]);

        return [$entry, $payment, $trx, $patient];
    }
}
