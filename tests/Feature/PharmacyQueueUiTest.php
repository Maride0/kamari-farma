<?php

namespace Tests\Feature;

use App\Models\DetailTransaksi;
use App\Models\Dokter;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Pembayaran;
use App\Models\PrescriptionPickupQueue;
use App\Models\TransaksiPenjualan;
use App\Models\User;
use App\Services\PharmacyPickupQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PharmacyQueueUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_landing_and_route_isolation(): void
    {
        $apoteker = $this->user('apoteker');
        $this->actingAs($apoteker)->get(route('dashboard'))->assertRedirect(route('apoteker.dashboard'));
        $this->actingAs($apoteker)->get(route('apoteker.queue.index'))->assertOk();
        auth()->logout();
        $this->get(route('apoteker.queue.index'))->assertRedirect(route('login'));
        foreach (['admin', 'kasir', 'dokter'] as $role) {
            $this->actingAs($this->user($role))->get(route('apoteker.queue.index'))->assertForbidden();
        }
        $this->actingAs($this->user('apoteker', 'inactive'))->get(route('apoteker.queue.index'))->assertRedirect(route('login'));
    }

    public function test_active_and_history_filters_are_scoped_and_ordered(): void
    {
        $doctorA = $this->doctor('A');
        $doctorB = $this->doctor('B');
        $this->queue('Q3', '2026-09-22', 3, 'waiting', $doctorA);
        $this->queue('Q1', '2026-09-22', 1, 'ready', $doctorB);
        $this->queue('Q2', '2026-09-22', 2, 'preparing', $doctorA);
        $this->queue('QC', '2026-09-22', 4, 'completed', $doctorB);
        $this->queue('XX', '2026-09-22', 5, 'cancelled', $doctorA);
        $apoteker = $this->user('apoteker');
        $html = $this->actingAs($apoteker)->get(route('apoteker.queue.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Q1', $html);
        $this->assertStringContainsString('Q2', $html);
        $this->assertStringContainsString('Q3', $html);
        $this->assertStringNotContainsString('QC', $html);
        $this->assertStringNotContainsString('XX', $html);
        // Assert the rendered queue-number cells, rather than searching for
        // short fixture IDs that may also occur in unrelated HTML attributes.
        $queueOne = strpos($html, '>001</a>');
        $queueTwo = strpos($html, '>002</a>');
        $queueThree = strpos($html, '>003</a>');
        $this->assertNotFalse($queueOne);
        $this->assertNotFalse($queueTwo);
        $this->assertNotFalse($queueThree);
        $this->assertLessThan($queueTwo, $queueOne);
        $this->assertLessThan($queueThree, $queueTwo);
        $this->actingAs($apoteker)->get(route('apoteker.queue.index', ['status' => 'completed']))->assertSee('QC')->assertDontSee('Q1');
        $this->actingAs($apoteker)->get(route('apoteker.queue.index', ['status' => 'cancelled']))->assertSee('XX')->assertDontSee('Q1');
    }

    public function test_detail_uses_actual_purchased_lines_and_separates_instructions(): void
    {
        $fixture = $this->queue('DETAIL', '2026-09-22', 1, 'waiting');
        $html = $this->actingAs($this->user('apoteker'))->get(route('apoteker.queue.show', $fixture['queue']))->assertOk()->getContent();
        $this->assertStringContainsString('6 tablet', $html);
        $this->assertStringContainsString('3x sehari', $html);
        $this->assertStringNotContainsString('10 tablet', $html);
        $this->assertStringContainsString('Yang Disiapkan', $html);
        $this->assertStringContainsString('Pasien &lt;DETAIL&gt;', $html);
        $this->assertStringContainsString('name="_token"', $html);
    }

    public function test_inconsistent_queue_warns_and_has_no_action(): void
    {
        $fixture = $this->queue('EMPTY', '2026-09-22', 1, 'waiting', null, false);
        $this->actingAs($this->user('apoteker'))->get(route('apoteker.queue.show', $fixture['queue']))->assertOk()
            ->assertSee('Data obat yang harus disiapkan tidak dapat ditemukan')->assertDontSee('Mulai Siapkan');
    }

    public function test_status_lifecycle_actors_and_stale_actions_are_bounded(): void
    {
        $fixture = $this->queue('FLOW', '2026-09-22', 1, 'waiting');
        $a = $this->user('apoteker');
        $b = $this->user('apoteker');
        $service = app(PharmacyPickupQueueService::class);
        $queue = $service->transition($fixture['queue'], 'preparing', $a->id);
        $preparingAt = $queue->preparing_at;
        $this->assertSame($a->id, $queue->preparing_by);
        try {
            $service->transition($queue, 'preparing', $b->id);
            $this->fail('stale start accepted');
        } catch (ValidationException) {
        }
        $this->assertTrue($queue->refresh()->preparing_at->equalTo($preparingAt));
        $queue = $service->transition($queue, 'ready', $b->id);
        $readyAt = $queue->ready_at;
        $queue = $service->transition($queue, 'completed', $a->id);
        $completedAt = $queue->completed_at;
        $this->assertNotNull($readyAt);
        $this->assertNotNull($completedAt);
        $this->assertSame($a->id, $queue->completed_by);
        foreach (['waiting', 'preparing', 'ready', 'completed'] as $invalid) {
            try {
                $service->transition($queue, $invalid, $b->id);
                $this->fail('terminal transition accepted');
            } catch (ValidationException) {
            }
        }
        $this->assertTrue($queue->refresh()->completed_at->equalTo($completedAt));
    }

    public function test_invalid_transition_and_user_deletion_are_safe(): void
    {
        $fixture = $this->queue('ACTOR', '2026-09-22', 1, 'waiting');
        $apoteker = $this->user('apoteker');
        $service = app(PharmacyPickupQueueService::class);
        $initial = $fixture['queue']->fresh()->getAttributes();
        try {
            $service->transition($fixture['queue'], 'ready', $apoteker->id);
            $this->fail('invalid transition accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame($initial, $fixture['queue']->fresh()->getAttributes());
        $queue = $service->transition($fixture['queue'], 'preparing', $apoteker->id);
        $snapshot = fn () => [
            $queue->fresh()->getAttributes(),
            $fixture['trx']->fresh()->getAttributes(),
            $fixture['eresep']->fresh()->getAttributes(),
            $fixture['eresep']->rme()->first()->getAttributes(),
            $fixture['eItem']->fresh()->getAttributes(),
            $fixture['item']->fresh()->getAttributes(),
            DetailTransaksi::where('id_transaksi', $fixture['trx']->id_transaksi)->orderBy('id_detail')->get()->toArray(),
            Pembayaran::where('id_transaksi', $fixture['trx']->id_transaksi)->orderBy('id_pembayaran')->get()->toArray(),
        ];
        $before = $snapshot();
        $userBefore = $apoteker->fresh()->getAttributes();
        $connection = DB::connection();
        $wasLogging = $connection->logging();
        $connection->enableQueryLog();
        $offset = count($connection->getQueryLog());
        try {
            $apoteker->delete();
            $this->fail('Operational actor deletion must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('user', $exception->errors());
            $this->assertStringContainsString('Nonaktifkan pengguna', $exception->errors()['user'][0]);
        } finally {
            $queries = array_slice($connection->getQueryLog(), $offset);
            if (! $wasLogging) {
                $connection->disableQueryLog();
            }
        }
        $this->assertSame([], array_values(array_filter($queries, fn ($query) => preg_match('/^\s*delete\b/i', $query['query']))));
        $this->assertSame($userBefore, $apoteker->fresh()->getAttributes());
        $this->assertSame($apoteker->id, $queue->fresh()->preparing_by);
        $this->assertSame($before, $snapshot());

        $apoteker->update(['status' => 'inactive']);
        $this->assertDatabaseHas('users', ['id' => $apoteker->id, 'status' => 'inactive']);
        $this->actingAs($apoteker)->get(route('apoteker.queue.index'))->assertRedirect(route('login'));
        $this->actingAs($apoteker)->post(route('apoteker.queue.transition', $queue), ['status' => 'ready'])
            ->assertRedirect(route('login'));
        try {
            $service->transition($queue, 'ready', $apoteker->id);
            $this->fail('Inactive pharmacist mutation must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame($before, $snapshot());
    }

    public function test_apoteker_cannot_use_clinical_pos_or_payment_mutations(): void
    {
        $this->actingAs($this->user('apoteker'))->get('/dokter/ui/rme')->assertForbidden();
        $this->actingAs($this->user('apoteker'))->get('/kasir')->assertForbidden();
        $this->actingAs($this->user('apoteker'))->get('/admin')->assertForbidden();
    }

    private function user(string $role, string $status = 'active'): User
    {
        return User::factory()->create(['role' => $role, 'status' => $status, 'email_verified_at' => now()]);
    }

    private function doctor(string $suffix): string
    {
        $id = 'DR-UI-'.$suffix;
        Dokter::create(['id_dokter' => $id, 'user_id' => $this->user('dokter')->id, 'spesialisasi' => 'umum']);

        return $id;
    }

    private function queue(string $suffix, string $date, int $number, string $status, ?string $doctor = null, bool $withDetails = true): array
    {
        $doctor ??= $this->doctor($suffix);
        $patient = 'PSN-UI-'.$suffix;
        DB::table('coas')->insertOrIgnore(['kode_akun' => '411', 'nama_akun' => 'Penjualan Obat', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pasiens')->insert(['id_pasien' => $patient, 'no_rm' => 'RM-'.$suffix, 'nama_pasien' => 'Pasien <'.$suffix.'>', 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'L', 'created_at' => now(), 'updated_at' => now()]);
        $rme = 'RME-UI-'.$suffix;
        DB::table('rmes')->insert(['id_rme' => $rme, 'id_pasien' => $patient, 'id_dokter' => $doctor, 'tgl_kunjungan' => $date, 'status_rme' => 'final', 'created_at' => now(), 'updated_at' => now()]);
        $eresep = EResep::create(['id_eresep' => 'ERSP-UI-'.$suffix, 'id_rme' => $rme, 'id_pasien' => $patient, 'source' => 'internal', 'tgl_eresep' => $date]);
        $eresep->forceFill(['status_eresep' => 'final'])->save();
        $item = Item::create(['id_item' => 'OBT-UI-'.$suffix, 'nama_item' => 'Obat '.$suffix, 'tipe_item' => 'obat', 'satuan' => 'tablet', 'harga_default' => 1000, 'stok' => 20, 'is_active' => true, 'kode_akun_pendapatan' => '411']);
        $eItem = EResepItem::create(['id_eresep' => $eresep->id_eresep, 'id_item' => $item->id_item, 'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => 'tablet', 'qty' => 10, 'dosis' => '1 tablet', 'aturan_pakai' => '3x sehari']);
        $trx = TransaksiPenjualan::create(['id_transaksi' => 'TRX-UI-'.$suffix, 'no_transaksi' => 'NO-UI-'.$suffix, 'id_pasien' => $patient, 'id_dokter' => $doctor, 'id_rme' => $rme, 'id_eresep' => $eresep->id_eresep, 'tgl_transaksi' => $date, 'status_pembayaran' => 'paid', 'total' => 600]);
        $trx->forceFill(['finalized_at' => now()])->save();
        if ($withDetails) {
            DetailTransaksi::create(['id_transaksi' => $trx->id_transaksi, 'id_item' => $item->id_item, 'eresep_item_id' => $eItem->id, 'nama_item_snapshot' => $item->nama_item, 'satuan_snapshot' => 'tablet', 'qty' => 6, 'harga_satuan' => 100, 'subtotal' => 600, 'kode_akun_pendapatan' => '411', 'source' => 'eresep']);
            Pembayaran::create(['id_pembayaran' => 'PB-UI-'.$suffix, 'id_transaksi' => $trx->id_transaksi, 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 600, 'net_amount' => 600, 'tgl_pembayaran' => now()]);
        }
        $queue = PrescriptionPickupQueue::create(['id_queue' => 'PHQ-UI-'.$suffix, 'id_transaksi' => $trx->id_transaksi, 'id_eresep' => $eresep->id_eresep, 'queue_date' => $date, 'queue_number' => $number, 'queued_at' => now(), 'status' => $status]);

        return compact('queue', 'trx', 'eresep', 'eItem', 'item');
    }
}
