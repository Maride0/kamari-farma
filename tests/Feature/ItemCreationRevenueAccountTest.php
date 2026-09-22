<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Item;
use App\Services\Kasir\ItemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ItemCreationRevenueAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_obat_lainnya_and_jasa_use_the_current_revenue_account_mapping(): void
    {
        $this->coa('411', 'Penjualan Obat');
        $this->coa('412', 'Pendapatan Jasa Konsultasi');
        $service = app(ItemService::class);

        $obat = $service->create($this->payload('obat'), true, true);
        $lainnya = $service->create($this->payload('lainnya'), true, true);
        $jasa = $service->create($this->payload('jasa'), true, true);

        $this->assertSame('411', $obat->kode_akun_pendapatan);
        $this->assertSame('411', $lainnya->kode_akun_pendapatan);
        $this->assertSame('412', $jasa->kode_akun_pendapatan);
        $this->assertDatabaseHas('items', ['id_item' => $lainnya->id_item, 'kode_akun_pendapatan' => '411']);
    }

    public function test_missing_revenue_account_fails_without_creating_the_item(): void
    {
        $this->coa('412', 'Pendapatan Jasa Konsultasi');

        try {
            app(ItemService::class)->create($this->payload('lainnya'), true, true);
            $this->fail('An item must not be created without its revenue account.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tipe_item', $exception->errors());
        }

        $this->assertDatabaseCount('items', 0);
    }

    private function payload(string $type): array
    {
        return [
            'nama_item' => 'Item '.strtoupper($type),
            'tipe_item' => $type,
            'satuan' => 'pcs',
            'harga_default' => 15000,
            'stok' => 20,
        ];
    }

    private function coa(string $code, string $name): void
    {
        Coa::create([
            'kode_akun' => $code,
            'nama_akun' => $name,
            'tipe' => 'pendapatan',
        ]);
    }
}
