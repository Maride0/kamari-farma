<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Pembayaran;
use App\Models\PrescriptionPickupQueue;
use App\Models\Satuan;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\Kasir\PosCartService;
use App\Services\Kasir\RacikanIngredientImportService;
use App\Services\Kasir\RacikanPosComponentService;
use App\Services\MidtransWebhookService;
use App\Services\PaymentService;
use App\Services\TransaksiPostingService;
use Database\Seeders\RacikanPosMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RacikanPharmacyQueueTest extends TestCase
{
    use RefreshDatabase;

    private TransaksiPenjualan $trx;

    private EResep $prescription;

    private Item $medicine;

    private Item $packaging;

    private ItemUnit $sheet;

    private EResepRacikan $group;

    private EResepRacikanIngredient $ingredient;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['111' => 'Kas / Bank', '411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi',
            '414' => 'Potongan Penjualan', '212' => 'Utang Jasa Dokter', '511' => 'Beban Komisi Dokter',
            '213' => 'PPN Keluaran', '113' => 'Dana QRIS dalam Settlement', '521' => 'Beban MDR QRIS'] as $code => $name) {
            Coa::firstOrCreate(['kode_akun' => (string) $code], ['nama_akun' => $name, 'tipe' => 'pendapatan']);
        }
        $this->seed(RacikanPosMasterSeeder::class);
        Item::findOrFail('JSA_RACIK')->update(['harga_default' => 5000, 'stok' => 123]);
        $this->packaging = Item::findOrFail('ITM_PERKAMEN');
        $this->packaging->update(['harga_default' => 200, 'stok' => 1000]);
        $this->sheet = $this->packaging->itemUnits()->firstOrFail();
        $user = User::factory()->create(['role' => 'kasir', 'status' => 'active', 'email_verified_at' => now()]);
        Kasir::create(['id_kasir' => 'KS-R3', 'user_id' => $user->id, 'shift_jaga' => 1]);
        $this->actingAs($user);
        Pasien::create(['id_pasien' => 'PS-R3', 'no_rm' => 'RM-R3', 'nama_pasien' => 'Racikan patient',
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $this->trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-R3', 'no_transaksi' => 'TRX-R3',
            'id_kasir' => 'KS-R3', 'tgl_transaksi' => today(), 'subtotal' => 0, 'diskon' => 0, 'total' => 0]);
        $this->prescription = EResep::create(['id_eresep' => 'ER-R3', 'id_pasien' => 'PS-R3', 'tgl_eresep' => today()]);
        $this->prescription->forceFill(['source' => 'external', 'status_eresep' => 'final'])->save();
        $this->medicine = Item::create(['id_item' => 'OB-R3', 'nama_item' => 'Paracetamol', 'tipe_item' => 'obat',
            'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 1000, 'kode_akun_pendapatan' => '411', 'is_active' => true]);
        $this->unit($this->medicine, 'tablet', 1, true);
        $this->group = $this->group('RAC-A');
        $this->ingredient = $this->group->ingredients()->firstOrFail();
    }

    private function purchase(bool $packaging = true): void
    {
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3');
        foreach ($this->trx->racikanPosGroups()->where('is_removed', false)->get() as $state) {
            app(RacikanPosComponentService::class)->resolvePackaging($this->trx, $state->e_resep_racikan_id,
                $packaging ? ['mode' => 'manual', 'id_item' => 'ITM_PERKAMEN', 'item_unit_id' => $this->sheet->id, 'qty' => 10] : ['mode' => 'none']);
        }
    }

    private function paid(): PrescriptionPickupQueue
    {
        app(PaymentService::class)->payCash($this->trx->id_transaksi);

        return PrescriptionPickupQueue::sole();
    }

    private function page(PrescriptionPickupQueue $queue)
    {
        return $this->actingAs(User::factory()->create(['role' => 'apoteker', 'status' => 'active']))
            ->get(route('apoteker.queue.show', $queue))->assertOk();
    }

    public function test_cash_racikan_only_queue_is_paid_finalized_idempotent_and_correctly_linked(): void
    {
        $this->purchase();
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
        $queue = $this->paid();
        app(PaymentService::class)->payCash($this->trx->id_transaksi);
        $this->assertDatabaseCount('prescription_pickup_queues', 1);
        $this->assertSame('TRX-R3', $queue->id_transaksi);
        $this->assertSame('ER-R3', $queue->id_eresep);
        $this->assertNotNull($this->trx->refresh()->finalized_at);
        $this->assertSame('final', $queue->transaksi->eResep->status_eresep);
    }

    public function test_multiple_groups_and_same_item_are_separate_in_one_queue(): void
    {
        $this->group('RAC-B');
        $this->purchase();
        $queue = $this->paid();
        $this->page($queue)->assertSee('Racikan: Puyer RAC-A')->assertSee('Racikan: Puyer RAC-B');
        $this->assertDatabaseCount('prescription_pickup_queues', 1);
        $this->assertCount(2, app(\App\Services\PharmacyPickupQueueService::class)->purchasedDetails($this->trx->refresh()));
    }

    public function test_mixed_ordinary_and_racikan_purchase_stays_separate(): void
    {
        $ordinary = EResepItem::create(['id_eresep' => 'ER-R3', 'id_item' => 'OB-R3', 'qty' => 2, 'aturan_pakai' => 'Ordinary instruction']);
        app(PosCartService::class)->attachEresep($this->trx, 'ER-R3', [$ordinary->id]);
        $this->purchase();
        $queue = $this->paid();
        $this->page($queue)->assertSee('Obat Resep Non-Racikan')->assertSee('Ordinary instruction')->assertSee('Racikan: Puyer RAC-A');
        $this->assertDatabaseCount('prescription_pickup_queues', 1);
        $this->assertCount(2, app(\App\Services\PharmacyPickupQueueService::class)->purchasedDetails($this->trx->refresh()));
    }

    public function test_clinical_and_purchased_amounts_and_instructions_are_distinct(): void
    {
        $this->ingredient->update(['qty' => '1.5', 'catatan_item' => 'Ingredient note']);
        $this->group->update(['qty_hasil' => 3, 'catatan' => 'Group note']);
        $this->purchase();
        $this->page($this->paid())->assertSee('Komposisi per bungkus: 1.5 tablet')
            ->assertSee('Hasil: 3 bungkus')->assertSee('Total kebutuhan klinis: 4.5 tablet')
            ->assertSee('Jumlah dibeli/disiapkan: 5 tablet')->assertSee('3 kali sehari')
            ->assertSee('Ingredient note')->assertSee('Group note');
        $this->assertSame('1.500', $this->ingredient->refresh()->qty);
    }

    public function test_manual_mg_usage_is_not_converted_to_tablets(): void
    {
        $this->ingredient->update(['qty' => 250, 'satuan_snapshot' => 'mg']);
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3', [
            $this->ingredient->id => ['item_unit_id' => $this->medicine->itemUnits()->sole()->id, 'qty' => 5],
        ]);
        app(RacikanPosComponentService::class)->resolvePackaging($this->trx, 'RAC-A', ['mode' => 'none']);
        $this->page($this->paid())->assertSee('250 mg')->assertSee('Total kebutuhan klinis: 2500 mg')
            ->assertSee('Jumlah dibeli/disiapkan: 5 tablet')->assertSee('Resolusi penjualan: manual')
            ->assertDontSee('Total kebutuhan klinis: 2500 tablet');
    }

    public function test_packaging_is_read_only_non_medicine_and_fee_shown_once(): void
    {
        $this->purchase();
        $html = $this->page($this->paid())->assertSee('Kemasan (bahan non-obat)')->assertSee('Kertas Perkamen — 10 lembar')
            ->assertDontSee('kode_akun')->assertDontSee('stock_factor')->getContent();
        $this->assertSame(1, substr_count($html, 'Jasa racik tercatat'));
        $this->assertStringNotContainsString('Resolusi penjualan: manual', $html);
    }

    public function test_explicit_no_packaging_note_and_unpurchased_groups_are_not_work(): void
    {
        $this->group('RAC-B');
        $this->purchase(false);
        app(RacikanPosComponentService::class)->removeGroup($this->trx, 'RAC-B');
        $this->page($this->paid())->assertSee('Bahan kemasan tambahan: tidak diperlukan')->assertDontSee('Puyer RAC-B');
    }

    #[DataProvider('nonMedicineCases')]
    public function test_nonprescription_or_nonmedicine_details_do_not_qualify(string $case): void
    {
        $this->purchase();
        if ($case === 'packaging') {
            $this->trx->detailTransaksis()->where('racikan_component_type', '!=', 'packaging')->delete();
        } elseif ($case === 'fee') {
            $this->trx->detailTransaksis()->where('racikan_component_type', '!=', 'fee')->delete();
        } elseif ($case === 'packaging and fee') {
            $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->delete();
        } else {
            $this->trx->detailTransaksis()->delete();
            if ($case === 'manual') {
                DetailTransaksi::create(['id_transaksi' => 'TRX-R3', 'id_item' => 'OB-R3', 'source' => 'manual', 'kode_akun_pendapatan' => '411', 'qty' => 1, 'harga_satuan' => 1000, 'subtotal' => 1000]);
            }
        }
        $this->trx->forceFill(['finalized_at' => now(), 'status_pembayaran' => 'paid'])->save();
        Pembayaran::create(['id_pembayaran' => 'P4', 'id_transaksi' => 'TRX-R3', 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 1000]);
        $this->assertFalse(app(\App\Services\PharmacyPickupQueueService::class)->qualifies($this->trx->fresh()));
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
    }

    public static function nonMedicineCases(): array
    {
        return array_map(fn ($v) => [$v], ['packaging', 'fee', 'packaging and fee', 'clinical only', 'manual']);
    }

    public function test_unpaid_and_pending_qris_do_not_qualify(): void
    {
        $this->purchase();
        app(TransaksiPostingService::class)->finalize($this->trx);
        $service = app(\App\Services\PharmacyPickupQueueService::class);
        $this->assertFalse($service->qualifies($this->trx->fresh()));
        Pembayaran::create(['id_pembayaran' => 'P4', 'id_transaksi' => 'TRX-R3', 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 12000]);
        $this->trx->update(['status_pembayaran' => 'pending']);
        $this->assertFalse($service->qualifies($this->trx->fresh()));
        $this->assertDatabaseCount('prescription_pickup_queues', 0);
    }

    public function test_qris_success_duplicate_callback_and_recovery_share_one_queue(): void
    {
        $this->purchase();
        app(TransaksiPostingService::class)->finalize($this->trx);
        Pembayaran::create(['id_pembayaran' => 'P4', 'id_transaksi' => 'TRX-R3', 'order_id' => 'O4', 'metode_pembayaran' => 'qris', 'status_pembayaran' => 'unpaid', 'gross_amount' => 12000, 'net_amount' => 12000]);
        $payload = ['order_id' => 'O4', 'transaction_status' => 'settlement', 'gross_amount' => '12000', 'transaction_id' => 'M4'];
        app(MidtransWebhookService::class)->handle($payload);
        $first = PrescriptionPickupQueue::sole()->id_queue;
        app(MidtransWebhookService::class)->handle($payload);
        app(PaymentService::class)->syncQrisStatus('TRX-R3');
        $this->assertSame($first, PrescriptionPickupQueue::sole()->id_queue);
        PrescriptionPickupQueue::sole()->delete();
        app(PaymentService::class)->syncQrisStatus('TRX-R3');
        app(PaymentService::class)->syncQrisStatus('TRX-R3');
        $this->assertDatabaseCount('prescription_pickup_queues', 1);
        $this->assertSame(995, $this->medicine->refresh()->stok);
    }

    public function test_pharmacist_can_advance_one_shared_status_through_all_steps(): void
    {
        $this->purchase();
        $queue = $this->paid();
        $actor = User::factory()->create(['role' => 'apoteker', 'status' => 'active']);
        foreach (['preparing', 'ready', 'completed'] as $status) {
            $this->actingAs($actor)->post(route('apoteker.queue.transition', $queue), ['status' => $status])->assertRedirect();
            $this->assertSame($status, $queue->refresh()->status);
        }
        $this->assertSame($actor->id, $queue->completed_by);
    }

    #[DataProvider('corruptions')]
    public function test_invalid_queue_is_bounded_and_server_side_transition_rejected(string $corruption): void
    {
        $this->purchase();
        $queue = $this->paid();
        if ($corruption === 'missing source') {
            // Defer SQLite FK enforcement inside this rollback-only test to simulate corrupt historical provenance.
            \Illuminate\Support\Facades\DB::statement('PRAGMA defer_foreign_keys = ON');
            $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->update(['e_resep_racikan_ingredient_id' => 999999]);
        } elseif ($corruption === 'wrong patient') {
            $this->prescription->forceFill(['id_pasien' => null])->save();
        } elseif ($corruption === 'wrong item') {
            $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->update(['id_item' => 'ITM_PERKAMEN']);
        } else {
            $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient')->delete();
        }
        $response = $this->page($queue)->assertSee('Data obat yang harus disiapkan tidak dapat ditemukan')->assertDontSee('Mulai Siapkan');
        if ($corruption === 'missing source') {
            $response->assertSee('Pembelian tercatat: Paracetamol — 5 tablet');
        }
        $this->post(route('apoteker.queue.transition', $queue), ['status' => 'preparing'])->assertSessionHasErrors('status');
        $this->assertSame('waiting', $queue->refresh()->status);
    }

    public static function corruptions(): array
    {
        return array_map(fn ($v) => [$v], ['missing source', 'wrong patient', 'wrong item', 'no ingredient']);
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_other_roles_cannot_view_or_mutate_pharmacist_queue(string $role): void
    {
        $this->purchase();
        $queue = $this->paid();
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']))
            ->get(route('apoteker.queue.show', $queue))->assertForbidden();
        $this->post(route('apoteker.queue.transition', $queue), ['status' => 'preparing'])->assertForbidden();
        $this->assertSame('waiting', $queue->refresh()->status);
    }

    public static function unauthorizedRoles(): array
    {
        return [['kasir'], ['dokter'], ['admin']];
    }

    public function test_ordinary_only_payment_and_historical_display_still_work(): void
    {
        $ordinary = EResepItem::create(['id_eresep' => 'ER-R3', 'id_item' => 'OB-R3', 'qty' => 2, 'aturan_pakai' => 'Ordinary instruction']);
        app(PosCartService::class)->attachEresep($this->trx, 'ER-R3', [$ordinary->id]);
        $this->page($this->paid())->assertSee('2 tablet')->assertSee('Ordinary instruction')->assertDontSee('Racikan:');
    }

    public function test_automatic_half_tablet_batch_keeps_per_output_and_total_separate(): void
    {
        $this->purchase();
        $this->page($this->paid())->assertSee('Komposisi per bungkus: 0.5 tablet')
            ->assertSee('Hasil: 10 bungkus')->assertSee('Total kebutuhan klinis: 5 tablet')
            ->assertSee('Jumlah dibeli/disiapkan: 5 tablet')->assertDontSee('Resolusi penjualan: manual');
    }

    public function test_packaging_is_scoped_to_its_purchased_group(): void
    {
        $this->group('RAC-B');
        $this->purchase();
        app(RacikanPosComponentService::class)->resolvePackaging($this->trx, 'RAC-B', ['mode' => 'none']);
        $html = $this->page($this->paid())->getContent();
        $first = strpos($html, 'Racikan: Puyer RAC-A');
        $second = strpos($html, 'Racikan: Puyer RAC-B');
        $this->assertStringContainsString('Kertas Perkamen', substr($html, $first, $second - $first));
        $this->assertStringNotContainsString('Kertas Perkamen', substr($html, $second));
        $this->assertStringContainsString('Bahan kemasan tambahan: tidak diperlukan', substr($html, $second));
    }

    public function test_pharmacist_display_has_no_component_edit_controls_or_internal_identifiers(): void
    {
        $this->purchase();
        $this->page($this->paid())->assertDontSee('TRX-R3')->assertDontSee('ER-R3')
            ->assertDontSee('item_unit_id')->assertDontSee('racikan_fee_slot')->assertDontSee('name="qty"', false);
    }

    #[DataProvider('eligibilityCorruptions')]
    public function test_paid_queue_eligibility_requires_authoritative_prescription_source(string $case): void
    {
        $this->purchase();
        $this->paid();
        $query = $this->trx->detailTransaksis()->where('racikan_component_type', 'ingredient');
        match ($case) {
            'source' => $query->update(['source' => 'manual']),
            'component' => $query->update(['racikan_component_type' => 'packaging']),
            'classification' => $query->update(['item_type_snapshot' => 'lainnya']),
            'quantity' => $query->update(['qty' => 0]),
            'prescription' => $this->trx->update(['id_eresep' => null]),
            'patient' => $this->trx->update(['id_pasien' => null]),
            'draft' => $this->prescription->forceFill(['status_eresep' => 'draft'])->save(),
            'unfinalized' => $this->trx->forceFill(['finalized_at' => null])->save(),
            'unpaid' => $this->trx->update(['status_pembayaran' => 'unpaid']),
            'payment' => Pembayaran::where('id_transaksi', 'TRX-R3')->update(['status_pembayaran' => 'unpaid']),
        };
        $this->assertFalse(app(\App\Services\PharmacyPickupQueueService::class)->qualifies($this->trx->fresh()));
    }

    public static function eligibilityCorruptions(): array
    {
        return array_map(fn ($v) => [$v], ['source', 'component', 'classification', 'quantity', 'prescription', 'patient', 'draft', 'unfinalized', 'unpaid', 'payment']);
    }

    public function test_authoritative_snapshot_survives_master_type_change(): void
    {
        $this->purchase();
        $queue = $this->paid();
        $this->medicine->update(['tipe_item' => 'lainnya']);
        $this->assertTrue(app(\App\Services\PharmacyPickupQueueService::class)->qualifies($this->trx->fresh()));
        $this->page($queue)->assertSee('Jumlah dibeli/disiapkan: 5 tablet');
    }

    public function test_transition_rejects_queue_prescription_mismatch(): void
    {
        $this->purchase();
        $queue = $this->paid();
        $queue->update(['id_eresep' => null]);
        $this->page($queue)->assertDontSee('Mulai Siapkan');
        $this->post(route('apoteker.queue.transition', $queue), ['status' => 'preparing'])->assertSessionHasErrors('status');
        $this->assertSame('waiting', $queue->refresh()->status);
    }

    public function test_manual_liquid_quantity_is_displayed_without_bottle_conversion(): void
    {
        $this->ingredient->update(['qty' => '0.125', 'satuan_snapshot' => 'mL']);
        app(RacikanIngredientImportService::class)->import($this->trx, 'ER-R3', [
            $this->ingredient->id => ['item_unit_id' => $this->medicine->itemUnits()->sole()->id, 'qty' => 1],
        ]);
        app(RacikanPosComponentService::class)->resolvePackaging($this->trx, 'RAC-A', ['mode' => 'none']);
        $this->page($this->paid())->assertSee('Total kebutuhan klinis: 1.25 mL')->assertSee('Jumlah dibeli/disiapkan: 1 tablet')
            ->assertDontSee('Total kebutuhan klinis: 1.25 tablet');
    }

    public function test_bank_settled_payment_retains_existing_queue_eligibility(): void
    {
        $this->purchase();
        $queue = $this->paid();
        Pembayaran::where('id_transaksi', 'TRX-R3')->update(['status_pembayaran' => 'settled_to_bank']);
        $this->assertTrue(app(\App\Services\PharmacyPickupQueueService::class)->qualifies($this->trx->fresh()));
        $this->page($queue)->assertSee('Mulai Siapkan');
    }

    private function group(string $id): EResepRacikan
    {
        $group = EResepRacikan::create(['id_racikan' => $id, 'id_eresep' => 'ER-R3', 'nama_racikan' => 'Puyer '.$id,
            'qty_hasil' => 10, 'satuan_hasil_snapshot' => 'bungkus', 'aturan_pakai' => '3 kali sehari', 'urutan' => 1]);
        EResepRacikanIngredient::create(['id_racikan' => $id, 'id_item' => 'OB-R3', 'nama_item_snapshot' => 'Paracetamol',
            'qty' => '0.5', 'satuan_snapshot' => 'tablet', 'urutan' => 1]);

        return $group;
    }

    private function unit(Item $item, string $code, int $factor, bool $default): ItemUnit
    {
        $unit = Satuan::firstOrCreate(['kode' => $code], ['nama' => $code]);

        return ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => $unit->id, 'factor_to_base' => $factor, 'is_default' => $default]);
    }
}
