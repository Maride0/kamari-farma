<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use Database\Seeders\CoaSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class HistoricalTreatmentRevenueCorrectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_treatment_detail_and_consultation_credit_change_with_one_new_credit(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->correction()->up();
        $entries = $this->paymentEntries();
        $inserted = $entries->firstWhere('kode_akun', '418');
        $this->assertNotNull($inserted);
        $this->assertNotContains($inserted->id, array_column($before['jurnal_entries'], 'id'));
        $expected = $before;
        foreach ($expected['detail_transaksis'] as &$row) {
            if ((int) $row['id_detail'] === 28) {
                $row['kode_akun_pendapatan'] = '418';
            }
        }
        unset($row);
        $new = collect($before['jurnal_entries'])->firstWhere('id', 39);
        $new['id'] = $inserted->id;
        $new['kode_akun'] = '418';
        $new['nominal'] = 35000;
        $new['keterangan'] = 'Pendapatan Tindakan Medis';
        foreach ($expected['jurnal_entries'] as &$row) {
            if ((int) $row['id'] === 39) {
                $row['nominal'] = 80000;
            }
        }
        unset($row);
        $expected['jurnal_entries'][] = $new;
        // Exact comparison of every table proves all other fields/timestamps,
        // TRX-000010, Items, COA, RME, materials, stock, payments and payout stay intact.
        $this->assertSame($expected, $this->snapshot());
        $this->assertSame([27 => '412', 28 => '418', 29 => '417', 30 => '417'],
            DB::table('detail_transaksis')->where('id_transaksi', 'TRX-000009')->orderBy('id_detail')->pluck('kode_akun_pendapatan', 'id_detail')->all());
        $this->assertSame([113 => 249739, 521 => 1761], $entries->where('posisi_dr_cr', 'D')->sortBy('kode_akun')->pluck('nominal', 'kode_akun')->all());
        $this->assertSame([212 => 120000, 412 => 80000, 417 => 16500, 418 => 35000], $entries->where('posisi_dr_cr', 'K')->sortBy('kode_akun')->pluck('nominal', 'kode_akun')->all());
        $this->assertSame(251500, $entries->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(251500, $entries->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertSame(251500, DB::table('transaksi_penjualans')->where('id_transaksi', 'TRX-000009')->value('total'));
        $this->assertCount(6, $entries);
        $this->assertSame(1, $entries->where('kode_akun', '418')->count());
        $this->correction()->up();
        $this->assertSame($expected, $this->snapshot());
        $this->assertSame(1, $this->paymentEntries()->where('kode_akun', '418')->count());
    }

    public function test_missing_transaction_aborts_without_writes(): void
    {
        $this->assertAbortsUnchanged();
    }

    public function test_insert_failure_rolls_back_the_detail_credit_reduction_and_insert(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'insert into "jurnal_entries"')) {
                throw new RuntimeException('Simulated treatment credit insertion failure');
            }
        });
        try {
            $this->correction()->up();
            $this->fail('Insertion failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated treatment credit insertion failure', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('unexpectedStructures')]
    public function test_unexpected_or_partial_structure_aborts_without_writes(string $case): void
    {
        $this->fixture();
        match ($case) {
            'total' => DB::table('transaksi_penjualans')->where('id_transaksi', 'TRX-000009')->update(['total' => 251501]),
            'unfinalized' => DB::table('transaksi_penjualans')->where('id_transaksi', 'TRX-000009')->update(['finalized_at' => null]),
            'missing detail' => DB::table('detail_transaksis')->where('id_detail', 28)->delete(),
            'treatment provenance' => DB::table('detail_transaksis')->where('id_detail', 28)->update(['rme_layanan_id' => null]),
            'item type' => DB::table('items')->where('id_item', 'JSA002')->update(['tipe_item' => 'obat']),
            'price' => DB::table('detail_transaksis')->where('id_detail', 28)->update(['harga_satuan' => 36000]),
            'custom detail account' => DB::table('detail_transaksis')->where('id_detail', 28)->update(['kode_akun_pendapatan' => '413']),
            'material detail reverted' => DB::table('detail_transaksis')->where('id_detail', 29)->update(['kode_akun_pendapatan' => '411']),
            'material journal reverted' => DB::table('jurnal_entries')->where('id', 41)->update(['kode_akun' => '411']),
            'source qty' => DB::table('rme_layanans')->where('id', 2)->update(['qty' => 2]),
            'source account' => DB::table('rme_layanans')->where('id', 2)->update(['kode_akun_pendapatan_snapshot' => '418']),
            'invalid account' => DB::table('coas')->where('kode_akun', '418')->update(['status' => 'nonaktif']),
            'payment MDR' => DB::table('pembayarans')->where('id_pembayaran', 'PB261006184119VTFWYR')->update(['mdr_amount' => 1762]),
            'doctor credit' => DB::table('jurnal_entries')->where('id', 40)->update(['nominal' => 120001]),
            'detail already changed' => DB::table('detail_transaksis')->where('id_detail', 28)->update(['kode_akun_pendapatan' => '418']),
            'consultation already reduced' => DB::table('jurnal_entries')->where('id', 39)->update(['nominal' => 80000]),
            'credit already inserted' => $this->insertTreatmentCredit(),
            'extra existing journal' => DB::table('jurnal_entries')->insert(['id' => 99, 'tgl_jurnal' => '2026-10-06', 'ref_type' => 'payment', 'ref_id' => 'PB261006184119VTFWYR', 'kode_akun' => '412', 'posisi_dr_cr' => 'K', 'nominal' => 1000, 'assignment' => 'TRX-000009']),
        };
        $this->assertAbortsUnchanged();
    }

    #[DataProvider('invalidCorrectedStates')]
    public function test_inconsistent_already_corrected_state_is_rejected(string $case): void
    {
        $this->fixture();
        $this->correction()->up();
        match ($case) {
            'duplicate' => $this->insertTreatmentCredit(),
            'amount' => DB::table('jurnal_entries')->where('ref_id', 'PB261006184119VTFWYR')->where('kode_akun', '418')->update(['nominal' => 34999]),
            'side' => DB::table('jurnal_entries')->where('ref_id', 'PB261006184119VTFWYR')->where('kode_akun', '418')->update(['posisi_dr_cr' => 'D']),
            'description' => DB::table('jurnal_entries')->where('ref_id', 'PB261006184119VTFWYR')->where('kode_akun', '418')->update(['keterangan' => 'Wrong description']),
            'posting metadata' => DB::table('jurnal_entries')->where('ref_id', 'PB261006184119VTFWYR')->where('kode_akun', '418')->update(['tgl_jurnal' => '2026-10-12']),
            'consultation amount' => DB::table('jurnal_entries')->where('id', 39)->update(['nominal' => 115000]),
            'detail reverted' => DB::table('detail_transaksis')->where('id_detail', 28)->update(['kode_akun_pendapatan' => '412']),
        };
        $this->assertAbortsUnchanged();
    }

    public static function unexpectedStructures(): array
    {
        return array_map(fn ($case) => [$case], [
            'total', 'unfinalized', 'missing detail', 'treatment provenance', 'item type', 'price',
            'custom detail account', 'material detail reverted', 'material journal reverted', 'source qty',
            'source account', 'invalid account', 'payment MDR', 'doctor credit', 'detail already changed',
            'consultation already reduced', 'credit already inserted', 'extra existing journal',
        ]);
    }

    public static function invalidCorrectedStates(): array
    {
        return array_map(fn ($case) => [$case], ['duplicate', 'amount', 'side', 'description', 'posting metadata', 'consultation amount', 'detail reverted']);
    }

    private function assertAbortsUnchanged(): void
    {
        $before = $this->snapshot();
        try {
            $this->correction()->up();
            $this->fail('Unexpected target must abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('TRX-000009 treatment correction aborted:', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    private function insertTreatmentCredit(): void
    {
        $entry = (array) DB::table('jurnal_entries')->where('id', 39)->first();
        unset($entry['id']);
        $entry['kode_akun'] = '418';
        $entry['keterangan'] = 'Pendapatan Tindakan Medis';
        $entry['nominal'] = 35000;
        DB::table('jurnal_entries')->insert($entry);
    }

    private function correction(): Migration
    {
        return require database_path('corrections/2026_10_12_030000_correct_trx_000009_treatment_revenue.php');
    }

    private function paymentEntries(): \Illuminate\Support\Collection
    {
        return DB::table('jurnal_entries')->where('ref_type', 'payment')->where('ref_id', 'PB261006184119VTFWYR')->orderBy('id')->get();
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (Schema::getTables() as $definition) {
            $table = $definition['name'];
            $snapshot[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
        }
        return $snapshot;
    }

    private function fixture(): void
    {
        (new CoaSeeder())->run();
        Pasien::create(['id_pasien' => 'PSN001', 'no_rm' => 'RM001', 'nama_pasien' => 'Audit patient', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        Rme::create(['id_rme' => 'RME20260922012223BEXPJZ', 'id_pasien' => 'PSN001', 'tgl_kunjungan' => '2026-10-06', 'status_rme' => 'final']);
        $items = [
            27 => ['JSA001', 'KONSULTASI DOKTER', 200000, null, null],
            28 => ['JSA002', 'TINDAKAN: NEBULIZER', 35000, 2, 'layanan'],
            29 => ['ITM001', 'Masker Nebulizer Dewasa', 15000, 7, 'pcs'],
            30 => ['ITM004', 'Sarung Tangan Medis', 1500, 8, 'pasang'],
        ];
        foreach ($items as $id => [$itemId, $name, $amount, $source, $unit]) {
            Item::create(['id_item' => $itemId, 'nama_item' => $name, 'tipe_item' => $id >= 29 ? 'lainnya' : 'jasa', 'harga_default' => $amount, 'stok' => $id >= 29 ? 19 : 0, 'kode_akun_pendapatan' => $id >= 29 ? '417' : ($id === 28 ? '418' : '412')]);
        }
        DB::table('rme_layanans')->insert(['id' => 2, 'id_rme' => 'RME20260922012223BEXPJZ', 'id_item' => 'JSA002', 'jenis_layanan' => 'tindakan', 'nama_layanan' => 'TINDAKAN: NEBULIZER', 'qty' => 1, 'tarif' => 35000, 'kode_akun_pendapatan_snapshot' => '412']);
        foreach ([29, 30] as $id) {
            [$itemId, $name, $amount, $source, $unit] = $items[$id];
            DB::table('rme_layanan_materials')->insert(['id' => $source, 'rme_layanan_id' => 2, 'id_item' => $itemId, 'nama_item_snapshot' => $name, 'qty' => 1, 'satuan_snapshot' => $unit]);
        }
        foreach (['TRX-000009', 'TRX-000010'] as $trx) {
            DB::table('transaksi_penjualans')->insert(['id_transaksi' => $trx, 'no_transaksi' => $trx, 'id_rme' => 'RME20260922012223BEXPJZ', 'tgl_transaksi' => '2026-10-06', 'subtotal' => 251500, 'total' => 251500, 'diskon' => 0, 'status_pembayaran' => 'paid', 'finalized_at' => '2026-10-06 18:41:19']);
            foreach ($items as $id => [$itemId, $name, $amount, $source, $unit]) {
                DB::table('detail_transaksis')->insert(['id_detail' => $id + ($trx === 'TRX-000010' ? 10 : 0), 'id_transaksi' => $trx, 'id_item' => $itemId, 'nama_item_snapshot' => $name, 'satuan_snapshot' => $unit, 'qty' => 1, 'harga_satuan' => $amount, 'subtotal' => $amount, 'kode_akun_pendapatan' => $id >= 29 ? '417' : '412', 'source' => 'manual', 'rme_layanan_id' => $id === 28 ? 2 : null, 'rme_layanan_material_id' => $id >= 29 ? $source : null, 'stock_factor_snapshot' => $id >= 29 ? 1 : null, 'item_type_snapshot' => $id >= 29 ? 'lainnya' : null, 'billing_resolution' => $id >= 29 ? 'automatic' : null, 'created_at' => '2026-10-06 18:23:36', 'updated_at' => '2026-10-06 18:23:36']);
            }
            $payment = $trx === 'TRX-000009' ? 'PB261006184119VTFWYR' : 'OTHER-PAYMENT';
            DB::table('pembayarans')->insert(['id_pembayaran' => $payment, 'id_transaksi' => $trx, 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 251500, 'net_amount' => 249739, 'fee_mdr' => 1761, 'mdr_amount' => 1761, 'order_id' => $payment.'-ORDER', 'settled_at' => '2026-10-06 18:41:46']);
            foreach ([39 => ['412', 'K', 115000, 'Pendapatan Jasa Konsultasi'], 40 => ['212', 'K', 120000, 'Utang Jasa Dokter'], 41 => ['417', 'K', 16500, 'Penjualan Bahan/Alat Medis'], 42 => ['113', 'D', 249739, 'Dana QRIS dalam Settlement'], 43 => ['521', 'D', 1761, 'Beban MDR QRIS']] as $id => [$code, $side, $amount, $label]) {
                DB::table('jurnal_entries')->insert(['id' => $id + ($trx === 'TRX-000010' ? 10 : 0), 'tgl_jurnal' => '2026-10-06', 'ref_type' => 'payment', 'ref_id' => $payment, 'assignment' => $trx, 'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'keterangan' => $label, 'created_at' => '2026-10-06 18:41:46', 'updated_at' => '2026-10-06 18:41:46']);
            }
        }
        DB::table('jurnal_entries')->insert(['id' => 62, 'tgl_jurnal' => '2026-10-07', 'ref_type' => 'payment', 'ref_id' => 'OTHER-PAYMENT', 'assignment' => 'TRX-000010', 'kode_akun' => '418', 'posisi_dr_cr' => 'K', 'nominal' => 35000, 'keterangan' => 'Pendapatan Tindakan Medis']);
        // An existing lifecycle journal for the target must also remain intact.
        DB::table('jurnal_entries')->insert(['id' => 60, 'tgl_jurnal' => '2026-10-07', 'ref_type' => 'qris_payout', 'ref_id' => 'PB261006184119VTFWYR', 'assignment' => 'TRX-000009', 'kode_akun' => '112', 'posisi_dr_cr' => 'D', 'nominal' => 249739]);
        DB::table('jurnal_entries')->insert(['id' => 61, 'tgl_jurnal' => '2026-10-07', 'ref_type' => 'qris_payout', 'ref_id' => 'PB261006184119VTFWYR', 'assignment' => 'TRX-000009', 'kode_akun' => '113', 'posisi_dr_cr' => 'K', 'nominal' => 249739]);
    }
}
