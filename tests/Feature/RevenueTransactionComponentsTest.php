<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\LaporanPenjualanController;
use App\Models\DetailTransaksi;
use App\Models\User;
use App\Services\RevenueReportCategoryPresenter;
use App\Services\SalesReportPdfLayout;
use App\Services\TransactionComponentPresenter;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\JournalReportSchema;
use Tests\TestCase;

class RevenueTransactionComponentsTest extends TestCase
{
    public static function components(): array
    {
        return [
            'consultation' => [['id_item' => 'JSA001', 'nama_item_snapshot' => 'KONSULTASI DOKTER', 'kode_akun_pendapatan' => '412'], 'Konsultasi Dokter'],
            'treatment' => [['kode_akun_pendapatan' => '418'], 'Tindakan Medis'],
            'historical treatment mapping' => [['id_item' => 'JSA002', 'nama_item_snapshot' => 'TINDAKAN: NEBULIZER', 'kode_akun_pendapatan' => '412'], 'Tindakan Medis'],
            'lab' => [['kode_akun_pendapatan' => '413'], 'Laboratorium'],
            'historical lab mapping' => [['id_item' => 'JSA005', 'nama_item_snapshot' => 'LAB: CEK GULA DARAH', 'kode_akun_pendapatan' => '412'], 'Laboratorium'],
            'material' => [['kode_akun_pendapatan' => '417', 'rme_layanan_material_id' => 1], 'Bahan/Alat Medis'],
            'ordinary prescription' => [['kode_akun_pendapatan' => '411', 'eresep_item_id' => 1], 'Obat Siap Pakai'],
            'unknown medicine form' => [['kode_akun_pendapatan' => '411', 'item_type_snapshot' => 'obat'], 'Obat'],
            'legacy medicine missing type' => [['kode_akun_pendapatan' => '411'], 'Obat'],
            'ingredient' => [['kode_akun_pendapatan' => '411', 'racikan_component_type' => 'ingredient', 'e_resep_racikan_ingredient_id' => 1], 'Obat Racikan'],
            'group medicine' => [['kode_akun_pendapatan' => '411', 'e_resep_racikan_id' => 'R1'], 'Obat Racikan'],
            'fee only' => [['kode_akun_pendapatan' => '415', 'racikan_component_type' => 'fee'], 'Jasa Racik'],
            'packaging' => [['kode_akun_pendapatan' => '416', 'racikan_component_type' => 'packaging'], 'Bahan Kemasan'],
            'other service' => [['kode_akun_pendapatan' => '412'], 'Jasa Lainnya'],
            'no evidence' => [[], 'Komponen belum terklasifikasi'],
            'conflicting type' => [['kode_akun_pendapatan' => '411', 'item_type_snapshot' => 'jasa'], 'Komponen belum terklasifikasi'],
            'conflicting clinical identity' => [['id_item' => 'JSA001', 'nama_item_snapshot' => 'RAWAT LUKA', 'kode_akun_pendapatan' => '412'], 'Komponen belum terklasifikasi'],
            'conflicting account' => [['id_item' => 'JSA001', 'kode_akun_pendapatan' => '418'], 'Komponen belum terklasifikasi'],
            'ordinary plus ingredient' => [['kode_akun_pendapatan' => '411', 'eresep_item_id' => 1, 'e_resep_racikan_ingredient_id' => 2], 'Komponen belum terklasifikasi'],
            'wrong fee account' => [['kode_akun_pendapatan' => '411', 'racikan_component_type' => 'fee'], 'Komponen belum terklasifikasi'],
        ];
    }

    #[DataProvider('components')]
    public function test_component_evidence_and_fallbacks(array $detail, string $expected): void
    {
        $this->assertSame([$expected], app(TransactionComponentPresenter::class)->labels([$detail, $detail]));
    }

    public function test_stable_order_and_multiple_racikans_without_queries_or_master_reads(): void
    {
        JournalReportSchema::create();
        $details = collect(self::components())->take(14)->map(fn ($case) => new DetailTransaksi($case[0]));
        foreach ($details as $detail) {
            $detail->setRelation('item', new \App\Models\Item(['nama_item' => 'Master diubah', 'tipe_item' => 'lainnya', 'kode_akun_pendapatan' => '417']));
        }
        $before = serialize($details);
        DB::enableQueryLog();
        $presenter = app(TransactionComponentPresenter::class);
        $labels = $presenter->labels($details->reverse()->concat($details));
        $this->assertSame(['Konsultasi Dokter', 'Tindakan Medis', 'Laboratorium', 'Obat Siap Pakai', 'Obat Racikan',
            'Bahan/Alat Medis', 'Bahan Kemasan', 'Jasa Racik', 'Jasa Lainnya', 'Obat'], $labels);
        $this->assertSame($labels, $presenter->labels($details));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($before, serialize($details));
    }

    public function test_report_labels_dates_amounts_and_pdf_use_the_same_persisted_evidence(): void
    {
        $this->schema();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        Carbon::setTestNow(Carbon::parse('2026-11-05 12:00:00', 'Asia/Jakarta'));
        try {
            DB::table('items')->insert(['id_item' => 'JSA001', 'nama_item' => 'MASTER RENAMED', 'tipe_item' => 'obat', 'kode_akun_pendapatan' => '411', 'is_active' => false]);
            DB::table('transaksi_penjualans')->insert(['id_transaksi' => 'T', 'no_transaksi' => 'TRX-000031', 'tgl_transaksi' => '2026-11-04', 'diskon' => 10]);
            DB::table('pembayarans')->insert(['id_pembayaran' => 'P', 'id_transaksi' => 'T', 'tgl_pembayaran' => '2026-11-04 17:24:55',
                'metode_pembayaran' => 'qris', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 900000]);
            // Include all labels plus two distinct racikan groups, with no parent total rows.
            foreach (self::components() as $index => [$detail, $expected]) {
                if (in_array($index, ['no evidence', 'conflicting type', 'conflicting clinical identity', 'conflicting account', 'ordinary plus ingredient', 'wrong fee account'], true)) {
                    continue;
                }
                DB::table('detail_transaksis')->insert($detail + ['id_transaksi' => 'T', 'nama_item_snapshot' => 'Historical snapshot',
                    'kode_akun_pendapatan' => '', 'qty' => 1, 'harga_satuan' => 10000, 'subtotal' => 10000]);
            }
            $before = $this->snapshot();
            $response = $this->get(route('admin.laporan.penjualan'))->assertOk();
            $payload = $response->original->getData();
            $trx = $payload['transactions']->first();
            $expected = app(RevenueReportCategoryPresenter::class)->describe($trx->detailTransaksis);
            $this->assertSame('Konsultasi Dokter · Tindakan Medis · Laboratorium · Obat Siap Pakai · Obat Racikan', $expected);
            $this->assertContains('Jasa Racik', app(TransactionComponentPresenter::class)->labels($trx->detailTransaksis));
            $response->assertSee($expected)->assertSee('Total Transaksi Terbayar — 04/11/2026')
                ->assertSee('Total Transaksi Terbayar — November 2026')->assertDontSee('Hari Ini')->assertDontSee('MASTER RENAMED');
            $this->assertSame(140000, $trx->jumlah_bruto);
            $this->assertSame(14000, $trx->diskon_laporan);
            $this->assertSame(126000, $trx->jumlah_neto);
            $payload['periodLabel'] = 'Semua Periode';
            $this->pdfAssertions($payload, $expected);
            DB::table('pembayarans')->where('id_pembayaran', 'P')->update(['status_pembayaran' => 'settled_to_bank']);
            $settled = $this->get(route('admin.laporan.penjualan'))->assertOk()->original->getData();
            $this->assertSame($payload['dailyTotals'], $settled['dailyTotals']);
            // Only the isolated fixture's settlement status was changed; no posting action was invoked.
            DB::table('pembayarans')->where('id_pembayaran', 'P')->update(['status_pembayaran' => 'paid_by_customer']);
            $this->assertSame($before, $this->snapshot());
            $this->assertSame(0, DB::table('jurnal_entries')->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_empty_period_uses_the_requested_day_without_inventing_today(): void
    {
        $this->schema();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        $response = $this->get(route('admin.laporan.penjualan', ['from' => '2026-11-05', 'to' => '2026-11-05']))->assertOk();
        $response->assertSee('Total Transaksi Terbayar — 05/11/2026')->assertDontSee('Hari Ini');
        $this->assertSame(0, $response->viewData('dailyTotals')['total']);
        $this->assertSame('Komponen belum terklasifikasi', app(TransactionComponentPresenter::class)->describe([]));
    }

    public function test_multiple_racikan_groups_are_deduplicated_and_a_fee_is_not_medicine(): void
    {
        $p = app(TransactionComponentPresenter::class);
        $fee = ['kode_akun_pendapatan' => '415', 'racikan_component_type' => 'fee'];
        $this->assertSame(['Jasa Racik'], $p->labels([$fee]));
        $this->assertSame(['Komponen belum terklasifikasi'], $p->labels([
            ['nama_item_snapshot' => 'KONSULTASI DOKTER', 'kode_akun_pendapatan' => '418'],
        ]));
        $this->assertSame(['Obat Racikan', 'Jasa Racik'], $p->labels([
            ['kode_akun_pendapatan' => '411', 'e_resep_racikan_id' => 'R1'],
            ['kode_akun_pendapatan' => '411', 'e_resep_racikan_id' => 'R2'], $fee,
        ]));
        $this->assertSame(['Komponen belum terklasifikasi'], $p->labels([
            $fee + ['id_item' => 'JSA001', 'nama_item_snapshot' => 'KONSULTASI DOKTER'],
        ]));
    }

    public static function reportCategories(): array
    {
        $consultation = ['id_item' => 'JSA001', 'nama_item_snapshot' => 'KONSULTASI DOKTER', 'kode_akun_pendapatan' => '412'];
        $ordinary = ['kode_akun_pendapatan' => '411', 'eresep_item_id' => 1];
        $racikan = ['kode_akun_pendapatan' => '411', 'e_resep_racikan_id' => 'R1'];
        $fee = ['kode_akun_pendapatan' => '415', 'racikan_component_type' => 'fee'];
        $packaging = ['kode_akun_pendapatan' => '416', 'racikan_component_type' => 'packaging'];
        $material = ['kode_akun_pendapatan' => '417', 'rme_layanan_material_id' => 1];
        $contradictory = ['kode_akun_pendapatan' => '411', 'item_type_snapshot' => 'jasa'];

        return [
            'all primary categories ordered and deduplicated' => [[$fee, $material, $packaging, $racikan, $ordinary,
                ['kode_akun_pendapatan' => '413'], ['kode_akun_pendapatan' => '418'], $consultation, $racikan],
                'Konsultasi Dokter · Tindakan Medis · Laboratorium · Obat Siap Pakai · Obat Racikan'],
            'consultation with supporting materials' => [[$material, $consultation, $packaging], 'Konsultasi Dokter'],
            'racikan plus fee and packaging' => [[$fee, $packaging, $racikan], 'Obat Racikan'],
            'multiple racikan groups' => [[$racikan, ['kode_akun_pendapatan' => '411', 'e_resep_racikan_id' => 'R2'], $fee], 'Obat Racikan'],
            'ordinary and racikan' => [[$racikan, $ordinary, $fee], 'Obat Siap Pakai · Obat Racikan'],
            'fee alone is not racikan medicine' => [[$fee], 'Jasa Racik'],
            'packaging alone is not racikan medicine' => [[$packaging], 'Bahan Kemasan'],
            'secondary only retains specific evidence' => [[$fee, $material, $packaging, $fee], 'Bahan/Alat Medis · Bahan Kemasan · Jasa Racik'],
            'unknown medicine form remains unknown with fee' => [[['kode_akun_pendapatan' => '411'], $fee], 'Jasa Racik · Obat'],
            'unclassified service remains neutral' => [[['kode_akun_pendapatan' => '412']], 'Jasa Lainnya'],
            'contradictory snapshot remains uncertain' => [[$contradictory], 'Komponen belum terklasifikasi'],
            'primary evidence does not classify contradictory detail' => [[$consultation, $contradictory], 'Konsultasi Dokter'],
            'missing evidence remains uncertain' => [[[]], 'Komponen belum terklasifikasi'],
            'no details retain meaningful fallback' => [[], 'Komponen belum terklasifikasi'],
        ];
    }

    #[DataProvider('reportCategories')]
    public function test_report_categories_use_persisted_evidence_without_changing_details_and_match_html_pdf(array $details, string $expected): void
    {
        $this->schema();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => 'T', 'no_transaksi' => 'TRX-CATEGORIES', 'tgl_transaksi' => '2026-10-26']);
        DB::table('pembayarans')->insert(['id_pembayaran' => 'P', 'id_transaksi' => 'T', 'tgl_pembayaran' => '2026-10-26 12:00:00',
            'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer', 'gross_amount' => 10000]);
        foreach ($details as $detail) {
            DB::table('detail_transaksis')->insert($detail + ['id_transaksi' => 'T', 'kode_akun_pendapatan' => '', 'qty' => 1, 'harga_satuan' => 10000, 'subtotal' => 10000]);
        }
        $before = $this->snapshot();
        $response = $this->get(route('admin.laporan.penjualan'))->assertOk();
        $payload = $response->original->getData();
        $trx = $payload['transactions']->first();
        $full = app(TransactionComponentPresenter::class)->labels($trx->detailTransaksis);
        $this->assertNotSame('', $expected);
        $this->assertSame($expected, $trx->jenis_transaksi);
        foreach (explode(' · ', $expected) as $label) {
            $this->assertContains($label, $full, 'Display labels must come from the unchanged evidence classifier.');
        }
        $attributes = $trx->detailTransaksis->map->getAttributes()->all();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame($expected, app(RevenueReportCategoryPresenter::class)->describe($trx->detailTransaksis));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($attributes, $trx->detailTransaksis->map->getAttributes()->all());
        $this->assertSame($full, app(TransactionComponentPresenter::class)->labels($trx->detailTransaksis));
        (new ReflectionMethod(LaporanPenjualanController::class, 'applyPdfFields'))->invoke(app(LaporanPenjualanController::class), $payload['transactions']->getCollection());
        foreach ([$response->getContent(), view('admin.laporan.penjualan-pdf', $payload)->render(), view('kasir.laporan.penjualan-pdf', $payload)->render()] as $html) {
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
            $xpath = new \DOMXPath($dom);
            $cell = $xpath->query('//td[contains(@class,"transaction-components")]')->item(0);
            $this->assertNotNull($cell);
            $this->assertSame($expected, trim($cell->textContent));
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_report_query_count_is_bounded_and_does_not_load_item_masters(): void
    {
        $this->schema();
        $controller = app(LaporanPenjualanController::class);
        $filters = ['from' => null, 'to' => null, 'method' => null, 'q' => null];
        $counts = [];
        foreach ([1, 50] as $size) {
            foreach (range(1, $size) as $i) {
                DB::table('transaksi_penjualans')->updateOrInsert(['id_transaksi' => 'T'.$i], ['no_transaksi' => 'TRX-'.$i, 'tgl_transaksi' => '2026-11-04']);
                DB::table('pembayarans')->updateOrInsert(['id_pembayaran' => 'P'.$i], ['id_transaksi' => 'T'.$i, 'tgl_pembayaran' => '2026-11-04 17:00:00',
                    'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer']);
                DB::table('detail_transaksis')->insert(['id_transaksi' => 'T'.$i, 'kode_akun_pendapatan' => '411', 'qty' => 1, 'harga_satuan' => 100, 'subtotal' => 100]);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $rows = (new ReflectionMethod($controller, 'buildReportQuery'))->invoke($controller, $filters)->get();
            (new ReflectionMethod($controller, 'applyReportFields'))->invoke($controller, $rows);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $counts[] = count($queries);
            $this->assertFalse(collect($queries)->contains(fn ($q) => str_contains($q['query'], 'from "items"')));
        }
        $this->assertSame($counts[0], $counts[1]);
        $this->assertSame(3, $counts[1]);
    }

    private function schema(): void
    {
        JournalReportSchema::create();
        Schema::table('detail_transaksis', function (Blueprint $table) {
            foreach (['item_type_snapshot', 'racikan_component_type', 'e_resep_racikan_id'] as $column) {
                $table->string($column)->nullable();
            }
            foreach (['eresep_item_id', 'e_resep_racikan_ingredient_id', 'rme_layanan_id', 'rme_layanan_material_id'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
        });
    }

    private function snapshot(): string
    {
        return collect(['transaksi_penjualans', 'pembayarans', 'detail_transaksis', 'jurnal_entries'])
            ->mapWithKeys(fn ($table) => [$table => DB::table($table)->get()->toJson()])->toJson();
    }

    private function pdfAssertions(array $payload, string $expected): void
    {
        $rows = $payload['transactions']->getCollection();
        // PDF controllers apply these same mappings to the unpaginated collection.
        (new ReflectionMethod(LaporanPenjualanController::class, 'applyPdfFields'))->invoke(app(LaporanPenjualanController::class), $rows);
        foreach (['admin', 'kasir'] as $role) {
            $html = view($role.'.laporan.penjualan-pdf', $payload)->render();
            $this->assertStringContainsString($expected, $html);
        }
        $pdf = app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', $payload);
        $text = '';
        $end = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $pdf->setCallbacks([['event' => 'end_document', 'f' => $end], ['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$text) {
            if ($frame->get_node() instanceof \DOMText) {
                $text .= $frame->get_node()->nodeValue;
                $position = $frame->get_position();
                $this->assertLessThanOrEqual($canvas->get_width() - 12 * 72 / 25.4, $position['x'] + $frame->get_margin_width());
            }
        }]]);
        $pdf->render();
        foreach (explode(' · ', $expected) as $label) {
            $this->assertStringContainsString(preg_replace('/\s+/u', '', $label), preg_replace('/\s+/u', '', $text));
        }
        $this->assertStringContainsString('126.000', $text);
        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }
}
