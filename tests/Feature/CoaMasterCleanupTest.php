<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\CoaHeaderSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\RacikanPosMasterSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CoaMasterCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoaHeaderSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
    }

    public static function routes(): array
    {
        return [['admin'], ['kasir']];
    }

    #[DataProvider('routes')]
    public function test_create_and_edit_reject_cross_type_headers_without_mutation(string $prefix): void
    {
        $headers = CoaHeader::orderBy('code')->get();
        foreach ($headers as $header) {
            foreach (array_keys(CoaHeader::TYPE_OPTIONS) as $type) {
                if ($type === $header->accountType()) {
                    continue;
                }
                $payload = ['kode_akun' => 'TEST', 'nama_akun' => 'Uji', 'tipe' => $type, 'status' => 'aktif', 'header_id' => $header->id];
                $this->post(route($prefix.'.coa.store'), $payload)->assertSessionHasErrors('header_id');
                $this->assertDatabaseMissing('coas', ['kode_akun' => 'TEST']);
            }
        }

        $account = $this->account('411', 'pendapatan');
        $before = $account->fresh()->getAttributes();
        $this->put(route($prefix.'.coa.update', $account), [
            'nama_akun' => 'Tidak boleh tersimpan', 'tipe' => 'pendapatan', 'status' => 'aktif',
            'header_id' => $headers->firstWhere('code', '11')->id,
        ])->assertSessionHasErrors('header_id');
        $this->assertSame($before, $account->fresh()->getAttributes());

        foreach ([null, 999999] as $headerId) {
            $this->post(route($prefix.'.coa.store'), [
                'kode_akun' => 'TEST', 'nama_akun' => 'Uji', 'tipe' => 'aset', 'status' => 'aktif', 'header_id' => $headerId,
            ])->assertSessionHasErrors('header_id');
        }
    }

    #[DataProvider('routes')]
    public function test_valid_create_update_and_existing_selection_work_for_every_type(string $prefix): void
    {
        foreach (CoaHeader::orderBy('code')->get() as $header) {
            $code = $header->code.'99';
            $payload = ['kode_akun' => $code, 'nama_akun' => 'Akun uji '.$code, 'tipe' => $header->accountType(),
                'status' => 'aktif', 'header_id' => $header->id];
            $this->post(route($prefix.'.coa.store'), $payload)->assertSessionHasNoErrors()->assertRedirect(route($prefix.'.coa.index'));
            $this->assertDatabaseHas('coas', ['kode_akun' => $code, 'header_id' => $header->id, 'header_akun' => $header->name]);

            $response = $this->get(route($prefix.'.coa.edit', $code))->assertOk();
            $dom = new \DOMDocument;
            @$dom->loadHTML($response->getContent());
            $xpath = new \DOMXPath($dom);
            $this->assertSame((string) $header->id, $xpath->query('//select[@name="header_id"]/option[@selected]')->item(0)->getAttribute('value'));
            $enabled = $xpath->query('//select[@name="header_id"]/option[@value!="" and not(@disabled)]');
            $this->assertSame(count(CoaHeader::codesForType($header->accountType())), $enabled->length);
            foreach ($enabled as $option) {
                $this->assertSame($header->accountType(), $option->getAttribute('data-type'));
            }

            $payload['nama_akun'] = 'Nama diperbarui '.$code;
            $this->put(route($prefix.'.coa.update', $code), $payload)->assertSessionHasNoErrors();
            $this->assertDatabaseHas('coas', ['kode_akun' => $code, 'nama_akun' => $payload['nama_akun'], 'header_id' => $header->id]);
        }
    }

    public function test_old_valid_selection_is_preserved_after_validation_error(): void
    {
        $header = CoaHeader::where('code', '41')->firstOrFail();
        $this->from(route('admin.coa.create'))->post(route('admin.coa.store'), [
            'kode_akun' => '499', 'nama_akun' => '', 'tipe' => 'pendapatan', 'status' => 'aktif', 'header_id' => $header->id,
        ])->assertSessionHasErrors('nama_akun');
        $response = $this->get(route('admin.coa.create'))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame('pendapatan', $xpath->query('//select[@name="tipe"]/option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame((string) $header->id, $xpath->query('//select[@name="header_id"]/option[@selected]')->item(0)->getAttribute('value'));
    }

    #[DataProvider('routes')]
    public function test_filters_combine_with_search_and_preserve_pagination(string $prefix): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->account('49'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'pendapatan');
        }
        $this->account('111', 'aset');
        $this->account('4999', 'pendapatan', 'nonaktif');
        $header = CoaHeader::where('code', '41')->firstOrFail();
        $filters = ['q' => 'Akun', 'kode_akun' => '49', 'tipe' => 'pendapatan', 'header_id' => $header->id, 'status' => 'aktif', 'sort' => 'code_desc'];
        $expected = Coa::where('status', 'aktif')->where('tipe', 'pendapatan')->where('kode_akun', 'like', '49%')->orderByDesc('kode_akun')->pluck('kode_akun')->all();
        foreach ([1, 2] as $page) {
            $response = $this->get(route($prefix.'.coa.index', $filters + ['page' => $page]))->assertOk();
            $items = $response->viewData('coas');
            $this->assertSame(12, $items->total());
            $this->assertSame(array_slice($expected, ($page - 1) * 10, 10), $items->modelKeys());
            parse_str(parse_url($items->url(2), PHP_URL_QUERY), $query);
            foreach ($filters as $key => $value) {
                $this->assertSame((string) $value, (string) $query[$key]);
            }
        }
        $this->get(route($prefix.'.coa.index', ['status' => 'nonaktif']))->assertViewHas('coas', fn ($coas) => $coas->modelKeys() === ['4999']);
        $this->get(route($prefix.'.coa.index', ['kode_akun' => 'missing']))->assertViewHas('coas', fn ($coas) => $coas->isEmpty());
        $this->getJson(route($prefix.'.coa.index', ['sort' => 'header_asc; DROP TABLE coas']))->assertUnprocessable();
    }

    #[DataProvider('routes')]
    public function test_all_sorts_apply_before_pagination_with_code_tiebreakers(string $prefix): void
    {
        $headers = CoaHeader::orderBy('code')->get();
        for ($i = 0; $i < 24; $i++) {
            $header = $headers[$i % $headers->count()];
            $this->account((string) (900 + $i), $header->accountType(), $i % 2 ? 'aktif' : 'nonaktif');
        }
        foreach (array_keys(Coa::MASTER_SORTS) as $sort) {
            [$column, $direction] = explode('_', $sort);
            $expected = Coa::with('header')->get()->sort(function ($a, $b) use ($column, $direction) {
                $field = ['code' => 'kode_akun', 'type' => 'tipe', 'status' => 'status'][$column] ?? null;
                $left = $field ? $a->$field : ($a->header?->name ?? $a->header_akun ?? '');
                $right = $field ? $b->$field : ($b->header?->name ?? $b->header_akun ?? '');
                $primary = strcmp($left, $right) * ($direction === 'desc' ? -1 : 1);

                return $primary ?: strcmp($a->kode_akun, $b->kode_akun);
            })->modelKeys();
            foreach ([1, 2, 3] as $page) {
                $response = $this->get(route($prefix.'.coa.index', ['sort' => $sort, 'page' => $page]))->assertOk();
                $this->assertSame(array_slice($expected, ($page - 1) * 10, 10), $response->viewData('coas')->modelKeys(), $sort);
            }
        }
    }

    public function test_unlinked_legacy_headers_are_visible_filterable_and_not_written_on_read(): void
    {
        $account = Coa::create(['kode_akun' => '111', 'nama_akun' => 'Kas / Bank', 'tipe' => 'aset', 'header_akun' => 'Aset Lancar']);
        $before = $account->fresh()->getAttributes();
        $this->account('411', 'pendapatan');
        $expected = Coa::whereNull('header_id')->orderBy('kode_akun')->pluck('kode_akun')->all();
        $this->get(route('admin.coa.index', ['header_id' => 'unassigned']))->assertOk()
            ->assertSee('Aset Lancar')->assertSee('Belum terhubung ke header')
            ->assertViewHas('coas', fn ($coas) => $coas->modelKeys() === $expected);
        $this->get(route('admin.coa.edit', '111'))->assertOk()->assertSee('Header lama: Aset Lancar.');
        $this->assertSame($before, $account->fresh()->getAttributes());
    }

    public function test_seed_definitions_keep_canonical_accounts_and_normal_balances_with_compatible_headers(): void
    {
        $this->seed([CoaSeeder::class, RacikanPosMasterSeeder::class]);
        $names = [
            '111' => 'Kas / Bank', '112' => 'Bank', '113' => 'Dana QRIS dalam Settlement',
            '212' => 'Utang Jasa Dokter', '411' => 'Penjualan Obat',
            '412' => 'Pendapatan Jasa Konsultasi', '413' => 'Pendapatan Jasa Laboratorium',
            '414' => 'Potongan Penjualan', '415' => 'Pendapatan Jasa Racik', '416' => 'Penjualan Bahan Kemasan',
            '417' => 'Penjualan Bahan/Alat Medis', '418' => 'Pendapatan Tindakan Medis',
            '511' => 'Beban Komisi Dokter', '521' => 'Beban MDR QRIS',
        ];
        $this->assertSame(14, Coa::count());
        $this->assertDatabaseMissing('coas', ['kode_akun' => '213']);
        foreach ($names as $code => $name) {
            $account = Coa::with('header')->findOrFail((string) $code);
            $this->assertSame($name, $account->nama_akun);
            $this->assertSame('aktif', $account->status);
            $this->assertSame($account->tipe, $account->header->accountType());
            $this->assertSame(CoaHeader::CANONICAL_HEADERS[$code], $account->header->code);
            $this->assertSame($account->header->name, $account->header_akun);
            $expected = $code === 414 || in_array($account->tipe, ['aset', 'beban'], true) ? 'D' : 'K';
            $this->assertSame($expected, $account->normalBalance());
        }
        // A normal master edit must retain the existing contra-revenue override.
        $discount = Coa::findOrFail('414');
        $this->put(route('admin.coa.update', $discount), [
            'nama_akun' => $discount->nama_akun, 'tipe' => $discount->tipe, 'status' => 'aktif', 'header_id' => $discount->header_id,
        ])->assertSessionHasNoErrors();
        $this->assertSame('D', $discount->fresh()->normalBalance());
    }

    public function test_setting_defaults_do_not_reintroduce_obsolete_ppn_configuration(): void
    {
        $this->seed(SettingSeeder::class);

        foreach (['vat_percent', 'price_tax_mode', 'coa_ppn_keluaran_code'] as $key) {
            $this->assertFalse(Setting::where('key', $key)->exists());
        }
    }

    public function test_dropdown_contains_the_exact_subcategories_and_supports_custom_revenue_names(): void
    {
        $expected = [
            'aset' => ['Kas', 'Piutang', 'Persediaan'], 'kewajiban' => ['Utang'], 'ekuitas' => ['Modal'],
            'pendapatan' => ['Pendapatan Penjualan', 'Pendapatan Jasa'], 'beban' => ['Beban Operasional'],
        ];
        foreach ($expected as $type => $names) {
            $this->assertSame($names, CoaHeader::whereIn('code', CoaHeader::codesForType($type))->orderBy('code')->pluck('name')->all());
        }
        foreach (['41' => 'Penjualan Produk X', '42' => 'Pendapatan Konsultasi Spesialis'] as $code => $name) {
            $header = CoaHeader::where('code', (string) $code)->firstOrFail();
            $this->post(route('admin.coa.store'), ['kode_akun' => $code.'99', 'nama_akun' => $name,
                'tipe' => 'pendapatan', 'status' => 'aktif', 'header_id' => $header->id])->assertSessionHasNoErrors();
            $this->assertDatabaseHas('coas', ['nama_akun' => $name, 'header_id' => $header->id]);
        }
    }

    private function account(string $code, string $type, string $status = 'aktif'): Coa
    {
        $header = CoaHeader::whereIn('code', CoaHeader::codesForType($type))->firstOrFail();

        return Coa::create(['kode_akun' => $code, 'nama_akun' => 'Akun '.$code, 'tipe' => $type, 'status' => $status,
            'header_id' => $header->id, 'header_akun' => $header->name]);
    }
}
