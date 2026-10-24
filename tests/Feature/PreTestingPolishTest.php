<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Item;
use App\Models\Pasien;
use App\Models\User;
use App\Services\DoctorScheduleService;
use App\Services\VisitRegistrationQueueService;
use App\Services\VisitRegistrationRecordService;
use App\View\CashierError;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PreTestingPolishTest extends TestCase
{
    use RefreshDatabase;

    public static function sorts(): array
    {
        return [['price_asc', 'harga_default', 'asc'], ['price_desc', 'harga_default', 'desc'],
            ['stock_asc', 'stok', 'asc'], ['stock_desc', 'stok', 'desc']];
    }

    #[DataProvider('sorts')]
    public function test_item_sorting_precedes_pagination_and_preserves_search(string $sort, string $column, string $direction): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        foreach (Item::where('tipe_item', 'obat')->orderBy('id_item')->get() as $index => $item) {
            $item->update(['stok' => $index + 1]);
        }
        $expected = Item::where('tipe_item', 'obat')->where('id_item', 'like', '%OBT%')
            ->orderBy($column, $direction)->orderBy('nama_item')->orderBy('id_item')->pluck('id_item')->all();
        foreach (['admin.items.index', 'kasir.items.index'] as $route) {
            foreach ([1, 2] as $page) {
                $response = $this->get(route($route, ['sort' => $sort, 'q' => 'OBT', 'tipe_item' => 'obat', 'page' => $page]))->assertOk();
                $this->assertSame(array_slice($expected, ($page - 1) * 10, 10), $response->viewData('items')->pluck('id_item')->all());
                $this->assertStringContainsString('sort='.$sort, $response->viewData('items')->url(2));
            }
        }
    }

    public function test_item_default_order_invalid_sort_and_sortable_headers(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $expected = Item::where('tipe_item', 'obat')->where('id_item', 'like', '%OBT%')
            ->where('is_active', true)->orderBy('nama_item')->orderBy('id_item')->pluck('id_item')->all();

        foreach (['admin.items.index', 'kasir.items.index'] as $route) {
            $default = $this->get(route($route, ['q' => 'OBT', 'tipe_item' => 'obat', 'is_active' => '1']))->assertOk();
            $this->assertSame(array_slice($expected, 0, 10), $default->viewData('items')->pluck('id_item')->all());
            $this->assertNull($default->viewData('sort'));

            $invalid = $this->get(route($route, ['q' => 'OBT', 'tipe_item' => 'obat', 'is_active' => '1', 'sort' => 'stock_desc; DROP TABLE items']))->assertOk();
            $this->assertSame(array_slice($expected, 0, 10), $invalid->viewData('items')->pluck('id_item')->all());
            $this->assertNull($invalid->viewData('sort'));

            $response = $this->get(route($route, [
                'q' => 'OBT', 'tipe_item' => 'obat', 'is_active' => '1', 'sort' => 'price_asc', 'page' => 2,
            ]))->assertOk()->assertDontSee('id="item-sort"', false);
            $xpath = new \DOMXPath($this->dom($response->getContent()));
            $this->assertSame(0, $xpath->query('//select[@name="sort"]')->length);

            $price = $xpath->query('//a[@data-sort-column="price"]')->item(0);
            $this->assertSame('ascending', $price->parentNode->getAttribute('aria-sort'));
            $this->assertSame('↑', trim($xpath->query('.//*[@data-sort-indicator]', $price)->item(0)->textContent));
            $this->assertSortLink($price->getAttribute('href'), 'price_desc');

            $stock = $xpath->query('//a[@data-sort-column="stock"]')->item(0);
            $this->assertSame('none', $stock->parentNode->getAttribute('aria-sort'));
            $this->assertSame(0, $xpath->query('.//*[@data-sort-indicator]', $stock)->length);
            $this->assertSortLink($stock->getAttribute('href'), 'stock_asc');

            parse_str((string) parse_url($response->viewData('items')->url(1), PHP_URL_QUERY), $paginationQuery);
            $this->assertSame('price_asc', $paginationQuery['sort']);
            $this->assertSame('OBT', $paginationQuery['q']);

            $priceDescending = $this->get(route($route, ['sort' => 'price_desc']))->assertOk();
            $priceDescendingXpath = new \DOMXPath($this->dom($priceDescending->getContent()));
            $priceDescendingLink = $priceDescendingXpath->query('//a[@data-sort-column="price"]')->item(0);
            $this->assertSame('descending', $priceDescendingLink->parentNode->getAttribute('aria-sort'));
            $this->assertSame('↓', trim($priceDescendingXpath->query('.//*[@data-sort-indicator]', $priceDescendingLink)->item(0)->textContent));
            parse_str((string) parse_url(html_entity_decode($priceDescendingLink->getAttribute('href')), PHP_URL_QUERY), $priceDescendingQuery);
            $this->assertSame('price_asc', $priceDescendingQuery['sort']);

            $stockAscending = $this->get(route($route, ['sort' => 'stock_asc']))->assertOk();
            $stockAscendingXpath = new \DOMXPath($this->dom($stockAscending->getContent()));
            $stockAscendingLink = $stockAscendingXpath->query('//a[@data-sort-column="stock"]')->item(0);
            $this->assertSame('ascending', $stockAscendingLink->parentNode->getAttribute('aria-sort'));
            $this->assertSame('↑', trim($stockAscendingXpath->query('.//*[@data-sort-indicator]', $stockAscendingLink)->item(0)->textContent));
            parse_str((string) parse_url(html_entity_decode($stockAscendingLink->getAttribute('href')), PHP_URL_QUERY), $stockAscendingQuery);
            $this->assertSame('stock_desc', $stockAscendingQuery['sort']);
        }
    }

    private function assertSortLink(string $url, string $expectedSort): void
    {
        parse_str((string) parse_url(html_entity_decode($url), PHP_URL_QUERY), $query);
        $this->assertSame($expectedSort, $query['sort']);
        $this->assertSame('OBT', $query['q']);
        $this->assertSame('obat', $query['tipe_item']);
        $this->assertSame('1', $query['is_active']);
        $this->assertSame('2', (string) $query['page']);
    }

    private function dom(string $html): \DOMDocument
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return $dom;
    }

    public function test_queue_search_filters_by_patient_name_and_rm_without_changing_true_head_or_kpis(): void
    {
        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-20 13:05', 'Asia/Jakarta'));
        $this->actingAs(User::factory()->create(['role' => 'kasir', 'status' => 'active']));
        $doctor = Dokter::create(['id_dokter' => 'DKT001', 'user_id' => User::factory()->create(['role' => 'dokter', 'status' => 'active'])->id]);
        $schedule = app(DoctorScheduleService::class)->save($doctor, ['weekday' => 2, 'start_time' => '13:00', 'end_time' => '15:30']);
        $rows = [];
        foreach (['Alpha', 'Beta'] as $name) {
            $patient = Pasien::create(['id_pasien' => 'P-'.$name, 'no_rm' => 'RM-'.$name, 'nama_pasien' => $name, 'tgl_lahir' => '1990-01-01', 'jenis_kelamin' => 'P']);
            $row = app(VisitRegistrationRecordService::class)->create($patient, $doctor, $schedule, '2026-10-20');
            app(VisitRegistrationQueueService::class)->checkIn($row);
            $rows[] = $row;
        }
        foreach (['Beta', 'RM-Beta', '002', 'D01A002'] as $search) {
            $response = $this->get(route('kasir.antrean.index', ['q' => $search]))->assertOk();
            $this->assertSame([$rows[1]->id_registrasi], $response->viewData('reservations')->modelKeys());
            $this->assertNotContains($rows[1]->id_registrasi, $response->viewData('callableRegistrationIds'));
            $this->assertSame(2, (int) $response->viewData('queueKpis')->waiting);
        }
        $this->get(route('kasir.antrean.index', ['q' => 'Missing']))->assertOk()->assertViewHas('reservations', fn ($rows) => $rows->isEmpty());
    }

    public function test_pos_errors_preserve_domain_shortages_but_hide_storage_details(): void
    {
        $controller = app(\App\Http\Controllers\Kasir\KasirPosController::class);
        $method = new \ReflectionMethod($controller, 'cashierMessage');
        $shortage = "Stok tidak mencukupi untuk memproses kunjungan ini.\nObat — dibutuhkan 7 TABLET, tersedia 3 TABLET";
        $this->assertSame($shortage, $method->invoke($controller, new \RuntimeException($shortage)));
        $this->assertStringNotContainsString('SQLSTATE', $method->invoke($controller, new \PDOException('SQLSTATE secret query')));
        $this->assertSame('Pilih satuan yang valid.', CashierError::message(
            \Illuminate\Validation\ValidationException::withMessages(['item' => 'Pilih satuan yang valid.'])
        ));
        $this->assertSame('QRIS belum dapat dibuat. Coba kembali atau hubungi admin.',
            CashierError::message(new \RuntimeException('Gagal membuat transaksi Midtrans: HTTP 500 internal response')));
        $this->assertStringNotContainsString('RuntimeException',
            CashierError::message(new \RuntimeException('RuntimeException in /vendor/package/File.php:10')));
    }

    public function test_shared_topbar_does_not_repeat_page_context_and_strength_form_trims_only_zeros(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $header = view('components.layouts.topbar', ['title' => 'Items Tambah Item', 'slot' => ''])->render();
        $this->assertStringNotContainsString('Items Tambah Item', $header);
        $this->assertStringContainsString('Profile', $header);
        $this->get(route('admin.items.edit', 'OBT039'))->assertOk()->assertSee('Kekuatan Obat')
            ->assertSee('value="500"', false)->assertDontSee('value="500.000000"', false);
        $item = Item::findOrFail('OBT039');
        $item->update(['strength_value' => '0.123456']);
        $this->get(route('admin.items.edit', $item))->assertOk()->assertSee('value="0.123456"', false);
        $this->assertSame('0,12', \App\View\RacikanPresentation::number('0.123456'));
        $this->assertSame('0,67', \App\View\RacikanPresentation::number('0.666666666667'));
    }
}
