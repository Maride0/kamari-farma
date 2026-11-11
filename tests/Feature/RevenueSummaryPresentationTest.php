<?php

namespace Tests\Feature;

use App\Services\SalesReportPdfLayout;
use DOMDocument;
use DOMXPath;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RevenueSummaryPresentationTest extends TestCase
{
    public static function document(): array
    {
        return ['periodLabel' => '01/10/2026 - 31/10/2026', 'billTotal' => 7231264,
            'accounting' => ['net' => 4489264, 'recorded' => 4493891, 'discount' => 4627,
                'account_warnings' => [], 'other_accounts' => [],
                'coverage' => ['covered_count' => 25, 'payment_count' => 25, 'flagged_count' => 0,
                    'receipts' => 7231264, 'doctor_liability' => 2742000, 'covered_receipts' => 7231264,
                    'excluded_receipts' => 0, 'difference' => 0, 'legacy_count' => 0, 'diagnostics' => []]]];
    }

    private function warningDocument(): array
    {
        $document = self::document();
        $document['billTotal'] += 100;
        $c = &$document['accounting']['coverage'];
        $c['payment_count'] = 26;
        $c['flagged_count'] = 1;
        $c['receipts'] += 100;
        $c['excluded_receipts'] = 100;
        $c['legacy_count'] = 1;
        $c['diagnostics'] = [['payment_id' => str_repeat('PB-WARNING-', 12), 'transaction_id' => 'TRX-WARNING',
            'reason' => 'Jurnal pembayaran belum tersedia', 'difference' => 100]];
        $document['accounting']['account_warnings'] = ['Nama akun perlu diperiksa menurut dokumen historis.'];

        return $document;
    }

    private function indeterminateDocument(): array
    {
        $document = self::document();
        $document['billTotal'] = 100;
        $document['accounting']['net'] = $document['accounting']['recorded'] = $document['accounting']['discount'] = 0;
        $document['accounting']['coverage'] = ['covered_count' => 0, 'payment_count' => 1, 'flagged_count' => 1,
            'receipts' => 100, 'doctor_liability' => 0, 'covered_receipts' => 0, 'excluded_receipts' => 100,
            'difference' => 0, 'legacy_count' => 0,
            'diagnostics' => [['payment_id' => 'PB-MISSING', 'transaction_id' => 'TRX-MISSING', 'reason' => 'Jurnal pembayaran belum tersedia', 'difference' => 100]]];

        return $document;
    }

    public function test_three_equal_compact_cards_without_routine_reconciliation_and_with_pdf_parity(): void
    {
        $document = self::document();
        $before = serialize($document);
        $html = view('shared.reports.revenue-accounting-summary', $document)->render();
        $pdf = view('shared.reports.revenue-accounting-summary', $document + ['accountingPdf' => true])->render();
        $this->assertSame($this->text($html), $this->text($pdf));
        foreach (['Ringkasan Pendapatan', 'Pendapatan Apotek', 'Pembayaran Pelanggan', 'Porsi Honor Dokter',
            'Rp 4.489.264', 'Rp 7.231.264', 'Rp 2.742.000'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertSame(1, $this->xpath($html)->query('//div[@data-revenue-cards]')->length);
        $this->assertSame(3, $this->xpath($html)->query('//div[@data-revenue-cards]/div')->length);
        foreach (['Rekonsiliasi Jurnal', 'Terekonsiliasi', 'Pendapatan sebelum potongan', 'Potongan penjualan (akun 414)', 'Selisih rekonsiliasi', 'Cakupan Jurnal', 'Rincian cakupan dan catatan akuntansi', 'Seluruh pembayaran terpilih', 'Kewajiban diakui, bukan pembayaran honor', 'Pendapatan dari transaksi terpilih; bukan laba bersih atau seluruh pendapatan periode akrual.'] as $removed) {
            $this->assertStringNotContainsString($removed, $html);
            $this->assertStringNotContainsString($removed, $pdf);
        }
        $this->assertSame(0, $this->xpath($html)->query('//details|//summary')->length);
        $this->assertSame(0, $this->xpath($html)->query('//details[@open]')->length);
        $this->assertSame(0, $this->xpath($pdf)->query('//details|//summary')->length);
        $this->assertStringNotContainsString('#eff6ff', $html);
        $this->assertSame($before, serialize($document));
    }

    public function test_warnings_are_prominent_and_all_existing_diagnostics_are_preserved(): void
    {
        foreach ([$this->warningDocument(), $this->indeterminateDocument()] as $document) {
            $html = view('shared.reports.revenue-accounting-summary', $document)->render();
            $pdf = view('shared.reports.revenue-accounting-summary', $document + ['accountingPdf' => true])->render();
            $this->assertSame($this->text($html), $this->text($pdf));
            $this->assertStringNotContainsString('Terekonsiliasi', $this->text($html));
            $this->assertSame(1, $this->xpath($html)->query('//*[@role="alert"]')->length);
            $this->assertSame(0, $this->xpath($html)->query('//details|//summary')->length);
            foreach ($document['accounting']['coverage']['diagnostics'] as $issue) {
                foreach (['payment_id', 'transaction_id', 'reason'] as $key) {
                    $this->assertStringContainsString($issue[$key], $pdf);
                }
            }
        }
        $this->assertStringContainsString('Belum dapat ditentukan', $html);
        $warning = view('shared.reports.revenue-accounting-summary', $this->warningDocument())->render();
        $this->assertStringContainsString('Nama akun perlu diperiksa', $warning);
        $this->assertStringContainsString('Jurnal di luar referensi pembayaran tidak digabungkan', $warning);
    }

    public function test_nonzero_reconciliation_is_not_presented_as_reconciled(): void
    {
        $document = self::document();
        $document['accounting']['coverage']['difference'] = 50;
        $html = view('shared.reports.revenue-accounting-summary', $document)->render();
        $this->assertStringContainsString('Angka perlu diperiksa', $html);
        $this->assertStringContainsString('Rp 50', $html);
        $this->assertStringNotContainsString('Terekonsiliasi', $this->text($html));
    }

    public function test_metadata_warnings_remain_visible_even_when_journal_amounts_reconcile(): void
    {
        $document = self::document();
        $document['accounting']['account_warnings'] = ['Nama akun berbeda dari label standar.'];
        $html = view('shared.reports.revenue-accounting-summary', $document)->render();
        $this->assertStringNotContainsString('Terekonsiliasi', $this->text($html));
        $this->assertStringContainsString('Nama akun berbeda', $html);
        $this->assertSame(1, $this->xpath($html)->query('//*[@role="alert"]')->length);
        $this->assertSame(0, $this->xpath($html)->query('//details|//summary')->length);
    }

    public function test_pdf_renders_reference_values_and_diagnostics_without_overflow_or_interactive_controls(): void
    {
        foreach ([self::document(), $this->warningDocument(), $this->indeterminateDocument()] as $summary) {
            $document = $summary + SalesReportPdfLayoutTest::document(2);
            $html = view('admin.laporan.penjualan-pdf', $document)->render();
            $this->assertSame(0, $this->xpath($html)->query('//details|//summary')->length);
            $pdf = app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', $document);
            $text = '';
            $end = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
            $pdf->setCallbacks([['event' => 'end_document', 'f' => $end], ['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$text) {
                if ($frame->get_node() instanceof \DOMText && trim($frame->get_node()->nodeValue) !== '') {
                    $text .= $frame->get_node()->nodeValue.' ';
                    $position = $frame->get_position();
                    $this->assertGreaterThanOrEqual(0, $position['x']);
                    $this->assertLessThanOrEqual($canvas->get_width() - 12 * 72 / 25.4 + 1, $position['x'] + $frame->get_margin_width());
                    $this->assertLessThanOrEqual($canvas->get_height() - 30, $position['y'] + $frame->get_margin_height());
                }
            }]]);
            $pdf->render();
            $this->assertStringStartsWith('%PDF-', $pdf->output());
            if ($summary['accounting']['coverage']['flagged_count'] === 0) {
                foreach (['Rp 4.489.264', 'Rp 7.231.264', 'Rp 2.742.000'] as $value) {
                    $this->assertStringContainsString($value, $text);
                }
            } else {
                $this->assertStringContainsString('Jurnal pembayaran belum tersedia', $text);
            }
        }
    }

    public function test_equal_typography_dimensions_and_responsive_cards_in_headless_chrome(): void
    {
        $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
        if (! is_executable($chrome)) {
            $this->markTestSkipped('Local Chrome is unavailable.');
        }
        $html = '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0;background:#f8fafc;font-family:Arial,sans-serif}.fixture{max-width:1056px;margin:auto;padding:16px;}</style></head><body><main class="fixture">';
        foreach ([self::document(), $this->warningDocument(), $this->indeterminateDocument()] as $document) {
            $html .= view('shared.reports.revenue-accounting-summary', $document)->render();
        }
        $html .= <<<'JS'
</main><script>
(async()=>{
 const output=document.createElement('pre');output.id='revenue-browser-result';document.body.appendChild(output);
 const checks=[];const check=(name,ok)=>{if(!ok)throw Error(name);checks.push(name);};
 try{
  const roots=[...document.querySelectorAll('[data-revenue-summary]')];
  check('three presentation states rendered',roots.length===3);
  check('no reconciliation or disclosures in healthy report',!roots[0].querySelector('details')&&!roots[0].textContent.includes('Rekonsiliasi Jurnal'));
  check('warnings are visible without a disclosure',!!roots[1].querySelector('[role=alert]')&&!!roots[2].querySelector('[role=alert]'));
  check('warning details retained',roots[1].textContent.includes('TRX-WARNING')&&roots[1].textContent.includes('Nama akun perlu diperiksa'));
  check('indeterminate amount explicit',roots[2].querySelector('[data-recognized-revenue]').textContent.includes('Belum dapat ditentukan'));
  for(const root of roots){
   const cards=[...root.querySelector('[data-revenue-cards]').children];
   check('exactly three cards',cards.length===3);
   const rects=cards.map(n=>n.getBoundingClientRect());
   check('cards share dimensions',rects.every(r=>Math.abs(r.width-rects[0].width)<1&&Math.abs(r.height-rects[0].height)<1));
   check('three columns or stacked',innerWidth<=767?rects[1].top>=rects[0].bottom&&rects[2].top>=rects[1].bottom:rects.every(r=>Math.abs(r.top-rects[0].top)<1));
   const sizes=cards.map(n=>parseFloat(getComputedStyle(n.querySelector('.rs-money')).fontSize));
   check('equal compact typography',sizes.every(s=>s===14));
   check('no decorative first border',cards.every(n=>parseFloat(getComputedStyle(n).borderTopWidth)===1));
   check('cards fit viewport',cards.every(n=>n.getBoundingClientRect().right<=innerWidth&&n.scrollWidth<=n.clientWidth+1));
  }
  check('page fits viewport',document.documentElement.scrollWidth<=innerWidth+1);
  output.textContent=JSON.stringify({ok:true,checks,width:innerWidth});
 }catch(error){output.textContent=JSON.stringify({ok:false,error:error.stack,checks,width:innerWidth});}
})();
</script></body></html>
JS;
        $directory = sys_get_temp_dir().'/kamari-summary-preview-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            file_put_contents($directory.'/fixture.html', $html);
            $browser = new Process([$chrome, '--headless', '--disable-gpu', '--disable-background-networking', '--no-first-run',
                '--no-default-browser-check', '--user-data-dir='.$directory.'/profile', '--remote-debugging-port=0', 'about:blank']);
            $browser->start();
            try {
                $portFile = $directory.'/profile/DevToolsActivePort';
                for ($i = 0; $i < 150 && ! is_file($portFile); $i++) {
                    usleep(20000);
                }
                $this->assertFileExists($portFile);
                $port = trim(file($portFile)[0]);
                foreach ([320, 390, 768, 1280] as $width) {
                    $process = new Process(['node', base_path('tests/Browser/revenue-dashboard.mjs'), $port, $directory.'/fixture.html', (string) $width]);
                    $process->setTimeout(20);
                    $process->mustRun();
                    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                    $this->assertTrue($result['ok'], json_encode($result));
                    $this->assertSame($width, $result['width']);
                }
            } finally {
                $browser->stop();
            }
        } finally {
            (new Filesystem)->deleteDirectory($directory);
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);

        return new DOMXPath($dom);
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/u', ' ', trim($this->xpath($html)->query('//section[@data-revenue-summary]')->item(0)->textContent));
    }
}
