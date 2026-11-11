<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\JurnalEntry;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DoctorHonorReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private User $admin;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas', '112' => 'Bank', '212' => 'Utang Jasa Dokter', '412' => 'Pendapatan Jasa Konsultasi'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => $code], ['nama_akun' => $name, 'tipe' => 'test']);
        }
        $this->doctor = $this->doctor('Dokter Utama', 'DOC-1');
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => now()]);
    }

    public function test_card_uses_payment_entitlements_and_matches_existing_report_totals_without_posting(): void
    {
        $first = $this->event($this->doctor, '2026-10-02', 12345);
        $this->detail($first, 'JSA001', 100000);
        $this->detail($first, 'JSA001', 200000);
        $this->detail($first, 'JSA001', -1000);
        foreach (['JSA002', 'JSA003', 'JSA004', 'OBT001', 'RACIKAN', 'PACKAGING', 'MATERIAL'] as $item) {
            $this->detail($first, $item, 900000);
        }
        $second = $this->event($this->doctor, '2026-10-03', 20000, false);
        $this->detail($second, 'JSA001', 75000);
        $wrongDoctor = $this->event($this->doctor('Dokter Lain', 'DOC-2'), '2026-10-04', 90000);
        $wrongMonth = $this->event($this->doctor, '2026-09-30', 80000);
        $unpaid = $this->event($this->doctor, '2026-10-05', null);
        $this->journal('revenue', $unpaid->id_transaksi, '212', 'K', 77777);
        $this->journal('payment', $first->pembayarans()->sole()->id_pembayaran, '412', 'K', 88888);
        $this->journal('payment', $first->pembayarans()->sole()->id_pembayaran, '212', 'D', 99999);
        $this->settlement($this->doctor, '2026-10', 15000);
        $this->settlement($this->doctor, '2026-09', 40000);
        $before = DB::table('jurnal_entries')->get()->toJson();

        $response = $this->report()->assertOk();
        $card = $response->viewData('reconciliations')[$this->doctor->id_dokter];
        $summary = $response->viewData('transactions')->getCollection()->firstWhere('dokter_id', $this->doctor->id_dokter);
        $this->assertSame(2, $card['event_count']);
        $this->assertSame(375000, $card['consultation_gross']);
        $this->assertSame(32345, $card['honor_timbul']);
        $this->assertSame(15000, $card['honor_dibayar']);
        $this->assertSame(17345, $card['sisa_honor']);
        $this->assertSame($card['honor_timbul'], (int) $card['rows']->sum('honor'));
        foreach (['honor_timbul', 'honor_dibayar', 'sisa_honor'] as $field) {
            $this->assertSame($summary->{$field}, $card[$field]);
        }
        $this->assertSame([$first->id_transaksi, $second->id_transaksi], $card['rows']->pluck('id_transaksi')->all());
        $markup = $this->cardMarkup($response->getContent());
        foreach (['02/10/2026', $first->no_transaksi, 'Pasien '.$first->id_transaksi, 'RM-'.$first->id_transaksi,
            'Nilai Jasa Konsultasi', 'Honor Dokter', 'Jumlah transaksi honor', '300.000', '75.000', '12.345', '20.000'] as $text) {
            $this->assertStringContainsString($text, $markup);
        }
        foreach ([$wrongDoctor->no_transaksi, $wrongMonth->no_transaksi, $unpaid->no_transaksi] as $text) {
            $this->assertStringNotContainsString($text, $markup);
        }
        $this->assertNull($card['rows'][1]->nama_pasien);
        $this->assertStringContainsString('>-</td>', $markup);
        $this->assertSame($before, DB::table('jurnal_entries')->get()->toJson());
    }

    public function test_period_uses_journal_date_not_transaction_or_patient_payment_date(): void
    {
        $included = $this->event($this->doctor, '2026-10-01', 60000);
        $included->update(['tgl_transaksi' => '2026-09-01']);
        $included->pembayarans()->update(['tgl_pembayaran' => '2026-11-01 12:00:00']);
        $excluded = $this->event($this->doctor, '2026-09-30', 50000);
        $excluded->update(['tgl_transaksi' => '2026-10-01']);
        $excluded->pembayarans()->update(['tgl_pembayaran' => '2026-10-01 12:00:00']);
        $card = $this->report()->viewData('reconciliations')[$this->doctor->id_dokter];
        $this->assertSame([$included->id_transaksi], $card['rows']->pluck('id_transaksi')->all());
        $this->assertSame('2026-10-01', substr($card['rows']->sole()->recognition_date, 0, 10));
    }

    public function test_multiple_credit_lines_and_consultation_rows_still_form_one_payment_event(): void
    {
        $trx = $this->event($this->doctor, '2026-10-02', 10000);
        $payment = $trx->pembayarans()->sole();
        $this->journal('payment', $payment->id_pembayaran, '212', 'K', 2345);
        $this->detail($trx, 'JSA001', 100000, 2);
        $this->detail($trx, 'JSA001', 200000, 4);
        $card = $this->report()->viewData('reconciliations')[$this->doctor->id_dokter];
        $this->assertSame(1, $card['event_count']);
        $this->assertSame(300000, $card['consultation_gross']);
        $this->assertSame(12345, (int) $card['rows']->sole()->honor);
        $this->assertSame(12345, $card['honor_timbul']);
    }

    public function test_percentage_setting_changes_do_not_recalculate_historical_honor(): void
    {
        $trx = $this->event($this->doctor, '2026-10-02', 12345);
        $this->detail($trx, 'JSA001', 200000);
        Setting::set('doctor_fee_percent', 60);
        $before = $this->report()->viewData('reconciliations')[$this->doctor->id_dokter];
        Setting::set('doctor_fee_percent', 99);
        $after = $this->report()->viewData('reconciliations')[$this->doctor->id_dokter];
        $this->assertSame($before['honor_timbul'], $after['honor_timbul']);
        $this->assertSame(12345, $after['honor_timbul']);
    }

    public function test_modal_period_is_fixed_and_payment_form_keeps_existing_endpoint_and_fields(): void
    {
        $this->event($this->doctor, '2026-10-02', 60000);
        $response = $this->report()->assertOk();
        $modal = Str::before(Str::after($response->getContent(), 'id="fee-settlement-modal"'), '<div id="cetak-modal"');
        foreach (['type="hidden" name="year" value="2026"', 'type="hidden" name="month" value="10"',
            'name="doctor_id"', 'name="source"', 'value="cash"', 'value="bank"', 'name="catatan"',
            route('admin.laporan.jasa-dokter.cairkan'), 'data-reconciliation-content', 'data-pay-honor'] as $text) {
            $this->assertStringContainsString($text, $modal);
        }
        $this->assertStringNotContainsString('<select name="month"', $modal);
        $this->assertStringNotContainsString('type="number"', $modal);
        $this->assertStringNotContainsString('name="amount"', $modal);
        $response->assertSee('placeholder="Nama dokter"', false)->assertDontSee('No transaksi atau nama dokter');
        $this->actingAs($this->admin)->post(route('admin.laporan.jasa-dokter.cairkan'), [
            'doctor_id' => $this->doctor->id_dokter, 'year' => 2026, 'month' => 10, 'source' => 'bank', 'catatan' => 'Reviewed October',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('jurnal_entries', ['ref_type' => 'doctor_fee_settlement', 'kode_akun' => '212', 'posisi_dr_cr' => 'D', 'nominal' => 60000]);
        $this->assertDatabaseHas('jurnal_entries', ['ref_type' => 'doctor_fee_settlement', 'kode_akun' => '112', 'posisi_dr_cr' => 'K', 'nominal' => 60000]);
        $this->assertStringContainsString('Reviewed October', JurnalEntry::where('ref_type', 'doctor_fee_settlement')->first()->keterangan);
    }

    public function test_paid_period_offers_review_without_an_active_payment_action(): void
    {
        $this->event($this->doctor, '2026-10-02', 60000);
        $this->settlement($this->doctor, '2026-10', 60000);
        $response = $this->report()->assertOk();
        $response->assertSee('data-can-pay="false"', false)->assertSee('Lihat Rincian');
        $this->assertStringContainsString('Perlu Rekonsiliasi', $this->cardMarkup($response->getContent()));
        $this->assertStringNotContainsString('Tidak ada sisa utang honor', $this->cardMarkup($response->getContent()));
        $card = $response->viewData('reconciliations')[$this->doctor->id_dokter];
        $this->assertSame(0, $card['sisa_honor']);
        $this->assertSame(60000, $card['honor_dibayar']);
        $this->assertSame('review', $card['rows']->sole()->honor_status);
        $this->assertSame(60000, $card['honor_unverified']);
        $this->assertFalse($card['status_totals_reconcile']);
        $response->assertSee('payButton.disabled = !canPay', false);
    }

    public function test_search_and_pagination_scope_cards_to_visible_doctor_rows(): void
    {
        $this->event($this->doctor, '2026-10-02', 60000);
        $other = $this->event($this->doctor('Dokter Lain', 'DOC-2'), '2026-10-02', 10000);
        $response = $this->report(['q' => 'Utama'])->assertOk();
        $this->assertSame(['DOC-1'], $response->viewData('reconciliations')->keys()->all());
        $response->assertDontSee($other->no_transaksi);
    }

    public function test_empty_report_does_not_require_reconciliation_rows(): void
    {
        $this->report()->assertOk()->assertViewHas('reconciliations', fn ($cards) => $cards->isEmpty());
    }

    private function report(array $filters = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.laporan.jasa-dokter', $filters + ['year' => 2026, 'month' => 10]));
    }

    private function cardMarkup(string $html): string
    {
        preg_match('/data-dokter-id="DOC-1"\s+data-reconciliation-id="([^"]+)"/', $html, $match);
        $this->assertNotEmpty($match);

        return Str::before(Str::after($html, '<template id="'.$match[1].'">'), '</template>');
    }

    private function doctor(string $name, string $id): Dokter
    {
        $user = User::factory()->create(['name' => $name, 'role' => 'dokter', 'status' => 'active']);

        return Dokter::create(['id_dokter' => $id, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
    }

    private function event(Dokter $doctor, string $date, ?int $honor, bool $withPatient = true): TransaksiPenjualan
    {
        $id = 'TRX-'.++$this->sequence;
        $patient = $withPatient ? Pasien::create(['id_pasien' => 'PAT-'.$id, 'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Pasien '.$id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']) : null;
        $trx = TransaksiPenjualan::create(['id_transaksi' => $id, 'no_transaksi' => 'NO-'.$id,
            'id_dokter' => $doctor->id_dokter, 'id_pasien' => $patient?->id_pasien,
            'tgl_transaksi' => '2026-01-01', 'status_pembayaran' => $honor === null ? 'unpaid' : 'paid']);
        $payment = Pembayaran::create(['id_pembayaran' => 'PAY-'.$id, 'id_transaksi' => $id,
            'metode_pembayaran' => 'cash', 'status_pembayaran' => $honor === null ? 'unpaid' : 'paid_by_customer',
            'tgl_pembayaran' => '2026-11-01 12:00:00']);
        if ($honor !== null) {
            $this->journal('payment', $payment->id_pembayaran, '212', 'K', $honor, $date);
        }

        return $trx;
    }

    private function detail(TransaksiPenjualan $trx, string $item, int $subtotal, int $qty = 1): void
    {
        DB::table('items')->insertOrIgnore(['id_item' => $item, 'nama_item' => $item, 'tipe_item' => 'jasa', 'kode_akun_pendapatan' => '412']);
        DB::table('detail_transaksis')->insert(['id_transaksi' => $trx->id_transaksi, 'id_item' => $item,
            'qty' => $qty, 'subtotal' => $subtotal, 'harga_satuan' => 1, 'kode_akun_pendapatan' => '412']);
    }

    private function settlement(Dokter $doctor, string $period, int $amount): void
    {
        $this->journal('doctor_fee_settlement', 'SETTLE-'.++$this->sequence, '212', 'D', $amount,
            '2026-12-01', 'doctor_id:'.$doctor->id_dokter.'|period:'.$period);
    }

    private function journal(string $type, string $ref, string $account, string $side, int $amount,
        string $date = '2026-10-02', ?string $assignment = null): void
    {
        JurnalEntry::create(['ref_type' => $type, 'ref_id' => $ref, 'kode_akun' => $account,
            'posisi_dr_cr' => $side, 'nominal' => $amount, 'tgl_jurnal' => $date, 'assignment' => $assignment]);
    }
}
