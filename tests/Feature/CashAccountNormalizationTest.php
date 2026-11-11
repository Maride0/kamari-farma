<?php

namespace Tests\Feature;

use App\Models\JurnalEntry;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Services\GenerateJurnalService;
use App\Services\JournalDescriptionPresenter;
use Illuminate\Support\Facades\DB;
use Tests\Support\JournalReportSchema;
use Tests\TestCase;

class CashAccountNormalizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        JournalReportSchema::create();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_05_010000_normalize_cash_account_name.php');
    }

    public function test_normalization_changes_only_the_recognized_cash_name_and_is_idempotent(): void
    {
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => 'T', 'no_transaksi' => 'TRX-000001', 'tgl_transaksi' => '2026-10-25']);
        DB::table('pembayarans')->insert(['id_pembayaran' => 'P', 'id_transaksi' => 'T', 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer']);
        DB::table('doctor_fee_settlements')->insert(['id' => 1, 'period_year' => 2026, 'period_month' => 10,
            'doctor_name_snapshot' => 'Dokter Historis', 'settlement_reference' => 'HF-1', 'payment_account_code' => '111',
            'payment_account_name_snapshot' => 'Kas / Bank', 'payment_source' => 'cash']);
        foreach ([['payment', 'P', '111', 'D', null], ['payment', 'P', '411', 'K', null],
            ['doctor_fee_settlement', 'HF-1', '212', 'D', 1], ['doctor_fee_settlement', 'HF-1', '111', 'K', 1]] as [$type, $ref, $code, $side, $settlement]) {
            DB::table('jurnal_entries')->insert(['tgl_jurnal' => '2026-10-25', 'ref_type' => $type, 'ref_id' => $ref,
                'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => 100, 'keterangan' => 'Kas / Bank historis',
                'doctor_fee_settlement_id' => $settlement]);
        }
        $tables = ['jurnal_entries', 'pembayarans', 'transaksi_penjualans', 'detail_transaksis', 'doctor_fee_settlements', 'settings'];
        $before = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()])->all();
        $accounts = DB::table('coas')->orderBy('kode_akun')->get()->keyBy('kode_akun');
        $presentation = app(JournalDescriptionPresenter::class)->present(JurnalEntry::all());
        $this->migration()->up();
        $accounts->get('111')->nama_akun = 'Kas';
        $this->assertSame($accounts->toJson(), DB::table('coas')->orderBy('kode_akun')->get()->keyBy('kode_akun')->toJson());
        $this->migration()->up();
        $this->migration()->down();
        $this->assertSame('Kas', DB::table('coas')->where('kode_akun', '111')->value('nama_akun'));
        foreach ($before as $table => $snapshot) {
            $this->assertSame($snapshot, DB::table($table)->get()->toJson(), $table);
        }
        $after = app(JournalDescriptionPresenter::class)->present(JurnalEntry::all());
        foreach ($presentation['rows'] as $id => $row) {
            $this->assertSame($row['journal'], $after['rows'][$id]['journal']);
            $this->assertSame($row['movement'], $after['rows'][$id]['movement']);
        }
        $this->assertStringContainsString('111 — Kas', $after['rows'][2]['counterparts']);
        $this->assertStringNotContainsString('Kas / Bank', $after['rows'][2]['counterparts']);
        $this->assertStringContainsString('Kas / Bank', $after['rows'][3]['counterparts']);
        $this->assertSame($presentation['groups'], $after['groups']);
    }

    public function test_custom_or_unexpected_accounts_are_not_silently_renamed_or_inserted(): void
    {
        DB::table('coas')->where('kode_akun', '111')->update(['nama_akun' => 'Kas Cabang']);
        $this->migration()->up();
        $this->assertSame('Kas Cabang', DB::table('coas')->where('kode_akun', '111')->value('nama_akun'));
        DB::table('coas')->where('kode_akun', '111')->update(['nama_akun' => 'Kas / Bank', 'tipe' => 'pendapatan']);
        $this->migration()->up();
        $this->assertSame('Kas / Bank', DB::table('coas')->where('kode_akun', '111')->value('nama_akun'));
        DB::table('coas')->where('kode_akun', '111')->delete();
        $this->migration()->up();
        $this->assertFalse(DB::table('coas')->where('kode_akun', '111')->exists());
    }

    public function test_legacy_revenue_and_honor_use_configured_cash_code_independent_of_name(): void
    {
        DB::table('coas')->insert(['kode_akun' => '119', 'nama_akun' => 'Kas Operasional', 'tipe' => 'aset']);
        DB::table('coas')->insert(['kode_akun' => '511', 'nama_akun' => 'Beban Komisi Dokter', 'tipe' => 'beban']);
        DB::table('coas')->where('kode_akun', '111')->update(['nama_akun' => 'Kas']);
        Setting::set('coa_kas_code', '119');
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'T', 'no_transaksi' => 'TRX-000001', 'tgl_transaksi' => '2026-10-25', 'diskon' => 0]);
        DB::table('detail_transaksis')->insert(['id_transaksi' => 'T', 'id_item' => null, 'nama_item_snapshot' => 'Obat historis',
            'qty' => 1, 'harga_satuan' => 100, 'subtotal' => 100, 'kode_akun_pendapatan' => '411', 'source' => 'manual']);
        $service = app(GenerateJurnalService::class);
        $revenue = $service->postRevenue($trx);
        $honor = $service->postDoctorFeePayment($trx, 40);
        foreach ([[$revenue, 'D', 100], [$honor, 'K', 40]] as [$entries, $side, $amount]) {
            $cash = $entries->firstWhere('kode_akun', '119');
            $this->assertNotNull($cash);
            $this->assertSame($side, $cash->posisi_dr_cr);
            $this->assertSame($amount, $cash->nominal);
            $this->assertSame($entries->where('posisi_dr_cr', 'D')->sum('nominal'), $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        }
        $before = DB::table('jurnal_entries')->get()->toJson();
        $service->postRevenue($trx);
        $service->postDoctorFeePayment($trx, 40);
        $this->assertSame($before, DB::table('jurnal_entries')->get()->toJson());
    }
}
