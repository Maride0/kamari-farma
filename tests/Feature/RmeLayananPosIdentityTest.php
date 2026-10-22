<?php

namespace Tests\Feature;

use App\Http\Controllers\Kasir\KasirPosController;
use App\Models\Dokter;
use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\TransaksiPenjualan;
use App\Services\RmeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RmeLayananPosIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_rme_service_preserves_jasa_identity_and_snapshots(): void
    {
        $this->accounts();
        [$doctor, $rme] = $this->clinicalFixture('RME-SERVICE-SNAPSHOT');
        $serviceItem = $this->serviceItem('JSA-NEB', 'Nebulisasi', 75000, '413');

        app(RmeService::class)->updateDraft($rme, $doctor, ['keluhan' => 'Batuk'], [[
            'item_id' => $serviceItem->id_item,
            'jenis' => 'tindakan',
            'nama' => $serviceItem->nama_item,
            'qty' => 1,
            'tarif' => $serviceItem->harga_default,
            'kode_akun_pendapatan' => $serviceItem->kode_akun_pendapatan,
            'catatan' => 'Mask disposable',
        ]]);

        $layanan = $rme->layanan()->firstOrFail();
        $this->assertSame($serviceItem->id_item, $layanan->id_item);
        $this->assertSame('Nebulisasi', $layanan->nama_layanan);
        $this->assertSame(75000, (int) $layanan->tarif);
        $this->assertSame('413', $layanan->kode_akun_pendapatan_snapshot);

        $serviceItem->update([
            'nama_item' => 'Nebulisasi (baru)',
            'harga_default' => 90000,
            'kode_akun_pendapatan' => '412',
        ]);

        $layanan->refresh();
        $this->assertSame('Nebulisasi', $layanan->nama_layanan);
        $this->assertSame(75000, (int) $layanan->tarif);
        $this->assertSame('413', $layanan->kode_akun_pendapatan_snapshot);
    }

    public function test_pos_sync_uses_each_rme_service_item_and_is_idempotent(): void
    {
        $this->accounts();
        [$doctor, $rme] = $this->clinicalFixture('RME-SERVICE-POS');
        $consultation = $this->serviceItem('JSA001', 'KONSULTASI DOKTER', 100000, '412');
        $nebulizer = $this->serviceItem('JSA-NEB', 'Nebulisasi', 75000, '413');
        $rme->layanan()->createMany([
            [
                'id_item' => $consultation->id_item,
                'jenis_layanan' => 'tindakan',
                'nama_layanan' => $consultation->nama_item,
                'qty' => 1,
                'tarif' => 100000,
                'kode_akun_pendapatan_snapshot' => '412',
            ],
            [
                'id_item' => $nebulizer->id_item,
                'jenis_layanan' => 'tindakan',
                'nama_layanan' => $nebulizer->nama_item,
                'qty' => 1,
                'tarif' => 75000,
                'kode_akun_pendapatan_snapshot' => '413',
            ],
        ]);

        $trx = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-SERVICE-POS',
            'no_transaksi' => 'TRX-SERVICE-POS',
            'id_pasien' => $rme->id_pasien,
            'id_dokter' => $rme->id_dokter,
            'id_rme' => $rme->id_rme,
            'tgl_transaksi' => now()->toDateString(),
            'subtotal' => 0,
            'diskon' => 0,
            'total' => 0,
            'status_pembayaran' => 'unpaid',
        ]);

        $method = new ReflectionMethod(KasirPosController::class, 'syncRmeCart');
        $method->setAccessible(true);
        $controller = app(KasirPosController::class);
        $method->invoke($controller, $trx, $rme);
        $method->invoke($controller, $trx->refresh(), $rme->refresh());

        $generated = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
            ->whereNotNull('rme_layanan_id')
            ->get();

        $this->assertCount(2, $generated);
        $this->assertEqualsCanonicalizing([$consultation->id_item, $nebulizer->id_item], $generated->pluck('id_item')->all());
        $this->assertSame(1, $generated->where('id_item', $nebulizer->id_item)->count());
        $this->assertSame('413', $generated->firstWhere('id_item', $nebulizer->id_item)->kode_akun_pendapatan);
        $this->assertSame(1, DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
            ->where('rme_layanan_id', $rme->layanan()->where('id_item', $nebulizer->id_item)->value('id'))
            ->count());

        $nebulizerService = $rme->layanan()->where('id_item', $nebulizer->id_item)->firstOrFail();
        $nebulizerService->delete();
        $method->invoke($controller, $trx->refresh(), $rme->refresh());

        $this->assertDatabaseMissing('detail_transaksis', [
            'id_transaksi' => $trx->id_transaksi,
            'rme_layanan_id' => $nebulizerService->id,
        ]);
        $this->assertDatabaseHas('detail_transaksis', [
            'id_transaksi' => $trx->id_transaksi,
            'rme_layanan_id' => $rme->layanan()->where('id_item', $consultation->id_item)->value('id'),
        ]);
    }

    public function test_legacy_rme_service_without_item_identity_is_not_guessed_as_consultation(): void
    {
        $this->accounts();
        [$doctor, $rme] = $this->clinicalFixture('RME-SERVICE-LEGACY');
        $consultation = $this->serviceItem('JSA001', 'KONSULTASI DOKTER', 100000, '412');
        $legacy = $rme->layanan()->create([
            'jenis_layanan' => 'lab',
            'nama_layanan' => 'Laboratorium lama',
            'qty' => 1,
            'tarif' => 50000,
        ]);
        $trx = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-SERVICE-LEGACY',
            'no_transaksi' => 'TRX-SERVICE-LEGACY',
            'id_pasien' => $rme->id_pasien,
            'id_dokter' => $rme->id_dokter,
            'id_rme' => $rme->id_rme,
            'tgl_transaksi' => now()->toDateString(),
            'subtotal' => 0,
            'diskon' => 0,
            'total' => 0,
            'status_pembayaran' => 'unpaid',
        ]);

        $method = new ReflectionMethod(KasirPosController::class, 'syncRmeCart');
        $method->setAccessible(true);
        try {
            $method->invoke(app(KasirPosController::class), $trx, $rme);
            $this->fail('Incomplete clinical service was silently omitted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Data layanan kunjungan belum lengkap', $exception->getMessage());
        }
        $this->assertDatabaseMissing('detail_transaksis', ['id_transaksi' => $trx->id_transaksi, 'rme_layanan_id' => $legacy->id]);
        $this->assertDatabaseMissing('detail_transaksis', ['id_transaksi' => $trx->id_transaksi, 'id_item' => $consultation->id_item]);
    }

    #[DataProvider('knownTreatmentSnapshotCases')]
    public function test_known_treatment_new_pos_account_preserves_rme_and_finalized_history(string $sourceAccount, string $expected): void
    {
        (new \Database\Seeders\CoaSeeder())->run();
        (new \Database\Seeders\ItemSeeder())->run();
        [$doctor, $rme] = $this->clinicalFixture('RME-KNOWN-TREATMENT');
        $item = Item::findOrFail('JSA002');
        $source = $rme->layanan()->create([
            'id_item' => $item->id_item, 'jenis_layanan' => 'tindakan',
            'nama_layanan' => $item->nama_item, 'qty' => 1, 'tarif' => 35000,
            'kode_akun_pendapatan_snapshot' => $sourceAccount,
        ]);
        $sourceBefore = $source->fresh()->getAttributes();
        $trx = TransaksiPenjualan::create([
            'id_transaksi' => 'TRX-KNOWN-TREATMENT', 'no_transaksi' => 'TRX-KNOWN-TREATMENT',
            'id_pasien' => $rme->id_pasien, 'id_dokter' => $rme->id_dokter, 'id_rme' => $rme->id_rme,
            'tgl_transaksi' => today(), 'subtotal' => 0, 'diskon' => 0, 'total' => 0, 'status_pembayaran' => 'unpaid',
        ]);
        $method = new ReflectionMethod(KasirPosController::class, 'syncRmeCart');
        $method->invoke(app(KasirPosController::class), $trx, $rme);
        $detail = $trx->detailTransaksis()->where('rme_layanan_id', $source->id)->firstOrFail();
        $this->assertSame($expected, $detail->kode_akun_pendapatan);
        $this->assertSame($sourceBefore, $source->fresh()->getAttributes());
        $method->invoke(app(KasirPosController::class), $trx->fresh(), $rme->fresh());
        $this->assertSame(1, $trx->detailTransaksis()->where('rme_layanan_id', $source->id)->count());

        // Historical finalized details cannot be reclassified by synchronization.
        $detail->update(['kode_akun_pendapatan' => '412']);
        DB::table('transaksi_penjualans')->where('id_transaksi', $trx->id_transaksi)->update(['finalized_at' => now()]);
        $before = $detail->fresh()->getAttributes();
        try {
            $method->invoke(app(KasirPosController::class), $trx->fresh(), $rme->fresh());
            $this->fail('Finalized RME carts must remain immutable.');
        } catch (RuntimeException $exception) {
            $this->assertSame($before, $detail->fresh()->getAttributes());
        }
        $this->assertSame($sourceBefore, $source->fresh()->getAttributes());
    }

    public static function knownTreatmentSnapshotCases(): array
    {
        return [
            'legacy consultation account' => ['412', '418'],
            'new treatment account' => ['418', '418'],
            'explicit custom source account' => ['413', '413'],
        ];
    }

    public function test_new_rme_treatment_records_the_corrected_master_account(): void
    {
        (new \Database\Seeders\CoaSeeder())->run();
        (new \Database\Seeders\ItemSeeder())->run();
        [$doctor, $rme] = $this->clinicalFixture('RME-NEW-TREATMENT');
        $item = Item::findOrFail('JSA002');
        app(RmeService::class)->updateDraft($rme, $doctor, ['keluhan' => 'Batuk'], [[
            'item_id' => $item->id_item, 'jenis' => 'tindakan', 'nama' => $item->nama_item,
            'qty' => 1, 'tarif' => $item->harga_default, 'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
        ]]);
        $this->assertSame('418', $rme->layanan()->firstOrFail()->kode_akun_pendapatan_snapshot);
    }

    private function accounts(): void
    {
        foreach (['411' => 'Obat', '412' => 'Konsultasi', '413' => 'Laboratorium'] as $code => $name) {
            DB::table('coas')->insertOrIgnore([
                'kode_akun' => $code,
                'nama_akun' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function clinicalFixture(string $id): array
    {
        $user = \App\Models\User::factory()->create(['role' => 'dokter', 'status' => 'active']);
        $doctor = Dokter::create(['id_dokter' => 'DR-'.$id, 'user_id' => $user->id, 'spesialisasi' => 'umum']);
        $patient = Pasien::create([
            'id_pasien' => 'PSN-'.$id,
            'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Pasien '.$id,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
        $rme = Rme::create([
            'id_rme' => $id,
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'status_rme' => Rme::STATUS_CLAIMED,
            'keluhan' => 'Keluhan',
        ]);

        return [$doctor, $rme];
    }

    private function serviceItem(string $id, string $name, int $price, string $account): Item
    {
        return Item::create([
            'id_item' => $id,
            'nama_item' => $name,
            'tipe_item' => 'jasa',
            'satuan' => 'layanan',
            'harga_default' => $price,
            'kode_akun_pendapatan' => $account,
            'is_active' => true,
        ]);
    }
}
