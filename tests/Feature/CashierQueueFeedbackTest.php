<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\User;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationQueueService;
use App\Services\VisitRegistrationRecordService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CashierQueueFeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 13:05', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']));
    }

    public static function feedbackPages(): array
    {
        return [['kasir.dashboard'], ['kasir.pendaftaran.index'], ['kasir.antrean.index']];
    }

    #[DataProvider('feedbackPages')]
    public function test_shell_renders_success_once(string $route): void
    {
        $message = 'Pasien dipanggil.';
        $html = $this->withSession(['success' => $message])->get(route($route))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, $message));
        $this->assertSame(1, substr_count($html, '/js/queue-submit-once.js'));
    }

    #[DataProvider('feedbackPages')]
    public function test_shell_renders_validation_and_error_flash_once(string $route): void
    {
        $message = 'Pendaftaran ini tidak sedang menunggu untuk dipanggil.';
        $bag = (new ViewErrorBag)->put('default', new MessageBag(['registration' => $message]));
        $html = $this->withSession(['errors' => $bag, 'error' => 'Informasi kesalahan antrean.'])
            ->get(route($route))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, $message));
        $this->assertSame(1, substr_count($html, 'Informasi kesalahan antrean.'));
    }

    public function test_after_end_call_succeeds_once_and_stale_post_remains_rejected_without_mutation(): void
    {
        $doctor = Dokter::create(['id_dokter' => 'DKT001', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $schedule = app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => '13:00', 'end_time' => '15:30']);
        $patient = Pasien::create(['id_pasien' => 'PSN-FEEDBACK', 'no_rm' => 'RM-FEEDBACK', 'nama_pasien' => 'Pasien feedback', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'P']);
        $row = app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, '2026-10-20');
        app(VisitRegistrationQueueService::class)->checkIn($row);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 15:31', 'Asia/Jakarta'));
        $url = route('kasir.pendaftaran.registration.call', $row);
        foreach (['kasir.dashboard', 'kasir.antrean.index'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            $dom = new \DOMDocument;
            @$dom->loadHTML($html);
            $xpath = new \DOMXPath($dom);
            $this->assertSame(1, $xpath->query('//form[@action="'.$url.'" and @data-queue-action]')->length);
        }
        $this->from(route('kasir.dashboard'))->post($url)->assertRedirect(route('kasir.dashboard'))->assertSessionHasNoErrors();
        $html = $this->get(route('kasir.dashboard'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Pasien dipanggil.'));
        $before = $row->refresh()->getAttributes();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 15:32', 'Asia/Jakarta'));
        $this->from(route('kasir.dashboard'))->post($url)->assertRedirect(route('kasir.dashboard'))->assertSessionHasErrors('registration');
        $this->assertSame($before, $row->refresh()->getAttributes());
        $this->assertSame('called', $row->queue_status);
        $response = $this->get(route('kasir.dashboard'))->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'Pendaftaran ini tidak sedang menunggu untuk dipanggil.'));
        $this->assertNotContains($row->id_registrasi, $response->viewData('attentionRows')->pluck('id_registrasi')->all());
        $this->get(route('kasir.antrean.index'))->assertOk()->assertSee('Hadir • Dipanggil');
    }
}
