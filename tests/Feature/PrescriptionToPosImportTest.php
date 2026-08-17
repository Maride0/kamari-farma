<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PrescriptionToPosImportTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_first_import_creates_independent_traceable_rows_for_each_prescription_line(): void
    {
        $fixture = $this->fixtureWithPrescription([2, 3], sameItem: true);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $transaction = TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->firstOrFail();
        $details = DetailTransaksi::where('id_transaksi', $transaction->id_transaksi)
            ->where('source', 'eresep')
            ->orderBy('id_detail')
            ->get();

        $this->assertSame($fixture['eresep']->id_eresep, $transaction->id_eresep);
        $this->assertCount(2, $details);
        $this->assertSame(
            $fixture['prescriptionItems']->pluck('id')->sort()->values()->all(),
            $details->pluck('eresep_item_id')->sort()->values()->all()
        );
        $this->assertSame([2, 3], $details->pluck('qty')->sort()->values()->all());
        $this->assertSame(1, $details->pluck('id_item')->unique()->count());
        $this->assertDatabaseCount('e_resep_items', 2);
    }

    public function test_reselection_preserves_reduced_quantity_price_snapshots_and_original_prescription(): void
    {
        $fixture = $this->fixtureWithPrescription([5]);
        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();
        $originalHeader = $this->prescriptionHeaderSnapshot($fixture['eresep']);
        $originalPrescription = $this->prescriptionSnapshot($fixture['prescriptionItems']->sole());

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.qty', [$transaction->id_transaksi, $detail->id_detail]), ['qty' => 2])
            ->assertRedirect();

        $detail->refresh();
        $detail->nama_item_snapshot = 'Snapshot kasir dipertahankan';
        $detail->harga_satuan = 7777;
        $detail->subtotal = 15554;
        $detail->save();

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $detail->refresh();
        $this->assertSame(2, $detail->qty);
        $this->assertSame(7777, $detail->harga_satuan);
        $this->assertSame(15554, $detail->subtotal);
        $this->assertSame('Snapshot kasir dipertahankan', $detail->nama_item_snapshot);
        $this->assertCount(1, $this->prescriptionDetails($transaction));
        $this->assertSame($originalHeader, $this->prescriptionHeaderSnapshot($fixture['eresep']->refresh()));
        $this->assertPrescriptionUnchanged($fixture['prescriptionItems']->sole(), $originalPrescription);
    }

    public function test_reselection_preserves_cashier_selected_unit_without_mutating_prescription(): void
    {
        $fixture = $this->fixtureWithPrescription([2]);
        $this->addSalesUnits($fixture['item']);
        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();
        $originalPrescription = $this->prescriptionSnapshot($fixture['prescriptionItems']->sole());

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.unit', [$transaction->id_transaksi, $detail->id_detail]), ['satuan' => 'strip'])
            ->assertRedirect();

        $chosenUnit = $detail->refresh()->satuan_snapshot;
        $chosenPrice = $detail->harga_satuan;

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $detail->refresh();
        $this->assertSame('strip', $chosenUnit);
        $this->assertSame($chosenUnit, $detail->satuan_snapshot);
        $this->assertSame($chosenPrice, $detail->harga_satuan);
        $this->assertPrescriptionUnchanged($fixture['prescriptionItems']->sole(), $originalPrescription);
    }

    public function test_removed_prescription_detail_is_not_recreated_on_reselection(): void
    {
        $fixture = $this->fixtureWithPrescription([4]);
        $transaction = $this->selectRme($fixture);
        $detail = $this->prescriptionDetails($transaction)->sole();
        $originalPrescription = $this->prescriptionSnapshot($fixture['prescriptionItems']->sole());

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.items.remove', [$transaction->id_transaksi, $detail->id_detail]))
            ->assertRedirect();

        $this->assertDatabaseMissing('detail_transaksis', ['id_detail' => $detail->id_detail]);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $this->assertCount(0, $this->prescriptionDetails($transaction));
        $this->assertPrescriptionUnchanged($fixture['prescriptionItems']->sole(), $originalPrescription);
    }

    public function test_existing_transaction_with_prescription_marker_is_left_unchanged(): void
    {
        $fixture = $this->fixtureWithPrescription([6]);
        $prescriptionItem = $fixture['prescriptionItems']->sole();
        $transaction = $this->transaction($fixture, $fixture['eresep']->id_eresep);
        $detail = DetailTransaksi::create([
            'id_transaksi' => $transaction->id_transaksi,
            'id_item' => $fixture['item']->id_item,
            'eresep_item_id' => null,
            'nama_item_snapshot' => 'Legacy snapshot',
            'satuan_snapshot' => 'legacy-unit',
            'qty' => 1,
            'harga_satuan' => 321,
            'subtotal' => 321,
            'kode_akun_pendapatan' => $fixture['item']->kode_akun_pendapatan,
            'source' => 'eresep',
        ]);
        $originalPrescription = $this->prescriptionSnapshot($prescriptionItem);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $detail->refresh();
        $this->assertSame(1, $detail->qty);
        $this->assertSame('legacy-unit', $detail->satuan_snapshot);
        $this->assertSame(321, $detail->harga_satuan);
        $this->assertSame('Legacy snapshot', $detail->nama_item_snapshot);
        $this->assertCount(1, $this->prescriptionDetails($transaction));
        $this->assertPrescriptionUnchanged($prescriptionItem, $originalPrescription);
    }

    public function test_partial_import_failure_rolls_back_all_prescription_details_and_marker_then_can_retry(): void
    {
        $fixture = $this->fixtureWithPrescription([2, 20]);
        $fixture['items']->last()->update(['stok' => 5]);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $transaction = TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->firstOrFail();
        $this->assertNull($transaction->id_eresep);
        $this->assertCount(0, $this->prescriptionDetails($transaction));

        $fixture['items']->last()->update(['stok' => 100]);

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $this->assertSame($fixture['eresep']->id_eresep, $transaction->refresh()->id_eresep);
        $this->assertCount(2, $this->prescriptionDetails($transaction));

        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        $this->assertCount(2, $this->prescriptionDetails($transaction));
    }

    public function test_service_attachment_is_atomic_one_time_and_never_mutates_original_prescription(): void
    {
        $fixture = $this->fixtureWithPrescription([2, 3]);
        $transaction = $this->transaction($fixture);
        $service = app(PosCartService::class);
        $originalHeader = $this->prescriptionHeaderSnapshot($fixture['eresep']);
        $original = $fixture['prescriptionItems']
            ->mapWithKeys(fn (EResepItem $item) => [$item->id => $this->prescriptionSnapshot($item)])
            ->all();

        try {
            $service->attachEresep($transaction, $fixture['eresep']->id_eresep, [
                $fixture['prescriptionItems']->first()->id,
                999999,
            ]);
            $this->fail('Incomplete prescription selection should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Sebagian item e-Resep tidak ditemukan.', $exception->getMessage());
        }

        $this->assertNull($transaction->refresh()->id_eresep);
        $this->assertCount(0, $this->prescriptionDetails($transaction));

        $added = $service->attachEresep(
            $transaction,
            $fixture['eresep']->id_eresep,
            $fixture['prescriptionItems']->pluck('id')->all()
        );
        $this->assertSame(2, $added);
        $this->assertSame($fixture['eresep']->id_eresep, $transaction->refresh()->id_eresep);
        $this->assertCount(2, $this->prescriptionDetails($transaction));

        $this->assertSame(0, $service->attachEresep(
            $transaction,
            $fixture['eresep']->id_eresep,
            $fixture['prescriptionItems']->pluck('id')->all()
        ));
        $this->assertCount(2, $this->prescriptionDetails($transaction));

        foreach ($fixture['prescriptionItems'] as $prescriptionItem) {
            $this->assertPrescriptionUnchanged($prescriptionItem, $original[$prescriptionItem->id]);
        }
        $this->assertSame($originalHeader, $this->prescriptionHeaderSnapshot($fixture['eresep']->refresh()));
    }

    private function fixtureWithPrescription(array $quantities, bool $sameItem = false): array
    {
        $this->account('REV-DRUG');
        $this->account('REV-SERVICE');
        $this->item('JSA001', 'Jasa Pemeriksaan', 'jasa', 100000, 999, 'REV-SERVICE');

        $cashier = $this->cashier();
        $doctor = $this->doctor();
        $patient = $this->patient();
        $rme = Rme::create([
            'id_rme' => 'RME-'.$this->nextId(),
            'id_pasien' => $patient->id_pasien,
            'id_dokter' => $doctor->id_dokter,
            'tgl_kunjungan' => now()->toDateString(),
            'keluhan' => 'Keluhan pasien',
            'diagnosis_text' => 'Diagnosis dokter',
            'status_rme' => Rme::STATUS_FINAL,
        ]);
        $eresep = new EResep([
            'id_eresep' => 'ER-'.$this->nextId(),
            'id_rme' => $rme->id_rme,
            'id_pasien' => $patient->id_pasien,
            'tgl_eresep' => now()->toDateString(),
        ]);
        $eresep->status_eresep = 'final';
        $eresep->source = 'internal';
        $eresep->save();

        $sharedItem = $sameItem
            ? $this->item('DRUG-'.$this->nextId(), 'Obat bersama', 'obat', 1000, 100, 'REV-DRUG')
            : null;
        $items = collect();
        $prescriptionItems = collect();
        foreach ($quantities as $quantity) {
            $item = $sharedItem ?: $this->item(
                'DRUG-'.$this->nextId(),
                'Obat '.$this->sequence,
                'obat',
                1000,
                100,
                'REV-DRUG'
            );
            $items->push($item);
            $prescriptionItems->push(EResepItem::create([
                'id_eresep' => $eresep->id_eresep,
                'id_item' => $item->id_item,
                'nama_item_snapshot' => 'Resep '.$item->nama_item,
                'qty' => $quantity,
                'dosis' => '1x sehari',
                'aturan_pakai' => 'Sesudah makan',
                'catatan_item' => 'Catatan dokter',
            ]));
        }

        return compact('cashier', 'doctor', 'patient', 'rme', 'eresep', 'items', 'prescriptionItems') + [
            'item' => $items->first(),
        ];
    }

    private function selectRme(array $fixture): TransaksiPenjualan
    {
        $this->actingAs($fixture['cashier']->user)
            ->post(route('kasir.pos.transaksi.create'), ['id_rme' => $fixture['rme']->id_rme])
            ->assertRedirect();

        return TransaksiPenjualan::where('id_rme', $fixture['rme']->id_rme)->firstOrFail();
    }

    private function transaction(array $fixture, ?string $eresepId = null): TransaksiPenjualan
    {
        $id = 'TRX-'.$this->nextId();

        return TransaksiPenjualan::create([
            'id_transaksi' => $id,
            'no_transaksi' => $id,
            'id_pasien' => $fixture['patient']->id_pasien,
            'id_dokter' => $fixture['doctor']->id_dokter,
            'id_kasir' => $fixture['cashier']->id_kasir,
            'id_rme' => $fixture['rme']->id_rme,
            'id_eresep' => $eresepId,
            'tgl_transaksi' => now()->toDateString(),
            'status_pembayaran' => 'unpaid',
        ]);
    }

    private function prescriptionDetails(TransaksiPenjualan $transaction)
    {
        return DetailTransaksi::where('id_transaksi', $transaction->id_transaksi)
            ->where('source', 'eresep')
            ->orderBy('id_detail')
            ->get();
    }

    private function prescriptionSnapshot(EResepItem $item): array
    {
        return $item->only([
            'id_eresep',
            'id_item',
            'nama_item_snapshot',
            'qty',
            'dosis',
            'aturan_pakai',
            'catatan_item',
        ]);
    }

    private function prescriptionHeaderSnapshot(EResep $eresep): array
    {
        $snapshot = $eresep->only([
            'id_rme',
            'id_pasien',
            'tgl_eresep',
            'catatan',
            'status_eresep',
            'source',
            'diagnosis_text',
            'notes',
        ]);
        $snapshot['tgl_eresep'] = $eresep->tgl_eresep?->toDateString();

        return $snapshot;
    }

    private function assertPrescriptionUnchanged(EResepItem $item, array $snapshot): void
    {
        $this->assertSame($snapshot, $item->refresh()->only(array_keys($snapshot)));
    }

    private function addSalesUnits(Item $item): void
    {
        $tablet = Satuan::create(['kode' => 'tablet', 'nama' => 'Tablet']);
        $strip = Satuan::create(['kode' => 'strip', 'nama' => 'Strip']);
        ItemUnit::create([
            'id_item' => $item->id_item,
            'satuan_id' => $tablet->id,
            'factor_to_base' => 1,
            'is_default' => true,
        ]);
        ItemUnit::create([
            'id_item' => $item->id_item,
            'satuan_id' => $strip->id,
            'factor_to_base' => 10,
            'is_default' => false,
        ]);
    }

    private function account(string $code): Coa
    {
        return Coa::firstOrCreate(['kode_akun' => $code], [
            'nama_akun' => $code,
            'tipe' => 'revenue',
        ]);
    }

    private function item(string $id, string $name, string $type, int $price, int $stock, string $account): Item
    {
        return Item::create([
            'id_item' => $id,
            'nama_item' => $name,
            'tipe_item' => $type,
            'satuan' => $type === 'jasa' ? 'layanan' : 'tablet',
            'harga_default' => $price,
            'stok' => $stock,
            'kode_akun_pendapatan' => $account,
            'is_active' => true,
        ]);
    }

    private function cashier(): Kasir
    {
        return Kasir::create([
            'id_kasir' => 'KS-'.$this->nextId(),
            'user_id' => $this->user('kasir')->id,
            'shift_jaga' => 1,
        ]);
    }

    private function doctor(): Dokter
    {
        return Dokter::create([
            'id_dokter' => 'DR-'.$this->nextId(),
            'user_id' => $this->user('dokter')->id,
            'spesialisasi' => 'umum',
        ]);
    }

    private function patient(): Pasien
    {
        $id = $this->nextId();

        return Pasien::create([
            'id_pasien' => 'PSN-'.$id,
            'no_rm' => 'RM-'.$id,
            'nama_pasien' => 'Pasien '.$id,
            'tgl_lahir' => '1990-01-01',
            'jenis_kelamin' => 'L',
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
        ]);
    }

    private function nextId(): string
    {
        return str_pad((string) ++$this->sequence, 4, '0', STR_PAD_LEFT);
    }
}
