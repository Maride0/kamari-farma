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

class HistoricalMaterialRevenueCorrectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_audited_material_details_and_payment_credit_change(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        $this->correction()->up();
        $expected = $before;
        foreach ($expected['detail_transaksis'] as &$row) {
            if (in_array((int) $row['id_detail'], [29, 30], true)) {
                $row['kode_akun_pendapatan'] = '417';
            }
        }
        unset($row);
        foreach ($expected['jurnal_entries'] as &$row) {
            if ((int) $row['id'] === 41) {
                $row['kode_akun'] = '417';
                $row['keterangan'] = 'Penjualan Bahan/Alat Medis';
            }
        }
        unset($row);
        // Compare every persisted table, including timestamps, stock, payments,
        // provenance, finalized markers, unrelated transactions and payout rows.
        $this->assertSame($expected, $this->snapshot());
        $journal = DB::table('jurnal_entries')->where('ref_type', 'payment')->where('ref_id', 'PB261006184119VTFWYR')->get();
        $this->assertSame([113 => 249739, 521 => 1761], $journal->where('posisi_dr_cr', 'D')->sortBy('kode_akun')->pluck('nominal', 'kode_akun')->all());
        $this->assertSame([212 => 120000, 412 => 115000, 417 => 16500], $journal->where('posisi_dr_cr', 'K')->sortBy('kode_akun')->pluck('nominal', 'kode_akun')->all());
        $this->assertSame(251500, $journal->where('posisi_dr_cr', 'D')->sum('nominal'));
        $this->assertSame(251500, $journal->where('posisi_dr_cr', 'K')->sum('nominal'));
        $this->assertCount(5, $journal);
        $this->correction()->up();
        $this->assertSame($expected, $this->snapshot());
    }

    public function test_missing_transaction_fails_clearly_without_writes(): void
    {
        $before = $this->snapshot();
        try {
            $this->correction()->up();
            $this->fail('Missing target must abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('transaction is missing', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_journal_write_failure_rolls_back_detail_and_journal_changes(): void
    {
        $this->fixture();
        $before = $this->snapshot();
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'update "jurnal_entries"')) {
                throw new RuntimeException('Simulated journal write failure');
            }
        });
        try {
            $this->correction()->up();
            $this->fail('Write failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated journal write failure', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('unexpectedStructures')]
    public function test_unexpected_structure_fails_without_partial_writes(string $case): void
    {
        $this->fixture();
        match ($case) {
            'total' => DB::table('transaksi_penjualans')->where('id_transaksi', 'TRX-000009')->update(['total' => 251501]),
            'unfinalized' => DB::table('transaksi_penjualans')->where('id_transaksi', 'TRX-000009')->update(['finalized_at' => null]),
            'missing detail' => DB::table('detail_transaksis')->where('id_detail', 30)->delete(),
            'provenance' => DB::table('detail_transaksis')->where('id_detail', 29)->update(['rme_layanan_material_id' => null]),
            'item type' => DB::table('items')->where('id_item', 'ITM001')->update(['tipe_item' => 'obat']),
            'price' => DB::table('detail_transaksis')->where('id_detail', 29)->update(['harga_satuan' => 16000]),
            'custom account' => DB::table('detail_transaksis')->where('id_detail', 29)->update(['kode_akun_pendapatan' => '412']),
            'partial correction' => DB::table('detail_transaksis')->where('id_detail', 29)->update(['kode_akun_pendapatan' => '417']),
            'source qty' => DB::table('rme_layanan_materials')->where('id', 7)->update(['qty' => 2]),
            'missing account' => DB::table('coas')->where('kode_akun', '417')->update(['status' => 'nonaktif']),
            'payment MDR' => DB::table('pembayarans')->where('id_pembayaran', 'PB261006184119VTFWYR')->update(['mdr_amount' => 1762]),
            'journal amount' => DB::table('jurnal_entries')->where('id', 41)->update(['nominal' => 16501]),
            'journal side' => DB::table('jurnal_entries')->where('id', 41)->update(['posisi_dr_cr' => 'D']),
            'extra journal' => DB::table('jurnal_entries')->insert(['id' => 99, 'tgl_jurnal' => '2026-10-06', 'ref_type' => 'payment', 'ref_id' => 'PB261006184119VTFWYR', 'kode_akun' => '411', 'posisi_dr_cr' => 'K', 'nominal' => 16500, 'assignment' => 'TRX-000009']),
        };
        $before = $this->snapshot();
        try {
            $this->correction()->up();
            $this->fail('Unexpected target must abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('TRX-000009 correction aborted:', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public static function unexpectedStructures(): array
    {
        return array_map(fn ($case) => [$case], [
            'total', 'unfinalized', 'missing detail', 'provenance', 'item type', 'price',
            'custom account', 'partial correction', 'source qty', 'missing account', 'payment MDR',
            'journal amount', 'journal side', 'extra journal',
        ]);
    }

    private function correction(): Migration
    {
        return require database_path('corrections/2026_10_12_010000_correct_trx_000009_material_revenue.php');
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
            Item::create(['id_item' => $itemId, 'nama_item' => $name, 'tipe_item' => $id >= 29 ? 'lainnya' : 'jasa', 'harga_default' => $amount, 'stok' => $id >= 29 ? 19 : 0, 'kode_akun_pendapatan' => $id >= 29 ? '417' : '412']);
        }
        DB::table('rme_layanans')->insert(['id' => 2, 'id_rme' => 'RME20260922012223BEXPJZ', 'id_item' => 'JSA002', 'jenis_layanan' => 'tindakan', 'nama_layanan' => 'TINDAKAN: NEBULIZER', 'qty' => 1, 'tarif' => 35000, 'kode_akun_pendapatan_snapshot' => '412']);
        foreach ([29, 30] as $id) {
            [$itemId, $name, $amount, $source, $unit] = $items[$id];
            DB::table('rme_layanan_materials')->insert(['id' => $source, 'rme_layanan_id' => 2, 'id_item' => $itemId, 'nama_item_snapshot' => $name, 'qty' => 1, 'satuan_snapshot' => $unit]);
        }
        foreach (['TRX-000009', 'TRX-000010'] as $trx) {
            DB::table('transaksi_penjualans')->insert(['id_transaksi' => $trx, 'no_transaksi' => $trx, 'id_rme' => 'RME20260922012223BEXPJZ', 'tgl_transaksi' => '2026-10-06', 'subtotal' => 251500, 'total' => 251500, 'diskon' => 0, 'status_pembayaran' => 'paid', 'finalized_at' => '2026-10-06 18:41:19']);
            foreach ($items as $id => [$itemId, $name, $amount, $source, $unit]) {
                DB::table('detail_transaksis')->insert(['id_detail' => $id + ($trx === 'TRX-000010' ? 10 : 0), 'id_transaksi' => $trx, 'id_item' => $itemId, 'nama_item_snapshot' => $name, 'satuan_snapshot' => $unit, 'qty' => 1, 'harga_satuan' => $amount, 'subtotal' => $amount, 'kode_akun_pendapatan' => $id >= 29 ? '411' : '412', 'source' => 'manual', 'rme_layanan_id' => $id === 28 ? 2 : null, 'rme_layanan_material_id' => $id >= 29 ? $source : null, 'stock_factor_snapshot' => $id >= 29 ? 1 : null, 'item_type_snapshot' => $id >= 29 ? 'lainnya' : null, 'billing_resolution' => $id >= 29 ? 'automatic' : null, 'created_at' => '2026-10-06 18:23:36', 'updated_at' => '2026-10-06 18:23:36']);
            }
            $payment = $trx === 'TRX-000009' ? 'PB261006184119VTFWYR' : 'OTHER-PAYMENT';
            DB::table('pembayarans')->insert(['id_pembayaran' => $payment, 'id_transaksi' => $trx, 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 251500, 'net_amount' => 249739, 'fee_mdr' => 1761, 'mdr_amount' => 1761, 'order_id' => $payment.'-ORDER', 'settled_at' => '2026-10-06 18:41:46']);
            foreach ([39 => ['412', 'K', 115000, 'Pendapatan Jasa Konsultasi'], 40 => ['212', 'K', 120000, 'Utang Jasa Dokter'], 41 => ['411', 'K', 16500, 'Penjualan Obat'], 42 => ['113', 'D', 249739, 'Dana QRIS dalam Settlement'], 43 => ['521', 'D', 1761, 'Beban MDR QRIS']] as $id => [$code, $side, $amount, $label]) {
                DB::table('jurnal_entries')->insert(['id' => $id + ($trx === 'TRX-000010' ? 10 : 0), 'tgl_jurnal' => '2026-10-06', 'ref_type' => 'payment', 'ref_id' => $payment, 'assignment' => $trx, 'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => $amount, 'keterangan' => $label, 'created_at' => '2026-10-06 18:41:46', 'updated_at' => '2026-10-06 18:41:46']);
            }
        }
        // An existing lifecycle journal for the target must also remain intact.
        DB::table('jurnal_entries')->insert(['id' => 60, 'tgl_jurnal' => '2026-10-07', 'ref_type' => 'qris_payout', 'ref_id' => 'PB261006184119VTFWYR', 'assignment' => 'TRX-000009', 'kode_akun' => '112', 'posisi_dr_cr' => 'D', 'nominal' => 249739]);
        DB::table('jurnal_entries')->insert(['id' => 61, 'tgl_jurnal' => '2026-10-07', 'ref_type' => 'qris_payout', 'ref_id' => 'PB261006184119VTFWYR', 'assignment' => 'TRX-000009', 'kode_akun' => '113', 'posisi_dr_cr' => 'K', 'nominal' => 249739]);
    }
}
