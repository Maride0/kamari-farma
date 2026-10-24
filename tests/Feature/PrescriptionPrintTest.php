<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\Setting;
use App\Models\User;
use App\Services\PrescriptionPrintPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrescriptionPrintTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private EResep $prescription;

    private EResepItem $ordinary;

    private EResepRacikan $compound;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->doctor = Dokter::create([
            'id_dokter' => 'DR-PRINT', 'user_id' => $this->user('dokter')->id,
            'nomor_izin_praktik' => 'SIP-DOCTOR-123', 'spesialisasi' => 'umum',
        ]);
        $patient = Pasien::create([
            'id_pasien' => 'PAT-PRINT', 'no_rm' => 'RM-PRINT', 'nama_pasien' => 'Pasien Cetak',
            'tgl_lahir' => '2000-06-15', 'jenis_kelamin' => 'P', 'alergi' => 'Existing allergy',
        ]);
        $rme = Rme::create([
            'id_rme' => 'RME-PRINT', 'id_pasien' => $patient->id_pasien, 'id_dokter' => $this->doctor->id_dokter,
            'tgl_kunjungan' => '2025-01-01', 'status_rme' => 'claimed', 'berat_badan' => 51.5,
        ]);
        $this->prescription = new EResep([
            'id_eresep' => 'ER-PRINT', 'id_rme' => $rme->id_rme, 'id_pasien' => $patient->id_pasien,
            'tgl_eresep' => '2025-02-01', 'catatan' => 'Catatan resep klinis',
        ]);
        $this->prescription->status_eresep = 'final';
        $this->prescription->save();
        Coa::create(['kode_akun' => 'PRINT-REV', 'nama_akun' => 'Test revenue', 'tipe' => 'revenue']);
        $this->item = Item::create([
            'id_item' => 'ITEM-PRINT', 'nama_item' => 'MASTER MUST NOT PRINT', 'satuan' => 'MASTER UNIT',
            'kode_akun_pendapatan' => 'PRINT-REV', 'harga_default' => 999999, 'stok' => 0,
        ]);
        $this->ordinary = EResepItem::create([
            'id_eresep' => $this->prescription->id_eresep, 'id_item' => $this->item->id_item,
            'nama_item_snapshot' => 'Paracetamol klinis', 'satuan_snapshot' => 'tablet', 'qty' => 10,
            'dosis' => 'Dosis dokter', 'aturan_pakai' => 'Sesudah makan', 'catatan_item' => 'Catatan obat biasa',
        ]);
        $this->compound = EResepRacikan::create([
            'id_racikan' => 'RAC-PRINT', 'id_eresep' => $this->prescription->id_eresep,
            'nama_racikan' => 'Puyer Muntaber', 'qty_hasil' => '10.000', 'satuan_hasil_snapshot' => 'bungkus',
            'aturan_pakai' => '3 kali sehari 1 bungkus', 'catatan' => 'Catatan racikan klinis',
        ]);
        $this->compound->ingredients()->create([
            'id_item' => $this->item->id_item, 'nama_item_snapshot' => 'CTM klinis',
            'satuan_snapshot' => 'tablet', 'qty' => '0.250', 'dosis' => 'Dosis bahan dokter', 'catatan_item' => 'Catatan bahan klinis',
        ]);
        Setting::set('apotek_name', 'APOTEK KAMARI FARMA TEST');
        Setting::set('apotek_address', 'Alamat Apotek Test');
        Setting::set('apotek_phone', '021-APOTEK');
        Setting::set('apotek_sia', 'SIA-FACILITY');
        Setting::set('apoteker_sipa', 'SIPA-MUST-NOT-PRINT');
    }

    public function test_final_prescription_feedback_renders_once_and_persistent_state_remains(): void
    {
        $message = 'e-Resep difinalkan.';
        $html = $this->actingAs($this->doctor->user)->withSession(['success' => $message])
            ->get(route('dokter.ui.eresep.show', $this->prescription))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, $message));
        $this->assertStringContainsString('FINAL', $html);
        $this->assertStringNotContainsString('e-Resep final. Siap ditarik kasir.', $html);
    }

    public function test_prescription_field_validation_remains_available_beside_shell_summary(): void
    {
        $this->prescription->forceFill(['status_eresep' => 'draft'])->save();
        $message = 'Periksa dosis obat ini.';
        $errors = (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag(['items.0.dosis' => $message]));
        $html = $this->actingAs($this->doctor->user)->withSession(['errors' => $errors])
            ->get(route('dokter.ui.eresep.show', $this->prescription))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, $message)); // One shell summary and one field-specific message.
    }

    public function test_ordinary_dose_and_racikan_notes_remain_distinct_in_detail_and_pdf(): void
    {
        $this->ordinary->update(['dosis' => '500 MG', 'satuan_snapshot' => 'kapsul']);
        $this->compound->ingredients()->update(['dosis' => '0.75 mg', 'satuan_snapshot' => 'kaplet']);
        $before = $this->ordinary->fresh()->getAttributes();
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.eresep.show', $this->prescription))
            ->assertOk()->assertSee('DOSIS / SATUAN')->assertSee('500 mg/kapsul')->assertSee('Catatan Bahan: 0.75 mg');
        $html = view('dokter.ui.eresep_pdf', $this->document())->render();
        $this->assertStringContainsString('DOSIS / SATUAN: 500 mg/kapsul', $html);
        $this->assertStringContainsString('Catatan Bahan: 0.75 mg', $html);
        $this->assertStringNotContainsString('0.75 mg/kaplet', $html);
        $this->assertSame($before, $this->ordinary->fresh()->getAttributes());
        $this->ordinary->update(['dosis' => null]);
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.eresep.show', $this->prescription))->assertOk();
        $this->assertStringContainsString('DOSIS / SATUAN: -', view('dokter.ui.eresep_pdf', $this->document())->render());
    }

    #[DataProvider('rmeStates')]
    public function test_owner_can_stream_a_real_pdf_without_transaction_payment_or_stock(string $rmeStatus): void
    {
        $this->prescription->rme->update(['status_rme' => $rmeStatus]);
        $this->assertDatabaseCount('transaksi_penjualans', 0);
        $this->assertDatabaseCount('pembayarans', 0);
        $response = $this->actingAs($this->doctor->user)->get($this->url())->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('resep-ER-PRINT.pdf', $response->headers->get('content-disposition'));
    }

    public static function rmeStates(): array
    {
        return [['claimed'], ['final']];
    }

    #[DataProvider('validBirthDateBoundaries')]
    public function test_birth_date_on_or_before_prescription_date_can_print(string $birthDate): void
    {
        $this->prescription->rme->pasien()->update(['tgl_lahir' => $birthDate]);

        $this->actingAs($this->doctor->user)->get($this->url())->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public static function validBirthDateBoundaries(): array
    {
        return [
            'before prescription date' => ['2025-01-31'],
            'same as prescription date' => ['2025-02-01'],
        ];
    }

    public function test_birth_date_after_prescription_date_is_rejected_safely(): void
    {
        $this->prescription->rme->pasien()->update(['tgl_lahir' => '2025-02-02']);

        $this->actingAs($this->doctor->user)->get($this->url())->assertStatus(422)
            ->assertSee('Tanggal lahir pasien melebihi tanggal resep.');
    }

    public function test_clinical_document_renders_mixed_content_and_never_reads_or_changes_billing_or_item_master(): void
    {
        DB::table('transaksi_penjualans')->insert([
            'id_transaksi' => 'TRX-PRINT', 'no_transaksi' => 'TRX-PRINT', 'id_eresep' => 'ER-PRINT',
            'tgl_transaksi' => '2025-02-01', 'total' => 999999,
        ]);
        DB::table('detail_transaksis')->insert([
            'id_transaksi' => 'TRX-PRINT', 'id_item' => 'ITEM-PRINT', 'nama_item_snapshot' => 'BILLED CTM',
            'qty' => 3, 'satuan_snapshot' => 'tablet', 'kode_akun_pendapatan' => 'PRINT-REV',
        ]);
        $clinicalTables = ['e_reseps', 'e_resep_items', 'e_resep_racikans', 'e_resep_racikan_ingredients', 'rmes', 'pasiens', 'dokters'];
        $before = [];
        foreach ($clinicalTables as $table) {
            $before[$table] = DB::table($table)->get()->toJson();
        }
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $document = $this->document();
        $html = view('dokter.ui.eresep_pdf', $document)->render();
        foreach (['Paracetamol klinis', 'Jumlah: 10 tablet', 'Dosis dokter', 'Sesudah makan', 'Catatan obat biasa',
            'RACIKAN: Puyer Muntaber', 'Jumlah: 10 bungkus', 'Komposisi per bungkus:', 'CTM klinis — 0,25 tablet',
            'Dosis bahan dokter', 'Catatan bahan klinis', '3 kali sehari 1 bungkus', 'Catatan racikan klinis',
            'Catatan resep klinis', 'Dokter Penulis Resep', 'SIP-DOCTOR-123', 'APOTEK KAMARI FARMA TEST',
            'Alamat Apotek Test', 'Telp. Apotek: 021-APOTEK', 'SIA Apotek: SIA-FACILITY'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (['BILLED CTM', '3 tablet', 'MASTER MUST NOT PRINT', 'MASTER UNIT', '999999', 'SIPA-MUST-NOT-PRINT',
            'ditandatangani secara elektronik', 'M.f. pulv.', 'dtd', 'R/', 'Harga', 'Pembayaran', 'Stok', 'Jurnal'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
        $printQueries = $queries;
        foreach ($before as $table => $rows) {
            $this->assertSame($rows, DB::table($table)->get()->toJson(), $table);
        }
        foreach ($printQueries as $query) {
            $this->assertMatchesRegularExpression('/^select /i', $query);
            foreach (['items', 'item_units', 'transaksi_penjualans', 'detail_transaksis', 'pembayarans', 'racikan_pos_groups',
                'stock_movements', 'jurnal_entries', 'prescription_pickup_queues'] as $table) {
                $this->assertDoesNotMatchRegularExpression('/(?:from|join) ["`]?'.preg_quote($table, '/').'["`]?\b/i', $query);
            }
        }
    }

    #[DataProvider('incompleteFields')]
    public function test_incomplete_final_prescriptions_fail_safely_without_master_fallback(string $table, string $column, mixed $value): void
    {
        DB::table($table)->update([$column => $value]);
        $renderer = \Mockery::mock();
        $renderer->shouldNotReceive('loadView');
        $this->app->instance('dompdf.wrapper', $renderer);
        $this->actingAs($this->doctor->user)->get($this->url())->assertStatus(422)
            ->assertSee('Resep belum dapat dicetak karena data resep belum lengkap.');
    }

    public static function incompleteFields(): array
    {
        return [
            'SIP' => ['dokters', 'nomor_izin_praktik', '  '],
            'doctor name' => ['users', 'name', ''],
            'date' => ['e_reseps', 'tgl_eresep', null],
            'invalid date' => ['e_reseps', 'tgl_eresep', '2025-02-30'],
            'patient name' => ['pasiens', 'nama_pasien', ''],
            'RM' => ['pasiens', 'no_rm', ''],
            'DOB' => ['pasiens', 'tgl_lahir', 'invalid'],
            'future DOB' => ['pasiens', 'tgl_lahir', '2030-01-01'],
            'ordinary name' => ['e_resep_items', 'nama_item_snapshot', null],
            'ordinary unit' => ['e_resep_items', 'satuan_snapshot', null],
            'ordinary quantity' => ['e_resep_items', 'qty', 0],
            'compound name' => ['e_resep_racikans', 'nama_racikan', ''],
            'output quantity' => ['e_resep_racikans', 'qty_hasil', 0],
            'output unit' => ['e_resep_racikans', 'satuan_hasil_snapshot', ''],
            'ingredient name' => ['e_resep_racikan_ingredients', 'nama_item_snapshot', null],
            'ingredient unit' => ['e_resep_racikan_ingredients', 'satuan_snapshot', '  '],
            'ingredient quantity' => ['e_resep_racikan_ingredients', 'qty', 0],
        ];
    }

    public function test_draft_and_unrelated_doctor_are_forbidden_and_doctor_detail_only_offers_print_for_final(): void
    {
        $this->actingAs($this->doctor->user)->get(route('dokter.ui.eresep.show', $this->prescription))
            ->assertOk()->assertSee('Cetak Resep');
        $this->prescription->forceFill(['status_eresep' => 'draft'])->save();
        $this->get($this->url())->assertForbidden();
        $this->get(route('dokter.ui.eresep.show', $this->prescription))->assertOk()->assertDontSee('Cetak Resep');
        $other = Dokter::create(['id_dokter' => 'OTHER', 'user_id' => $this->user('dokter')->id]);
        $this->prescription->forceFill(['status_eresep' => 'final'])->save();
        $this->actingAs($other->user)->get($this->url())->assertForbidden();
    }

    #[DataProvider('forbiddenRoles')]
    public function test_non_doctor_roles_cannot_print(string $role): void
    {
        $this->actingAs($this->user($role))->get($this->url())->assertForbidden();
    }

    public static function forbiddenRoles(): array
    {
        return [['kasir'], ['admin'], ['apoteker']];
    }

    public function test_guest_missing_doctor_profile_and_orphaned_prescription_cannot_print(): void
    {
        $this->get($this->url())->assertRedirect(route('login'));
        $this->actingAs($this->user('dokter'))->get($this->url())->assertForbidden();
        $this->prescription->update(['id_rme' => null]);
        $this->actingAs($this->doctor->user)->get($this->url())->assertForbidden();
    }

    public function test_route_retains_auth_verified_and_role_middleware_and_rejects_inactive_doctor(): void
    {
        $route = app('router')->getRoutes()->getByName('dokter.ui.eresep.print');
        foreach (['auth', 'verified', 'role:dokter'] as $middleware) {
            $this->assertContains($middleware, $route->gatherMiddleware());
        }
        $this->doctor->user->update(['status' => 'inactive']);
        $this->actingAs($this->doctor->user)->get($this->url())->assertRedirect(route('login'));
    }

    public function test_unverified_doctor_can_print_own_final_prescription_under_current_authentication_model(): void
    {
        $user = $this->doctor->user;
        $user->forceFill(['email_verified_at' => null])->save();
        $response = $this->actingAs($user)->get($this->url())->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_conflicting_patient_is_blocked_but_null_direct_patient_uses_rme_patient(): void
    {
        $other = Pasien::create(['id_pasien' => 'OTHER', 'no_rm' => 'OTHER-RM', 'nama_pasien' => 'Other patient',
            'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $this->prescription->update(['id_pasien' => $other->id_pasien]);
        $this->actingAs($this->doctor->user)->get($this->url())->assertStatus(422)->assertSee('Identitas pasien');
        $this->prescription->update(['id_pasien' => null]);
        $this->assertSame('Pasien Cetak', $this->document()['patient']['name']);
        $this->assertNull($this->prescription->refresh()->id_pasien);
    }

    public function test_age_uses_prescription_date_and_weight_only_uses_linked_encounter(): void
    {
        $document = $this->document();
        $this->assertSame('01/02/2025', $document['date']);
        $this->assertSame(24, $document['patient']['age']);
        $this->assertEquals(51.5, $document['patient']['weight']);
        $rme = $this->prescription->rme;
        Rme::create(['id_rme' => 'OTHER-RME', 'id_pasien' => $rme->id_pasien, 'id_dokter' => $rme->id_dokter,
            'tgl_kunjungan' => '2025-01-02', 'berat_badan' => 99]);
        $rme->update(['berat_badan' => null]);
        $html = view('dokter.ui.eresep_pdf', $this->document())->render();
        $this->assertStringNotContainsString('Berat Badan:', $html);
        $this->assertStringNotContainsString('99 kg', $html);
    }

    public function test_optional_fields_are_omitted_and_blank_facility_name_uses_safe_fallback(): void
    {
        $this->compound->delete();
        $this->ordinary->update(['dosis' => null, 'aturan_pakai' => ' ', 'catatan_item' => null]);
        $this->prescription->update(['catatan' => null]);
        foreach (['apotek_name', 'apotek_address', 'apotek_phone', 'apotek_sia'] as $key) {
            Setting::set($key, '');
        }
        $html = view('dokter.ui.eresep_pdf', $this->document())->render();
        $this->assertStringContainsString('Apotek Kamari Farma', $html);
        $this->assertStringContainsString('DOSIS / SATUAN: -', $html);
        foreach (['Dosis:', 'Aturan pakai:', 'Catatan:', 'Catatan resep:', 'Telp. Apotek:', 'SIA Apotek:', 'RACIKAN:'] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
    }

    public function test_racikan_only_is_printable_but_empty_prescription_or_empty_racikan_is_not(): void
    {
        $this->ordinary->delete();
        $this->assertSame([], $this->document()['items']);
        $this->compound->ingredients()->delete();
        $this->actingAs($this->doctor->user)->get($this->url())->assertStatus(422)->assertSee('Racikan belum memiliki bahan.');
        $this->compound->delete();
        $this->get($this->url())->assertStatus(422)->assertSee('Resep belum memiliki obat atau racikan.');
    }

    private function document(): array
    {
        return app(PrescriptionPrintPresenter::class)->present($this->prescription, $this->doctor);
    }

    private function url(): string
    {
        return route('dokter.ui.eresep.print', $this->prescription);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'status' => 'active', 'email_verified_at' => now(), 'name' => 'dr. Dokter Cetak']);
    }
}
