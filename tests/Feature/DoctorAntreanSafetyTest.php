<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Rme;
use App\Models\User;
use App\Models\VisitRegistration;
use App\Services\RmeService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DoctorAntreanSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Dokter $doctor;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 15:00', config('app.timezone')));
        $this->doctor = $this->doctor('DKT001');
        $this->actingAs($this->doctor->user);
    }

    private function doctor(string $id): Dokter
    {
        return Dokter::create(['id_dokter' => $id, 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
    }

    private function row(string $state = 'waiting', bool $arrived = true, bool $overdue = false, ?Dokter $doctor = null): VisitRegistration
    {
        $doctor ??= $this->doctor;
        $id = ++$this->sequence;
        $date = $overdue ? today()->subDay() : today();
        $patient = Pasien::create(['id_pasien' => 'ANT-P'.$id, 'no_rm' => 'ANT-RM'.$id, 'nama_pasien' => 'Patient '.$id, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L']);
        $rme = Rme::create(['id_rme' => 'ANT-R'.$id, 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter, 'tgl_kunjungan' => $date,
            'status_rme' => $state === 'in_service' ? Rme::STATUS_CLAIMED : Rme::STATUS_DRAFT]);

        return VisitRegistration::create(['id_registrasi' => 'ANT-V'.$id, 'id_pasien' => $patient->id_pasien, 'id_dokter' => $doctor->id_dokter,
            'id_rme' => $rme->id_rme, 'service_date' => $date, 'session_start_at' => $date->copy()->setTime(14, 0), 'session_end_at' => $date->copy()->setTime(17, 0),
            'queue_number' => $id, 'source' => 'reservation', 'attendance_status' => $arrived ? 'arrived' : 'not_arrived', 'queue_status' => $state,
            'checked_in_at' => $arrived ? $date->copy()->setTime(14, 30) : null, 'called_at' => $state === 'called' ? $date->copy()->setTime(14, 45) : null,
            'started_at' => $state === 'in_service' ? $date->copy()->setTime(14, 45) : null]);
    }

    private function state(): string
    {
        return json_encode([DB::table('rmes')->orderBy('id_rme')->get(), DB::table('visit_registrations')->orderBy('id_registrasi')->get()]);
    }

    private function rowActions(VisitRegistration $registration): array
    {
        $html = $this->get(route('dokter.ui.antrian.index'))->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $x = new \DOMXPath($dom);
        $row = $x->query('//tr[@data-rme-id="'.$registration->id_rme.'"]')->item(0);
        if (! $row) {
            return [];
        }
        $actions = [];
        foreach ($x->query('.//form//button | .//td[last()]/a', $row) as $action) {
            $actions[] = trim($action->textContent);
        }
        $this->assertSame(0, $x->query('.//button[@disabled]', $row)->length);

        return $actions;
    }

    public function test_called_shows_periksa_and_can_start_during_active_session(): void
    {
        $row = $this->row('called');
        $this->assertSame(['Periksa'], $this->rowActions($row));
        $this->post(route('dokter.ui.rme.claim', $row->rme))->assertSessionHasNoErrors()->assertRedirect(route('dokter.ui.rme.show', $row->rme));
        $this->assertSame('in_service', $row->fresh()->queue_status);
        $this->assertSame('claimed', $row->rme->fresh()->status_rme);
        $this->assertNotNull($row->fresh()->started_at);
    }

    public function test_overdue_called_patient_is_hidden_and_cannot_start(): void
    {
        $row = $this->row('called', true, true);
        $this->assertSame([], $this->rowActions($row));
        $this->post(route('dokter.ui.rme.claim', $row->rme))->assertSessionHasErrors('claim');
        $this->assertSame('called', $row->fresh()->queue_status);
    }

    public function test_in_service_continues_same_examination_without_resetting_start(): void
    {
        $row = $this->row('in_service');
        $before = $row->fresh()->getAttributes();
        $this->assertSame(['Lanjutkan Pemeriksaan'], $this->rowActions($row));
        $this->get(route('dokter.ui.rme.show', $row->rme))->assertOk();
        $this->post(route('dokter.ui.rme.claim', $row->rme))->assertSessionHasNoErrors();
        $this->assertSame($before, $row->fresh()->getAttributes());
        $this->assertSame(1, Rme::where('status_rme', 'claimed')->count());
    }

    public static function blockedStates(): array
    {
        return [['waiting', true, false], ['waiting', true, true], ['waiting', false, false], ['called', false, false],
            ['skipped', true, false], ['completed', true, false], ['cancelled', true, false], ['no_show', true, false], ['invalid', true, false]];
    }

    #[DataProvider('blockedStates')]
    public function test_non_called_rows_have_no_action_and_forged_claim_is_rejected(string $state, bool $arrived, bool $overdue): void
    {
        $row = $this->row($state, $arrived, $overdue);
        $before = $this->state();
        $this->assertSame([], $this->rowActions($row));
        if ($overdue) {
            $this->get(route('dokter.ui.antrian.index'))->assertSee('Overdue');
        }
        $this->get(route('dokter.ui.rme.show', $row->rme))->assertOk()->assertDontSee('Mulai Pemeriksaan');
        $this->post(route('dokter.ui.rme.claim', $row->rme))->assertSessionHasErrors('claim');
        $this->assertSame($before, $this->state());
    }

    public function test_foreign_rme_or_registration_ownership_and_patient_mismatch_rejected(): void
    {
        $other = $this->doctor('DKT002');
        $foreign = $this->row('called', doctor: $other);
        $this->post(route('dokter.ui.rme.claim', $foreign->rme))->assertSessionHasErrors('claim');
        $owned = $this->row('called');
        foreach ([['id_dokter' => $other->id_dokter], ['id_pasien' => $foreign->id_pasien]] as $change) {
            $owned->update(['id_dokter' => $this->doctor->id_dokter, 'id_pasien' => $owned->rme->id_pasien]);
            $owned->update($change);
            $before = $this->state();
            $this->assertSame([], $this->rowActions($owned));
            $this->post(route('dokter.ui.rme.claim', $owned->rme))->assertSessionHasErrors('claim');
            $this->assertSame($before, $this->state());
        }
    }

    public function test_busy_doctor_still_rejects_a_called_patient_in_another_session(): void
    {
        $current = $this->row('in_service');
        $next = $this->row('called');
        $next->update(['session_start_at' => today()->setTime(13, 0), 'session_end_at' => today()->setTime(16, 0)]);
        $before = $this->state();
        $this->post(route('dokter.ui.rme.claim', $next->rme))->assertSessionHasErrors('claim');
        $this->assertSame($before, $this->state());
        $this->assertSame('in_service', $current->fresh()->queue_status);
    }

    public function test_legacy_draft_and_cached_null_registration_cannot_bypass_guard(): void
    {
        $row = $this->row();
        $rme = $row->rme;
        $rme->setRelation('visitRegistration', null);
        $before = $this->state();
        try {
            app(RmeService::class)->claim($rme, $this->doctor);
            $this->fail('Cached null bypass accepted');
        } catch (\RuntimeException) {
            $this->assertSame($before, $this->state());
        }
        $legacy = Rme::create(['id_rme' => 'ANT-LEGACY', 'id_pasien' => $row->id_pasien, 'id_dokter' => $this->doctor->id_dokter, 'tgl_kunjungan' => today(), 'status_rme' => 'draft']);
        $this->get(route('dokter.ui.rme.show', $legacy))->assertDontSee('Mulai Pemeriksaan');
        $this->post(route('dokter.ui.rme.claim', $legacy))->assertSessionHasErrors('claim');
        $this->assertSame('draft', $legacy->fresh()->status_rme);
        $this->assertNull($legacy->fresh()->visitRegistration);
    }

    public function test_inconsistent_claimed_waiting_registration_is_not_treated_as_existing_examination(): void
    {
        $row = $this->row();
        $row->rme->update(['status_rme' => 'claimed']);
        $before = $this->state();
        $this->get(route('dokter.ui.dashboard'))->assertOk()->assertDontSee('Lanjutkan Pemeriksaan')->assertDontSee('data-next-examination', false);
        $this->assertSame([], $this->rowActions($row));
        $this->post(route('dokter.ui.rme.claim', $row->rme))->assertSessionHasErrors('claim');
        $this->assertSame($before, $this->state());
    }

    public function test_dashboard_waiting_rows_are_informational_until_called(): void
    {
        $row = $this->row();
        $this->get(route('dokter.ui.dashboard'))->assertOk()->assertDontSee('data-next-registration', false);
        $row->update(['queue_status' => 'called']);
        $before = $this->state();
        $this->get(route('dokter.ui.dashboard'))->assertOk()
            ->assertSee('data-next-registration', false)->assertSee('Periksa Pasien')
            ->assertSee('method="POST" action="'.route('dokter.ui.rme.claim', $row->rme).'"', false)
            ->assertSee('name="_token"', false);
        $this->assertSame($before, $this->state(), 'Displaying the action must not claim the examination.');
        $this->post(route('dokter.ui.rme.claim', $row->rme))->assertSessionHasNoErrors()
            ->assertRedirect(route('dokter.ui.rme.show', $row->rme));
        $this->assertSame(Rme::STATUS_CLAIMED, $row->rme->fresh()->status_rme);
        $this->assertSame('in_service', $row->fresh()->queue_status);
    }
}
