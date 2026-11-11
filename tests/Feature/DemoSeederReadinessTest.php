<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\Satuan;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\EResepService;
use App\Services\Kasir\RacikanIngredientImportService;
use App\Services\PrescriptionPrintPresenter;
use App\Services\RacikanReadinessService;
use App\Services\RmeService;
use App\Services\VisitRegistrationService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DemoSeederReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_all_roles_authenticate_and_profiles_are_ready_without_local_auto_creation(): void
    {
        foreach (['admin@gmail.com' => 'admin', 'kasir@gmail.com' => 'kasir', 'dokter@gmail.com' => 'dokter',
            'raka@gmail.com' => 'dokter', 'alya@gmail.com' => 'dokter', 'apoteker@gmail.com' => 'apoteker'] as $email => $role) {
            $user = User::where('email', $email)->sole();
            $this->assertSame($role, $user->role);
            $this->assertSame('active', $user->status);
            $this->assertNull($user->email_verified_at);
            $this->assertTrue(Hash::check('password', $user->password));
            $this->assertTrue(Auth::once(['email' => $email, 'password' => 'password']));
        }
        $this->assertDatabaseCount('users', 6);
        $this->assertSame(4, User::distinct()->count('role'));
        $this->assertSame('Citra', User::where('email', 'kasir@gmail.com')->value('name'));
        $this->assertDatabaseCount('kasirs', 1);
        $this->assertSame(User::where('email', 'kasir@gmail.com')->value('id'), Kasir::sole()->user_id);
        $this->assertSame(1, Kasir::sole()->shift_jaga);
        $this->assertNull(Kasir::sole()->active_transaksi_id);
        $this->assertDatabaseCount('dokters', 3);
        foreach (Dokter::with('user', 'practiceSchedules')->get() as $doctor) {
            $this->assertSame('dokter', $doctor->user->role);
            $this->assertNotEmpty($doctor->nomor_str);
            $this->assertNotEmpty($doctor->nomor_izin_praktik);
            $this->assertSame(10, $doctor->standard_service_duration_minutes);
            $this->assertCount($doctor->id_dokter === 'DKT003' ? 1 : 5, $doctor->practiceSchedules);
            foreach ($doctor->practiceSchedules as $schedule) {
                $this->assertContains($schedule->weekday, range(1, 7));
                $this->assertLessThan($schedule->end_time, $schedule->start_time);
            }
        }
        $this->assertDatabaseCount('doctor_practice_schedules', 11);
        $alya = Dokter::findOrFail('DKT003');
        $this->assertSame('dr. Alya Maheswari', $alya->user->name);
        $this->assertSame('alya@gmail.com', $alya->user->email);
        $this->assertSame('3111100123456789', $alya->nomor_str);
        $this->assertSame('503/127/SIP-DU/DPMPTSP/2026', $alya->nomor_izin_praktik);
        $this->assertSame('umum', $alya->spesialisasi);
        $this->assertDatabaseHas('doctor_practice_schedules', [
            'id_dokter' => 'DKT003', 'weekday' => 1, 'start_time' => '08:00:00', 'end_time' => '11:00:00',
        ]);
    }

    public function test_all_current_patient_identities_and_allergies_are_deterministic_across_reseeding(): void
    {
        $expectedNiks = [
            'PSN001' => '3273016108045934', 'PSN002' => '3273015709050421',
            'PSN003' => '3273015305053316', 'PSN004' => '3273011403027782',
            'PSN005' => '3273015709057431', 'PSN006' => '3273015305056924',
            'PSN007' => '3273015111055299', 'PSN008' => '3273015407053617',
            'PSN009' => '3273014805058883', 'PSN010' => '3273011403924479',
            'PSN011' => '3273010307040436', 'PSN012' => '3273010812050361',
            'PSN013' => '3273010910029609',
        ];
        $this->assertDatabaseCount('pasiens', 13);
        $this->assertSame($expectedNiks, Pasien::orderBy('id_pasien')->pluck('nik', 'id_pasien')->all());
        foreach ($expectedNiks as $id => $nik) {
            $patient = Pasien::findOrFail($id);
            $this->assertSame('RM'.substr($id, 3), $patient->no_rm);
            $this->assertSame(match ($id) {
                'PSN005' => 'Amoxicillin — gatal dan ruam',
                'PSN010' => 'amoxilin',
                default => null,
            }, $patient->alergi);
        }
        $snapshot = fn () => Pasien::orderBy('id_pasien')->get([
            'id_pasien', 'nik', 'no_rm', 'nama_pasien', 'jenis_kelamin', 'tgl_lahir', 'no_telp', 'alamat', 'alergi',
        ])->toArray();
        $before = $snapshot();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($before, $snapshot());
        $this->assertDatabaseCount('pasiens', 13);
        $this->assertSame(13, Pasien::distinct()->count('nik'));
    }

    public function test_fresh_seed_contains_only_masters_and_no_transactional_or_runtime_state(): void
    {
        $this->assertDatabaseCount('items', 55);
        $this->assertDatabaseCount('item_units', 73);
        $this->assertDatabaseCount('satuans', 15);
        $this->assertDatabaseCount('icd10_codes', 50);
        foreach ([
            'visit_registrations', 'rmes', 'rme_layanans', 'rme_layanan_materials', 'e_reseps', 'e_resep_items',
            'e_resep_racikans', 'e_resep_racikan_ingredients', 'transaksi_penjualans', 'detail_transaksis',
            'pembayarans', 'jurnal_entries', 'doctor_fee_settlements', 'doctor_fee_settlement_details',
            'prescription_pickup_queues', 'pharmacy_queue_sequences', 'racikan_pos_groups',
            'sessions', 'password_reset_tokens', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertNull(Kasir::sole()->active_transaksi_id);
        $this->assertFalse(Schema::hasTable('coa_opening_balances'));
    }

    public function test_facility_and_supported_regulatory_settings_mirror_the_approved_demo_identity(): void
    {
        foreach ([
            'apotek_name' => 'Apotek Kamari Farma',
            'apotek_address' => 'Jl. Musyawarah No. 49A RT/RW. 004/004 Kel. Sawah, Kec. Ciputat, Kota Tangerang Selatan',
            'apotek_phone' => '08111406662', 'apotek_sia' => '140422001411140003',
            'apotek_operational_hours' => 'Setiap Hari: 07.30-21.30 WIB',
            'apoteker_penanggung_jawab_name' => 'apt. Septa Rahmadini, S. Farm',
            'apoteker_sipa' => '446.08/125-DPMPTSP/OL/2024', 'apoteker_stra' => 'CL00001008980586',
            'doctor_fee_percent' => '60', 'qris_mdr_percent' => '0.007',
        ] as $key => $value) {
            $this->assertSame($value, Setting::get($key));
        }
        $this->assertFalse(Setting::where('key', 'like', '%server_key%')->exists());
        $this->assertFalse(Setting::where('key', 'like', '%client_key%')->exists());
        $this->assertFalse(Setting::where('key', 'like', '%ngrok%')->exists());
    }

    public function test_all_canonical_items_have_approved_prices_accounts_and_usable_units(): void
    {
        $this->assertDatabaseCount('items', 55);
        foreach (range(1, 40) as $index) {
            $item = Item::findOrFail(sprintf('OBT%03d', $index));
            $this->assertSame('obat', $item->tipe_item);
            $this->assertSame('411', $item->kode_akun_pendapatan);
            $this->assertTrue($item->is_active);
            $this->assertGreaterThan(0, $item->harga_default);
            $this->assertSame(1000, $item->stok);
            $this->assertSame(1, $item->itemUnits()->where('is_default', true)->count());
        }
        foreach (['OBT039' => ['PARACETAMOL 500 MG TABLET', 1000], 'OBT040' => ['CTM', 500]] as $id => [$name, $price]) {
            $item = Item::findOrFail($id);
            $this->assertSame($name, $item->nama_item);
            $this->assertSame($price, $item->harga_default);
            $this->assertSame(1000, $item->stok);
            $this->assertSame('tablet', $item->satuan);
            $this->assertSame('tablet', $item->prescriptionUnitCode());
        }
        foreach (['JSA001' => '412', 'JSA002' => '418', 'JSA003' => '418', 'JSA004' => '418',
            'JSA005' => '413', 'JSA006' => '413', 'JSA007' => '413', 'JSA008' => '412', 'JSA009' => '412', 'JSA010' => '415'] as $id => $account) {
            $item = Item::findOrFail($id);
            $this->assertSame($account, $item->kode_akun_pendapatan);
            $this->assertSame('jasa', $item->tipe_item);
            $this->assertSame(0, $item->stok);
            $expectedUnit = 'jasa';
            $this->assertSame($expectedUnit, $item->satuan);
            $this->assertSame($expectedUnit, $item->sellingUnit()->satuan->kode);
        }
        foreach (['ITM001' => ['Masker Nebulizer Dewasa', 'pcs', 15000, '417'],
            'ITM002' => ['Spuit 3 mL', 'pcs', 3000, '417'], 'ITM003' => ['Kasa Steril', 'pcs', 3000, '417'],
            'ITM004' => ['Sarung Tangan Medis', 'pasang', 1500, '417'], 'ITM005' => ['Kertas Perkamen', 'lembar', 500, '416']] as $id => [$name, $unit, $price, $account]) {
            $item = Item::findOrFail($id);
            $this->assertSame($name, $item->nama_item);
            $this->assertSame('lainnya', $item->tipe_item);
            $this->assertSame($unit, $item->satuan);
            $this->assertSame($price, $item->harga_default);
            $this->assertSame($account, $item->kode_akun_pendapatan);
            $this->assertTrue($item->is_active);
            $this->assertSame(1000, $item->stok);
            $this->assertSame($unit, $item->materialUnitCode());
            $this->assertSame(1, $item->sellingUnit()->factor_to_base);
            $this->assertSame(1, $item->itemUnits()->count());
        }
        foreach (['pcs', 'pasang', 'lembar', 'layanan'] as $unit) {
            $this->assertTrue(Satuan::where('kode', $unit)->exists());
        }
        foreach (['111', '112', '113', '212', '411', '412', '413', '414', '415', '416', '417', '418', '521'] as $code) {
            $this->assertSame('aktif', Coa::findOrFail($code)->status);
        }
        $this->assertSame([], app(RacikanReadinessService::class)->itemErrors(Item::find('JSA010'), 'jasa'));
        $this->assertSame([], app(RacikanReadinessService::class)->itemErrors(Item::find('ITM005'), 'lainnya', true));
    }

    public function test_approved_medicine_units_are_explicit_and_reproducible(): void
    {
        foreach (['OBT003' => 'botol', 'OBT006' => 'tablet', 'OBT021' => 'tablet', 'OBT024' => 'tablet', 'OBT026' => 'tablet', 'OBT028' => 'tablet', 'OBT029' => 'kapsul'] as $id => $unit) {
            $item = Item::findOrFail($id);
            $this->assertSame($unit, $item->satuan);
            $this->assertSame($unit, $item->sellingUnit()->satuan->kode);
            $this->assertSame(1, $item->sellingUnit()->factor_to_base);
        }
    }

    public function test_seed_chain_can_repeat_without_duplicate_masters_or_packaging_reconfiguration(): void
    {
        $tables = ['users', 'kasirs', 'dokters', 'doctor_practice_schedules', 'coas', 'coa_headers', 'items', 'satuans', 'item_units', 'icd10_codes', 'pasiens', 'settings'];
        $counts = collect($tables)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
        Item::findOrFail('ITM005')->update(['harga_default' => 700, 'stok' => 17]);
        $packagingUnits = Item::find('ITM005')->itemUnits()->get()->toArray();
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);
        foreach ($counts as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), $table);
        }
        $this->assertSame(700, Item::find('ITM005')->harga_default);
        $this->assertSame(17, Item::find('ITM005')->stok);
        $this->assertSame($packagingUnits, Item::find('ITM005')->itemUnits()->get()->toArray());
    }

    public function test_seeded_roles_open_empty_demo_pages_without_local_cashier_profile_fallback(): void
    {
        $this->assertFalse(app()->environment('local'));
        foreach (['admin@gmail.com' => ['admin.dashboard', 'admin.laporan.jurnal-umum', 'admin.laporan.buku-besar', 'admin.laporan.penjualan', 'admin.laporan.jasa-dokter'],
            'kasir@gmail.com' => ['kasir.pos.index'], 'dokter@gmail.com' => ['dokter.ui.dashboard', 'dokter.ui.antrian.index'],
            'apoteker@gmail.com' => ['apoteker.queue.index']] as $email => $routes) {
            $this->actingAs(User::where('email', $email)->sole());
            foreach ($routes as $route) {
                $this->get(route($route))->assertOk();
            }
        }
        $this->assertDatabaseCount('transaksi_penjualans', 0);
        $this->assertDatabaseCount('kasirs', 1);
    }

    public function test_seeded_baseline_supports_registration_prescription_pdf_and_ten_sheet_packaging(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-19 10:00:00', 'Asia/Jakarta'));
        $cashier = User::where('email', 'kasir@gmail.com')->sole();
        $doctor = Dokter::findOrFail('DKT001');
        $rme = app(VisitRegistrationService::class)->register($cashier, Pasien::firstOrFail()->id_pasien, $doctor->id_dokter, 'Demam');
        $this->assertSame(10, $doctor->standard_service_duration_minutes);
        app(\App\Services\VisitRegistrationQueueService::class)->call($rme->visitRegistration);
        $rme = app(RmeService::class)->claim($rme, $doctor);
        $rme = app(RmeService::class)->updateDraft($rme, $doctor, ['keluhan' => 'Keluhan klinis dokter', 'diagnosis_text' => 'Diagnosis demo']);
        $service = app(EResepService::class);
        $prescription = $service->createFromFinalRme($rme, $doctor);
        $service->updateDraft($prescription, $doctor, [], [['id_item' => 'OBT039', 'qty' => 5, 'satuan_snapshot' => 'tablet', 'aturan_pakai' => 'Sesuai instruksi dokter']]);
        $compound = $service->createRacikan($prescription, $doctor, ['nama_racikan' => 'Puyer Demo', 'qty_hasil' => 10], [
            ['id_item' => 'OBT039', 'dose_value' => '250', 'dose_unit' => 'MG'],
            ['id_item' => 'OBT019', 'dose_value' => '25', 'dose_unit' => 'MG'],
        ]);
        $service->finalize($prescription, $doctor);
        $document = app(PrescriptionPrintPresenter::class)->present($prescription, $doctor);
        $this->assertSame(1, count($document['items']));
        $this->assertSame('0.25', $document['compounds'][0]['ingredients'][1]['quantity']);
        $this->assertNotEmpty($document['facility']['address']);
        $this->actingAs($doctor->user)->get(route('dokter.ui.eresep.print', $prescription))->assertOk()->assertHeader('content-type', 'application/pdf');
        $rme = app(RmeService::class)->finalize($rme, $doctor);
        $this->assertSame(Rme::STATUS_FINAL, $rme->status_rme);
        $this->actingAs($cashier);
        $this->post(route('kasir.pos.transaksi.create'), ['id_rme' => $rme->id_rme])
            ->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $trx = TransaksiPenjualan::where('id_rme', $rme->id_rme)->sole();
        $this->assertSame(Kasir::sole()->id_kasir, $trx->id_kasir);
        $this->assertTrue($trx->detailTransaksis()->where('id_item', 'OBT039')->whereNotNull('eresep_item_id')->exists());
        app(RacikanIngredientImportService::class)->import($trx, $prescription->id_eresep);
        $packaging = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)->where('racikan_component_type', 'packaging')->sole();
        $this->assertEquals(10, $packaging->qty);
        $this->assertSame('lembar', $packaging->satuan_snapshot);
        $this->assertSame('ITM005', $packaging->id_item);
        $this->assertSame(500, (int) $packaging->harga_satuan);
        $this->assertSame(5000, (int) $packaging->subtotal);
        $this->assertSame($compound->id_racikan, $packaging->e_resep_racikan_id);
        $this->assertDatabaseCount('pembayarans', 0);
        $this->assertDatabaseCount('jurnal_entries', 0);
    }
}
