<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountingPhaseCUpgradeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function runUpgrade(): void
    {
        $migration = require database_path('migrations/2026_09_19_010000_prepare_phase_c_accounting_defaults.php');
        $migration->up();
    }

    private function runConsultationRename(): void
    {
        $migration = require database_path('migrations/2026_09_20_000000_rename_consultation_revenue_coa.php');
        $migration->up();
    }

    public function test_consultation_revenue_rename_updates_only_code_412(): void
    {
        DB::table('coas')->insertOrIgnore([
            ['kode_akun' => '411', 'nama_akun' => 'Penjualan Obat', 'tipe' => 'pendapatan', 'created_at' => now(), 'updated_at' => now()],
            ['kode_akun' => '412', 'nama_akun' => 'Pendapatan Jasa Dokter', 'tipe' => 'pendapatan', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('coas')->where('kode_akun', '412')->update(['nama_akun' => 'Pendapatan Jasa Dokter']);
        DB::table('coas')->where('kode_akun', '411')->update(['nama_akun' => 'Penjualan Obat']);

        $this->runConsultationRename();

        $this->assertDatabaseHas('coas', [
            'kode_akun' => '412',
            'nama_akun' => 'Pendapatan Jasa Konsultasi',
        ]);
        $this->assertDatabaseHas('coas', [
            'kode_akun' => '411',
            'nama_akun' => 'Penjualan Obat',
        ]);
    }

    public function test_upgrade_inserts_missing_phase_c_accounts_and_settings(): void
    {
        DB::table('coas')->whereIn('kode_akun', ['112', '113', '521'])->delete();
        DB::table('settings')->whereIn('key', [
            'coa_kas_code',
            'coa_bank_code',
            'coa_qris_settlement_code',
            'coa_mdr_qris_code',
            'qris_mdr_percent',
        ])->delete();

        $this->runUpgrade();
        $this->runUpgrade();

        $this->assertDatabaseHas('coas', ['kode_akun' => '112', 'nama_akun' => 'Bank', 'tipe' => 'aset']);
        $this->assertDatabaseHas('coas', ['kode_akun' => '113', 'nama_akun' => 'Dana QRIS dalam Settlement', 'tipe' => 'aset']);
        $this->assertDatabaseHas('coas', ['kode_akun' => '521', 'nama_akun' => 'Beban MDR QRIS', 'tipe' => 'beban']);
        $this->assertDatabaseHas('settings', ['key' => 'coa_kas_code', 'value' => '111']);
        $this->assertDatabaseHas('settings', ['key' => 'coa_bank_code', 'value' => '112']);
        $this->assertDatabaseHas('settings', ['key' => 'coa_qris_settlement_code', 'value' => '113']);
        $this->assertDatabaseHas('settings', ['key' => 'coa_mdr_qris_code', 'value' => '521']);
        $this->assertDatabaseHas('settings', ['key' => 'qris_mdr_percent', 'value' => '0.007']);
        $this->assertSame(1, DB::table('coas')->where('kode_akun', '112')->count());
        $this->assertSame(1, DB::table('settings')->where('key', 'coa_bank_code')->count());
    }

    public function test_upgrade_does_not_overwrite_existing_accounts_or_settings(): void
    {
        DB::table('coas')->whereIn('kode_akun', ['112', '113', '521'])->delete();
        DB::table('coas')->insert([
            [
                'kode_akun' => '112',
                'nama_akun' => 'Bank Operasional Khusus',
                'tipe' => 'aset',
                'header_akun' => 'Aset Lancar',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'kode_akun' => '113',
                'nama_akun' => 'Clearing QRIS Internal',
                'tipe' => 'aset',
                'header_akun' => 'Aset Lancar',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'kode_akun' => '521',
                'nama_akun' => 'Biaya Gateway',
                'tipe' => 'beban',
                'header_akun' => 'Beban',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        Setting::set('coa_bank_code', '998');
        Setting::set('coa_qris_settlement_code', '997');
        Setting::set('coa_mdr_qris_code', '996');
        Setting::set('qris_mdr_percent', '0');

        $this->runUpgrade();

        $this->assertDatabaseHas('coas', ['kode_akun' => '112', 'nama_akun' => 'Bank Operasional Khusus']);
        $this->assertDatabaseHas('coas', ['kode_akun' => '113', 'nama_akun' => 'Clearing QRIS Internal']);
        $this->assertDatabaseHas('coas', ['kode_akun' => '521', 'nama_akun' => 'Biaya Gateway']);
        $this->assertDatabaseHas('settings', ['key' => 'coa_bank_code', 'value' => '998']);
        $this->assertDatabaseHas('settings', ['key' => 'coa_qris_settlement_code', 'value' => '997']);
        $this->assertDatabaseHas('settings', ['key' => 'coa_mdr_qris_code', 'value' => '996']);
        $this->assertDatabaseHas('settings', ['key' => 'qris_mdr_percent', 'value' => '0']);
    }

    public function test_existing_nonzero_mdr_is_preserved_and_missing_mdr_gets_default(): void
    {
        Setting::set('qris_mdr_percent', '0.0125');
        $this->runUpgrade();
        $this->assertDatabaseHas('settings', ['key' => 'qris_mdr_percent', 'value' => '0.0125']);

        DB::table('settings')->where('key', 'qris_mdr_percent')->delete();
        Cache::forget('settings.qris_mdr_percent');
        $this->runUpgrade();
        $this->assertDatabaseHas('settings', ['key' => 'qris_mdr_percent', 'value' => '0.007']);
    }

    public function test_historical_cash_account_is_not_modified(): void
    {
        DB::table('coas')->insert([
            'kode_akun' => '111',
            'nama_akun' => 'Kas / Bank',
            'tipe' => 'aset',
            'header_akun' => 'Aset Lancar',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('coas')->where('kode_akun', '111')->update([
            'nama_akun' => 'Kas / Bank',
            'tipe' => 'aset',
        ]);

        $this->runUpgrade();

        $this->assertDatabaseHas('coas', [
            'kode_akun' => '111',
            'nama_akun' => 'Kas / Bank',
            'tipe' => 'aset',
        ]);
    }
}
