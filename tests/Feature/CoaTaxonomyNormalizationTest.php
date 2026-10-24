<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\CoaHeader;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoaTaxonomyNormalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([['1', 'Aset', 'D'], ['2', 'Liabilitas', 'K'], ['3', 'Ekuitas', 'K'], ['4', 'Pendapatan', 'K'], ['5', 'Beban', 'D']] as [$code, $name, $normal]) {
            CoaHeader::create(['code' => $code, 'name' => $name, 'normal_balance' => $normal]);
        }
        $this->seed(CoaSeeder::class);
        foreach (['415' => 'Pendapatan Jasa Racik', '416' => 'Penjualan Bahan Kemasan'] as $code => $name) {
            Coa::create(['kode_akun' => (string) $code, 'nama_akun' => $name, 'tipe' => 'pendapatan']);
        }
        foreach (Coa::all() as $account) {
            $code = ['aset' => '1', 'kewajiban' => '2', 'pendapatan' => '4', 'beban' => '5'][$account->tipe];
            $header = CoaHeader::where('code', $code)->firstOrFail();
            DB::table('coas')->where('kode_akun', $account->kode_akun)->update([
                'header_id' => in_array($account->tipe, ['aset', 'kewajiban'], true) ? null : $header->id,
                'header_akun' => ['aset' => 'Aset Lancar', 'kewajiban' => 'Kewajiban'][$account->tipe] ?? $header->name,
            ]);
        }
        $this->app->instance('env', 'local');
    }

    public function test_default_and_legacy_alias_only_preview_without_writes(): void
    {
        $before = $this->snapshot();
        $this->preview();
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, Artisan::call('coa:backfill-headers'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_is_local_only_and_requires_current_preview_fingerprint(): void
    {
        $before = $this->snapshot();
        $fingerprint = $this->preview();
        $this->assertSame(1, Artisan::call('coa:normalize-taxonomy', ['--apply' => true]));
        $this->assertSame($before, $this->snapshot());
        $this->app->instance('env', 'production');
        $this->assertSame(1, Artisan::call('coa:normalize-taxonomy', ['--apply' => true, '--expect' => $fingerprint]));
        $this->assertSame($before, $this->snapshot());
        $this->app->instance('env', 'local');
        DB::table('coas')->where('kode_akun', '111')->update(['status' => 'nonaktif']);
        $changed = $this->snapshot();
        $this->assertSame(1, Artisan::call('coa:normalize-taxonomy', ['--apply' => true, '--expect' => $fingerprint]));
        $this->assertSame($changed, $this->snapshot());
    }

    public function test_conflicting_identity_or_normal_balance_aborts_before_any_write(): void
    {
        DB::table('coa_headers')->where('code', '1')->update(['normal_balance' => 'K']);
        $before = $this->snapshot();
        $this->assertSame(1, Artisan::call('coa:normalize-taxonomy', ['--apply' => true]));
        $this->assertSame($before, $this->snapshot());
        DB::table('coa_headers')->where('code', '1')->update(['normal_balance' => 'D']);
        DB::table('coas')->where('kode_akun', '111')->update(['nama_akun' => 'Kode dipakai ulang']);
        $before = $this->snapshot();
        $this->assertSame(1, Artisan::call('coa:normalize-taxonomy', ['--apply' => true]));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_unknown_custom_accounts_require_manual_classification(): void
    {
        Coa::create(['kode_akun' => '999', 'nama_akun' => 'Akun tambahan', 'tipe' => 'aset']);
        $before = $this->snapshot();
        $this->assertSame(1, Artisan::call('coa:normalize-taxonomy', ['--apply' => true]));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_apply_changes_only_header_metadata_preserves_balances_and_is_idempotent(): void
    {
        DB::table('jurnal_entries')->insert([
            ['tgl_jurnal' => '2026-10-20', 'ref_type' => 'payment', 'ref_id' => 'TAXONOMY-SMOKE', 'kode_akun' => '111', 'posisi_dr_cr' => 'D', 'nominal' => 1000, 'keterangan' => 'Kas historis'],
            ['tgl_jurnal' => '2026-10-20', 'ref_type' => 'payment', 'ref_id' => 'TAXONOMY-SMOKE', 'kode_akun' => '411', 'posisi_dr_cr' => 'K', 'nominal' => 1000, 'keterangan' => 'Penjualan historis'],
        ]);
        $accountsBefore = Coa::with('header')->get()->keyBy('kode_akun');
        $headersBefore = CoaHeader::all()->keyBy('id');
        $journalBefore = DB::table('jurnal_entries')->orderBy('id')->get()->toJson();
        $fingerprint = $this->preview();
        $this->assertSame(0, Artisan::call('coa:normalize-taxonomy', ['--apply' => true, '--expect' => $fingerprint]));
        $this->assertSame(8, CoaHeader::count());
        foreach ($accountsBefore as $code => $before) {
            $after = Coa::with('header')->findOrFail((string) $code);
            $this->assertSame($before->normalBalance(), $after->normalBalance());
            $this->assertSame(Arr::except($before->getAttributes(), ['header_id', 'header_akun']),
                Arr::except($after->getAttributes(), ['header_id', 'header_akun']));
            $this->assertSame(CoaHeader::CANONICAL_HEADERS[$code], $after->header->code);
            $this->assertSame($after->header->name, $after->header_akun);
        }
        foreach ($headersBefore as $id => $before) {
            $after = CoaHeader::findOrFail($id);
            $this->assertSame(Arr::only($before->getAttributes(), ['id', 'normal_balance', 'created_at', 'updated_at']),
                Arr::only($after->getAttributes(), ['id', 'normal_balance', 'created_at', 'updated_at']));
        }
        $this->assertSame($journalBefore, DB::table('jurnal_entries')->orderBy('id')->get()->toJson());
        $this->assertSame('D', Coa::findOrFail('414')->normal_balance_override);
        $normalized = $this->snapshot();
        $fingerprint = $this->preview();
        $this->assertSame(0, Artisan::call('coa:normalize-taxonomy', ['--apply' => true, '--expect' => $fingerprint]));
        $this->assertSame($normalized, $this->snapshot());
    }

    private function preview(): string
    {
        $this->assertSame(0, Artisan::call('coa:normalize-taxonomy'));
        $output = Artisan::output();
        $this->assertStringContainsString('Pratinjau saja.', $output);
        $this->assertSame(1, preg_match('/Fingerprint: ([a-f0-9]{64})/', $output, $matches));

        return $matches[1];
    }

    private function snapshot(): array
    {
        return [DB::table('coas')->orderBy('kode_akun')->get()->toJson(), DB::table('coa_headers')->orderBy('id')->get()->toJson()];
    }
}
