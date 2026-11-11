<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\LaporanAkuntansiController;
use App\Models\JurnalEntry;
use App\Models\User;
use App\Services\JournalDescriptionPresenter;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\JournalReportSchema;
use Tests\TestCase;

class JournalDescriptionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        JournalReportSchema::create();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        DB::table('transaksi_penjualans')->insert(['id_transaksi' => 'T', 'no_transaksi' => 'TRX-000029', 'tgl_transaksi' => '2026-10-25']);
        DB::table('pembayarans')->insert(['id_pembayaran' => 'P', 'id_transaksi' => 'T', 'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer']);
    }

    public static function accounts(): array
    {
        return [
            ['111', 'D', 'Penerimaan kas'], ['411', 'K', 'pendapatan obat'],
            ['412', 'K', 'pendapatan jasa'], ['413', 'K', 'pendapatan laboratorium'],
            ['418', 'K', 'pendapatan tindakan medis'], ['415', 'K', 'pendapatan jasa racik'],
            ['416', 'K', 'pendapatan bahan kemasan'], ['417', 'K', 'pendapatan bahan/alat medis'],
            ['414', 'D', 'Potongan penjualan tercatat'], ['212', 'K', 'kewajiban honor dokter'],
        ];
    }

    #[DataProvider('accounts')]
    public function test_payment_account_lines_are_specific_and_traceable(string $code, string $side, string $expected): void
    {
        $id = $this->line('payment', 'P', $code, $side);
        $before = $this->snapshot();
        $result = $this->present();
        $this->assertStringContainsString($expected, $result['rows'][$id]['journal']);
        $this->assertStringContainsString('TRX-000029', $result['rows'][$id]['journal']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_cash_event_and_complete_counterparts_survive_single_account_filter(): void
    {
        $cash = $this->line('payment', 'P', '111', 'D');
        $this->line('payment', 'P', '411', 'K');
        $result = app(JournalDescriptionPresenter::class)->present(JurnalEntry::where('kode_akun', '111')->get());
        $this->assertSame('Pembayaran tunai penjualan obat', $result['groups']['payment|P']['event']);
        $this->assertSame('Akun lawan: 411 — Penjualan Obat', $result['rows'][$cash]['counterparts']);
        $this->line('payment', 'P', '412', 'K');
        $result = app(JournalDescriptionPresenter::class)->present(JurnalEntry::where('kode_akun', '111')->get());
        $this->assertSame('Akun lawan dalam jurnal: 411 — Penjualan Obat; 412 — Pendapatan Jasa Konsultasi', $result['rows'][$cash]['counterparts']);
    }

    public function test_qris_customer_payment_mdr_and_payout_have_distinct_meanings(): void
    {
        DB::table('pembayarans')->update(['metode_pembayaran' => 'qris']);
        $asset = $this->line('payment', 'P', '113', 'D');
        $mdr = $this->line('payment', 'P', '521', 'D');
        $bank = $this->line('qris_payout', 'P', '112', 'D');
        $out = $this->line('qris_payout', 'P', '113', 'K');
        $result = $this->present();
        $this->assertSame('Pembayaran pelanggan melalui QRIS', $result['groups']['payment|P']['event']);
        $this->assertStringContainsString('Pengakuan dana QRIS', $result['rows'][$asset]['journal']);
        $this->assertStringContainsString('beban MDR QRIS', $result['rows'][$mdr]['journal']);
        $this->assertSame('Pemindahan dana QRIS ke bank', $result['groups']['qris_payout|P']['event']);
        $this->assertStringContainsString('Penerimaan dana QRIS ke Bank', $result['rows'][$bank]['movement']);
        $this->assertStringContainsString('Pemindahan dana QRIS ke Bank', $result['rows'][$out]['movement']);
        $this->assertStringNotContainsString('pendapatan', $result['rows'][$bank]['movement']);
        $this->assertStringContainsString('113', $result['rows'][$bank]['counterparts']);
    }

    public function test_settlement_uses_historical_snapshots_and_indonesian_period(): void
    {
        DB::table('doctor_fee_settlements')->insert(['id' => 1, 'doctor_id' => 'D', 'doctor_name_snapshot' => 'dr. Alya Saat Dibayar',
            'period_year' => 2026, 'period_month' => 10, 'payment_source' => 'bank', 'payment_account_code' => '112',
            'payment_account_name_snapshot' => 'Bank Saat Dibayar', 'settlement_reference' => 'HF-SNAPSHOT']);
        $debit = $this->line('doctor_fee_settlement', 'HF-SNAPSHOT', '212', 'D', settlement: 1);
        $credit = $this->line('doctor_fee_settlement', 'HF-SNAPSHOT', '112', 'K', settlement: 1);
        DB::table('coas')->where('kode_akun', '112')->update(['nama_akun' => 'Bank Diubah']);
        DB::table('users')->insert(['name' => 'Dokter Diubah']);
        $before = $this->snapshot();
        $result = $this->present();
        $event = $result['groups']['doctor_fee_settlement|HF-SNAPSHOT']['event'];
        $this->assertSame('Pembayaran honor dr. Alya Saat Dibayar periode Oktober 2026 melalui Bank Saat Dibayar', $event);
        $this->assertStringContainsString('Pelunasan utang honor', $result['rows'][$debit]['movement']);
        $this->assertStringContainsString('Pengeluaran Bank Saat Dibayar untuk pembayaran honor', $result['rows'][$credit]['movement']);
        $this->assertStringContainsString('112 — Bank Saat Dibayar', $result['rows'][$debit]['counterparts']);
        $this->assertStringContainsString('HF-SNAPSHOT', $result['rows'][$debit]['movement']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_missing_references_manual_and_legacy_entries_retain_original_facts(): void
    {
        $missing = $this->line('payment', 'MISSING', '411', 'K', description: 'Catatan historis khusus');
        $manual = $this->line('adjustment', 'MANUAL', '111', 'D', description: 'Koreksi kas sesuai dokumen');
        $legacy = $this->line('revenue', 'T', '411', 'K');
        $empty = $this->line('adjustment', 'EMPTY', '999', 'D', description: '');
        $result = $this->present();
        $this->assertSame('Catatan historis khusus — MISSING', $result['rows'][$missing]['journal']);
        $this->assertSame('Koreksi kas sesuai dokumen — MANUAL', $result['rows'][$manual]['journal']);
        $this->assertStringContainsString('TRX-000029', $result['rows'][$legacy]['journal']);
        $this->assertSame('Pengakuan penjualan', $result['groups']['revenue|T']['event']);
        $this->assertStringContainsString('akun 999', $result['rows'][$empty]['journal']);
    }

    public function test_a_mismatched_settlement_link_cannot_supply_another_doctors_snapshot(): void
    {
        DB::table('doctor_fee_settlements')->insert(['id' => 1, 'doctor_name_snapshot' => 'UNRELATED DOCTOR',
            'period_year' => 2026, 'period_month' => 10, 'settlement_reference' => 'HF-OTHER']);
        $id = $this->line('doctor_fee_settlement', 'HF-MISSING', '212', 'D', description: 'Honor menurut dokumen lama', settlement: 1);
        $result = $this->present();
        $this->assertSame('Honor menurut dokumen lama — HF-MISSING', $result['rows'][$id]['movement']);
        $this->assertStringNotContainsString('UNRELATED DOCTOR', json_encode($result));
    }

    public function test_cash_honor_settlement_and_its_reversal_are_direction_aware(): void
    {
        DB::table('doctor_fee_settlements')->insert(['id' => 1, 'doctor_id' => 'D', 'doctor_name_snapshot' => 'dr. Saat Dibayar',
            'period_year' => 2026, 'period_month' => 10, 'payment_source' => 'cash', 'payment_account_code' => '111',
            'payment_account_name_snapshot' => 'Kas', 'settlement_reference' => 'HF-CASH']);
        $cash = $this->line('doctor_fee_settlement', 'HF-CASH', '111', 'K', settlement: 1);
        $this->line('doctor_fee_settlement', 'HF-CASH', '212', 'D', settlement: 1);
        $reversal = $this->line('doctor_fee_settlement', 'HF-CASH', '212', 'K', settlement: 1);
        $inflow = $this->line('doctor_fee_settlement', 'HF-CASH', '111', 'D', settlement: 1);
        $result = $this->present();
        $this->assertStringContainsString('Pengeluaran kas untuk pembayaran honor', $result['rows'][$cash]['movement']);
        $this->assertStringContainsString('melalui Kas', $result['groups']['doctor_fee_settlement|HF-CASH']['event']);
        $this->assertStringContainsString('Mutasi', $result['rows'][$reversal]['movement']);
        $this->assertStringContainsString('Mutasi', $result['rows'][$inflow]['movement']);
        $this->assertStringNotContainsString('Pengakuan utang', $result['rows'][$reversal]['movement']);
    }

    public function test_filtered_journal_and_ledger_use_complete_context_without_changing_visible_rows(): void
    {
        $cash = $this->line('payment', 'P', '111', 'D');
        $this->line('payment', 'P', '411', 'K');
        $this->line('payment', 'P', '412', 'K');
        $before = $this->snapshot();
        $journal = $this->get(route('admin.laporan.jurnal-umum', ['kode_akun' => '111']))->assertOk();
        $this->assertSame([$cash], $journal->viewData('entriesByGroup')['payment|P']->modelKeys());
        $this->assertSame('Pembayaran tunai pelanggan', $journal->viewData('groupDisplays')['payment|P']['event_description']);
        $ledger = $this->get(route('admin.laporan.buku-besar', ['kode_akun' => '111']))->assertOk();
        $this->assertSame([$cash], $ledger->viewData('entries')->pluck('id')->all());
        $ledger->assertSee('Akun lawan dalam jurnal: 411')->assertSee('412');
        $this->assertSame($before, $this->snapshot());
    }

    public static function reversals(): array
    {
        return [['111', 'K'], ['113', 'K'], ['212', 'D'], ['411', 'D'], ['414', 'K'], ['521', 'K']];
    }

    #[DataProvider('reversals')]
    public function test_reversals_use_neutral_direction_instead_of_assuming_an_increase(string $code, string $side): void
    {
        $id = $this->line('payment', 'P', $code, $side);
        $text = $this->present()['rows'][$id]['movement'];
        $this->assertStringContainsString('Mutasi '.($side === 'D' ? 'debit' : 'kredit'), $text);
        $this->assertStringNotContainsString('Penambahan', $text);
    }

    public function test_journal_html_and_pdf_share_line_descriptions_and_do_not_add_patient_context(): void
    {
        $this->line('payment', 'P', '111', 'D');
        $this->line('payment', 'P', '411', 'K');
        DB::table('pasiens')->insert(['id_pasien' => 'PAT', 'nama_pasien' => 'PRIVATE PATIENT']);
        DB::table('transaksi_penjualans')->update(['id_pasien' => 'PAT']);
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk();
        $data = $response->viewData('entriesByGroup');
        $filters = ['from' => null, 'to' => null, 'q' => null, 'kode_akun' => null, 'ref_type' => null];
        $payload = (new ReflectionMethod(LaporanAkuntansiController::class, 'buildJurnalUmumPayload'))->invoke(app(LaporanAkuntansiController::class), $filters, false);
        $html = view('admin.laporan.jurnal-umum-pdf', $payload + ['filters' => $filters])->render();
        foreach ($data['payment|P'] as $entry) {
            $this->assertStringContainsString($entry->display_keterangan, $response->getContent());
            $this->assertStringContainsString($entry->display_keterangan, $html);
        }
        $this->assertStringNotContainsString('PRIVATE PATIENT', $html);
        $this->assertSame(['debit' => 100, 'credit' => 100, 'balanced' => true], $payload['groupTotals']['payment|P']);
    }

    public function test_ledger_labels_and_balances_are_identical_in_html_and_pdf_payloads(): void
    {
        $id = $this->line('payment', 'P', '111', 'D');
        $this->line('payment', 'P', '411', 'K');
        $before = $this->snapshot();
        $filters = ['from' => '2026-10-01', 'to' => '2026-10-31', 'q' => null, 'kode_akun' => '111', 'ref_type' => null];
        $controller = app(LaporanAkuntansiController::class);
        $method = new ReflectionMethod($controller, 'buildAdminLedgerPayload');
        $html = $method->invoke($controller, $filters, true);
        $pdf = $method->invoke($controller, $filters, false);
        $this->assertSame($html['ledgerReferences'], $pdf['ledgerReferences']);
        $this->assertSame([$id => 100], $html['runningBalances']);
        $this->assertSame($html['runningBalances'], $pdf['runningBalances']);
        $this->assertStringContainsString('411', $html['ledgerReferences'][$id]['reference']);
        $this->assertStringStartsWith('%PDF-', app(\App\Services\GeneralLedgerPdfLayout::class)->render($pdf)->output());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_presenter_queries_are_bounded_as_the_number_of_events_grows(): void
    {
        $this->line('payment', 'P', '411', 'K');
        DB::enableQueryLog();
        $this->present();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        foreach (range(1, 70) as $index) {
            $this->line('payment', 'P'.$index, '411', 'K');
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->present();
        $this->assertSame($count, count(DB::getQueryLog()));
        $this->assertLessThanOrEqual(4, $count);
        DB::disableQueryLog();
    }

    public static function transactionReferences(): array
    {
        return [
            'short legacy' => ['TRX-7', 'TRX-000007'],
            'legacy without separator' => ['TRX7', 'TRX-000007'],
            'canonical' => ['TRX-000029', 'TRX-000029'],
            'long numeric identity is not truncated' => ['TRX-1234567', 'TRX-1234567'],
            'nonnumeric' => ['TRX-LEGACY-A7', 'TRX-LEGACY-A7'],
        ];
    }

    #[DataProvider('transactionReferences')]
    public function test_transaction_references_are_consistent_in_html_pdf_and_line_descriptions(string $stored, string $expected): void
    {
        DB::table('transaksi_penjualans')->update(['no_transaksi' => $stored]);
        $this->line('payment', 'P', '111', 'D');
        $this->line('payment', 'P', '411', 'K');
        $before = $this->snapshot();
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk();
        $display = $response->viewData('groupDisplays')['payment|P'];
        $this->assertSame($expected, $display['display_ref']);
        $this->assertSame($expected, \App\View\JournalPdfContext::group('payment|P', $display, ['id' => 1])['reference']);
        $filters = ['from' => null, 'to' => null, 'q' => null, 'kode_akun' => null, 'ref_type' => null];
        $payload = (new ReflectionMethod(LaporanAkuntansiController::class, 'buildJurnalUmumPayload'))
            ->invoke(app(LaporanAkuntansiController::class), $filters, false);
        $pdfHtml = view('admin.laporan.jurnal-umum-pdf', $payload + ['filters' => $filters])->render();
        $response->assertSee($expected);
        $this->assertStringContainsString($expected, $pdfHtml);
        foreach ($payload['entriesByGroup']['payment|P'] as $entry) {
            $this->assertStringContainsString(' — '.$expected, $entry->display_keterangan);
            $this->assertStringContainsString($entry->display_keterangan, $response->getContent());
            $this->assertStringContainsString($entry->display_keterangan, $pdfHtml);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($stored, DB::table('transaksi_penjualans')->value('no_transaksi'));
    }

    public static function serviceSnapshots(): array
    {
        return [
            'consultation' => [[['JSA001', 'KONSULTASI DOKTER', '412']], true],
            'mixed' => [[['JSA001', 'KONSULTASI DOKTER', '412'], ['JSA002', 'RAWAT LUKA', '412']], false],
            'other service' => [[['JSA002', 'RAWAT LUKA', '412']], false],
            'missing name' => [[['JSA001', null, '412']], false],
            'missing identity' => [[[null, 'KONSULTASI DOKTER', '412']], false],
            'missing details' => [[], false],
            'contradictory identity' => [[['JSA001', 'RAWAT LUKA', '412']], false],
            'remapped snapshot' => [[['JSA001', 'KONSULTASI DOKTER', '418']], false],
        ];
    }

    #[DataProvider('serviceSnapshots')]
    public function test_service_wording_requires_exclusive_historical_consultation_evidence(array $details, bool $specific): void
    {
        foreach ($details as [$item, $name, $account]) {
            DB::table('detail_transaksis')->insert(['id_transaksi' => 'T', 'id_item' => $item,
                'nama_item_snapshot' => $name, 'kode_akun_pendapatan' => $account,
                'qty' => 1, 'harga_satuan' => 100, 'subtotal' => 100]);
        }
        DB::table('items')->insert(['id_item' => 'JSA001', 'nama_item' => 'RENAMED MASTER',
            'kode_akun_pendapatan' => '418', 'is_active' => false]);
        $credit = $this->line('payment', 'P', '412', 'K');
        $debit = $this->line('payment', 'P', '412', 'D');
        $legacy = $this->line('revenue', 'T', '412', 'K');
        $manual = $this->line('manual', 'M', '412', 'K', description: 'Koreksi sesuai dokumen');
        $before = $this->snapshot();
        $result = $this->present();
        $suffix = $specific ? ' jasa konsultasi dokter' : ' jasa';
        $this->assertSame('Pengakuan pendapatan'.$suffix.' — TRX-000029', $result['rows'][$credit]['journal']);
        $this->assertSame('Pendapatan'.$suffix.' — TRX-000029', $result['rows'][$credit]['movement']);
        $this->assertStringStartsWith('Mutasi debit Pendapatan Jasa Konsultasi', $result['rows'][$debit]['journal']);
        $this->assertSame('Pengakuan pendapatan jasa — TRX-000029', $result['rows'][$legacy]['journal']);
        $this->assertSame('Koreksi sesuai dokumen — M', $result['rows'][$manual]['journal']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_verified_service_descriptions_are_shared_by_admin_and_cashier_report_templates(): void
    {
        DB::table('detail_transaksis')->insert(['id_transaksi' => 'T', 'id_item' => 'JSA001',
            'nama_item_snapshot' => 'KONSULTASI DOKTER', 'kode_akun_pendapatan' => '412',
            'qty' => 1, 'harga_satuan' => 100, 'subtotal' => 100]);
        $this->line('payment', 'P', '111', 'D');
        $this->line('payment', 'P', '412', 'K');
        $before = $this->snapshot();
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk();
        $response->assertSee('Pengakuan pendapatan jasa konsultasi dokter');
        $payload = $response->original->getData();
        foreach (['admin', 'kasir'] as $role) {
            $pdfHtml = view($role.'.laporan.jurnal-umum-pdf', $payload)->render();
            $this->assertStringContainsString('Pengakuan pendapatan jasa konsultasi dokter', $pdfHtml);
        }
        $this->get(route('admin.laporan.buku-besar', ['kode_akun' => '412']))
            ->assertOk()->assertSee('Pendapatan jasa konsultasi dokter');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_consultation_context_is_batched_across_verified_payments(): void
    {
        $counts = [];
        foreach ([1, 30] as $size) {
            foreach (range(1, $size) as $n) {
                DB::table('transaksi_penjualans')->updateOrInsert(['id_transaksi' => 'T'.$n], ['no_transaksi' => 'TRX-'.$n, 'tgl_transaksi' => '2026-10-25']);
                DB::table('pembayarans')->updateOrInsert(['id_pembayaran' => 'P'.$n], ['id_transaksi' => 'T'.$n,
                    'metode_pembayaran' => 'cash', 'status_pembayaran' => 'paid_by_customer']);
                $this->line('payment', 'P'.$n, '412', 'K');
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->present();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $counts[] = count($queries);
            $this->assertCount(1, array_filter($queries, fn ($q) => str_contains($q['query'], 'from "detail_transaksis"')));
        }
        $this->assertSame($counts[0], $counts[1]);
        $this->assertLessThanOrEqual(4, $counts[1]);
    }

    public static function honorSources(): array
    {
        return [
            'historical cash' => ['cash', '111', 'Kas / Bank', 'Kas', 'kas'],
            'historical bank' => ['bank', '112', 'Bank Saat Dibayar', 'Bank Saat Dibayar', 'Bank Saat Dibayar'],
            'configured bank account uses persisted account' => ['bank', '119', 'Bank Operasional Lama', 'Bank Operasional Lama', 'Bank Operasional Lama'],
            'missing source does not infer cash from label' => [null, '111', 'Kas', '', 'dana'],
            'unknown source' => ['unknown', '111', 'Kas / Bank', '', 'dana'],
            'cash contradicts bank account' => ['cash', '112', 'Bank', '', 'dana'],
            'bank contradicts cash account' => ['bank', '111', 'Kas / Bank', '', 'dana'],
        ];
    }

    #[DataProvider('honorSources')]
    public function test_honor_source_evidence_and_hf_deduplication_have_html_pdf_and_ledger_parity(
        ?string $source, string $code, string $snapshot, string $via, string $outflow
    ): void {
        DB::table('coas')->where('kode_akun', '111')->update(['nama_akun' => 'Kas / Bank']);
        if (! DB::table('coas')->where('kode_akun', $code)->exists()) {
            DB::table('coas')->insert(['kode_akun' => $code, 'nama_akun' => 'Current account name', 'tipe' => 'aset']);
        }
        DB::table('doctor_fee_settlements')->insert(['id' => 1, 'doctor_id' => 'DKT001',
            'doctor_name_snapshot' => 'dr. M. Ario Bagus Baskoro', 'period_year' => 2026, 'period_month' => 10,
            'payment_source' => $source, 'payment_account_code' => $code,
            'payment_account_name_snapshot' => $snapshot, 'settlement_reference' => 'HF-HISTORICAL']);
        $debit = $this->line('doctor_fee_settlement', 'HF-HISTORICAL', '212', 'D', settlement: 1);
        $credit = $this->line('doctor_fee_settlement', 'HF-HISTORICAL', $code, 'K', settlement: 1);
        $before = [$this->snapshot(), DB::table('doctor_fee_settlements')->get()->toJson(), DB::table('coas')->get()->toJson()];
        $honor = 'dr. M. Ario Bagus Baskoro periode Oktober 2026';
        $expected = [$debit => 'Pelunasan utang honor '.$honor,
            $credit => 'Pengeluaran '.$outflow.' untuk pembayaran honor '.$honor];
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk();
        $payload = $response->original->getData();
        $display = $payload['groupDisplays']['doctor_fee_settlement|HF-HISTORICAL'];
        $this->assertSame('Pembayaran honor '.$honor.($via ? ' melalui '.$via : ''), $display['event_description']);
        $this->assertSame('HF-HISTORICAL', $display['display_ref']);
        $response->assertSee('Referensi Utama')->assertSee('HF-HISTORICAL');
        $pdfHtml = view('admin.laporan.jurnal-umum-pdf', $payload)->render();
        $this->assertStringContainsString($display['event_description'], $pdfHtml);
        $this->assertStringContainsString('HF-HISTORICAL', $pdfHtml);
        foreach ($payload['entriesByGroup']['doctor_fee_settlement|HF-HISTORICAL'] as $entry) {
            $this->assertSame($expected[$entry->id], $entry->display_keterangan);
            $response->assertSee($entry->display_keterangan);
            $this->assertStringContainsString($entry->display_keterangan, $pdfHtml);
        }
        $this->assertStringNotContainsString(' — HF-HISTORICAL', $response->getContent());
        $this->assertStringNotContainsString(' — HF-HISTORICAL', $pdfHtml);
        $this->assertSame(['debit' => 100, 'credit' => 100, 'balanced' => true], $payload['groupTotals']['doctor_fee_settlement|HF-HISTORICAL']);
        $this->assertStringStartsWith('%PDF-', app(\App\Services\GeneralJournalPdfLayout::class)->render('admin.laporan.jurnal-umum-pdf', $payload)->output());

        $filters = ['from' => '2026-10-01', 'to' => '2026-10-31', 'kode_akun' => $code];
        $ledgerResponse = $this->get(route('admin.laporan.buku-besar', $filters))->assertOk();
        $ledger = $ledgerResponse->original->getData();
        $this->assertSame($expected[$credit].' — HF-HISTORICAL', $ledger['ledgerReferences'][$credit]['label']);
        $this->assertSame(-100, $ledger['runningBalances'][$credit]);
        if ($code === '111') {
            $this->assertSame('Kas / Bank', $ledger['selectedCoa']->nama_akun);
            $this->assertSame('Kas / Bank', $payload['entriesByGroup']['doctor_fee_settlement|HF-HISTORICAL']->firstWhere('id', $credit)->coa->nama_akun);
        }
        $ledgerPdf = (new ReflectionMethod(LaporanAkuntansiController::class, 'buildAdminLedgerPayload'))
            ->invoke(app(LaporanAkuntansiController::class), $filters + ['q' => null, 'ref_type' => null], false);
        $this->assertSame($ledger['ledgerReferences'], $ledgerPdf['ledgerReferences']);
        $this->assertSame($ledger['runningBalances'], $ledgerPdf['runningBalances']);
        $this->assertStringStartsWith('%PDF-', app(\App\Services\GeneralLedgerPdfLayout::class)->render($ledgerPdf)->output());
        $this->assertSame($before, [$this->snapshot(), DB::table('doctor_fee_settlements')->get()->toJson(), DB::table('coas')->get()->toJson()]);
    }

    public function test_manual_honor_description_keeps_its_literal_hf_reference(): void
    {
        DB::table('doctor_fee_settlements')->insert(['id' => 1, 'doctor_id' => 'D', 'doctor_name_snapshot' => 'dr. Snapshot',
            'period_year' => 2026, 'period_month' => 10, 'payment_source' => 'cash', 'payment_account_code' => '111',
            'payment_account_name_snapshot' => 'Kas / Bank', 'settlement_reference' => 'HF-MANUAL']);
        $manual = 'Catatan petugas — HF-MANUAL — pertahankan sesuai dokumen';
        $id = $this->line('doctor_fee_settlement', 'HF-MANUAL', '212', 'D', description: $manual, settlement: 1);
        $this->line('doctor_fee_settlement', 'HF-MANUAL', '111', 'K', settlement: 1);
        $result = $this->present();
        $this->assertSame($manual, $result['rows'][$id]['journal']);
        $this->assertSame($manual, $result['rows'][$id]['movement']);
        $response = $this->get(route('admin.laporan.jurnal-umum'))->assertOk()->assertSee($manual);
        $this->assertStringContainsString($manual, view('admin.laporan.jurnal-umum-pdf', $response->original->getData())->render());
        $this->assertSame($manual, DB::table('jurnal_entries')->where('id', $id)->value('keterangan'));
    }

    public function test_conflicting_journal_account_cannot_verify_a_cash_method(): void
    {
        DB::table('doctor_fee_settlements')->insert(['id' => 1, 'doctor_id' => 'D', 'doctor_name_snapshot' => 'dr. Snapshot',
            'period_year' => 2026, 'period_month' => 10, 'payment_source' => 'cash', 'payment_account_code' => '111',
            'payment_account_name_snapshot' => 'Kas / Bank', 'settlement_reference' => 'HF-CONFLICT']);
        $this->line('doctor_fee_settlement', 'HF-CONFLICT', '212', 'D', settlement: 1);
        $id = $this->line('doctor_fee_settlement', 'HF-CONFLICT', '112', 'K', settlement: 1);
        $result = $this->present();
        $this->assertSame('Pembayaran honor dr. Snapshot periode Oktober 2026', $result['groups']['doctor_fee_settlement|HF-CONFLICT']['event']);
        $this->assertSame('Pengeluaran dana untuk pembayaran honor dr. Snapshot periode Oktober 2026', $result['rows'][$id]['journal']);
    }

    private function line(string $type, string $reference, string $code, string $side, string $description = 'Original persisted description', ?int $settlement = null): int
    {
        if ($type === 'doctor_fee_settlement' && $description === 'Original persisted description' && $settlement !== null) {
            $record = DB::table('doctor_fee_settlements')->find($settlement);
            $description = 'Pencairan honor dokter '.$record->doctor_name_snapshot.' ('.$record->doctor_id.') periode '
                .sprintf('%02d/%04d', $record->period_month, $record->period_year);
        }
        // Match Eloquent's date serialization in SQLite (MySQL DATE coerces it automatically).
        return DB::table('jurnal_entries')->insertGetId(['tgl_jurnal' => '2026-10-25 00:00:00', 'ref_type' => $type, 'ref_id' => $reference,
            'kode_akun' => $code, 'posisi_dr_cr' => $side, 'nominal' => 100, 'keterangan' => $description, 'doctor_fee_settlement_id' => $settlement]);
    }

    private function present(): array
    {
        return app(JournalDescriptionPresenter::class)->present(JurnalEntry::all());
    }

    private function snapshot(): string
    {
        return DB::table('jurnal_entries')->orderBy('id')->get()->toJson();
    }
}
