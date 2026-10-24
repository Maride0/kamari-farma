<?php

namespace Tests\Feature;

use App\Models\Dokter;
use App\Models\Kasir;
use App\Models\User;
use App\Services\DoctorHonorSettlementPdfLayout;
use App\Services\GeneralJournalPdfLayout;
use App\Services\GeneralLedgerPdfLayout;
use App\Services\PrescriptionPdfLayout;
use App\Services\SalesReportPdfLayout;
use Dompdf\Canvas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KamariBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_guest_pages_show_kamari_logo_and_title_instead_of_generic_svg(): void
    {
        config(['app.name' => 'Laravel']); // Existing local environment must not leak into browser titles.
        foreach (['login', 'password.request'] as $route) {
            $this->assertGuestBranding($this->get(route($route))->assertOk()->getContent());
        }
        $this->assertGuestBranding($this->get(route('password.reset', ['token' => 'test-token', 'email' => 'demo@example.test']))->assertOk()->getContent());
        $user = User::factory()->create(['role' => 'admin', 'status' => 'active', 'email_verified_at' => null]);
        $this->actingAs($user);
        foreach (['password.confirm', 'verification.notice'] as $route) {
            $this->assertGuestBranding($this->get(route($route))->assertOk()->getContent());
        }
    }

    #[DataProvider('roles')]
    public function test_active_role_layouts_keep_user_identity_and_shared_branding(string $role, string $route): void
    {
        config(['app.name' => 'Laravel']);
        $user = User::factory()->create(['name' => 'Demo '.$role, 'role' => $role, 'status' => 'active']);
        if ($role === 'kasir') {
            Kasir::create(['id_kasir' => 'KS-BRAND', 'user_id' => $user->id, 'shift_jaga' => 1]);
        }
        if ($role === 'dokter') {
            Dokter::create(['id_dokter' => 'DK-BRAND', 'user_id' => $user->id]);
        }
        $html = $this->actingAs($user)->get(route($route))->assertOk()->assertSee('Demo '.$role)->getContent();
        $this->assertStringContainsString('data-pharmacy-brand', $html);
        $this->assertStringContainsString(asset('images/logo-kamari.png'), $html);
        $this->assertStringNotContainsString('Laravel</title>', $html);
        $this->assertStringContainsString('Kamari Farma</title>', $html);
        $this->assertStringContainsString('sidebar-collapsed', $html);
        $this->assertStringContainsString(strtoupper($role), $html);
        if ($role === 'kasir') {
            $html = $this->get(route('kasir.pos.index'))->assertOk()->assertSee('Demo kasir')->getContent();
            $this->assertStringContainsString(asset('images/logo-kamari.png'), $html);
            $this->assertStringContainsString('<title>Kasir - Apotek Kamari Farma</title>', $html);
            $this->assertStringContainsString('Kembali ke Dashboard', $html);
            $this->assertStringNotContainsString('data-pharmacy-brand', $html);
        }
    }

    public static function roles(): array
    {
        return [['admin', 'admin.dashboard'], ['kasir', 'kasir.dashboard'], ['dokter', 'dokter.ui.dashboard'], ['apoteker', 'apoteker.queue.index']];
    }

    #[DataProvider('reports')]
    public function test_pdf_logo_is_local_embedded_once_on_first_page_and_never_in_continuation(string $kind): void
    {
        [$pdf, $view, $document] = match ($kind) {
            'prescription' => [app(PrescriptionPdfLayout::class)->render(PrescriptionPdfLayoutTest::document()), 'dokter.ui.eresep_pdf', PrescriptionPdfLayoutTest::document()],
            'honor' => [app(DoctorHonorSettlementPdfLayout::class)->render(DoctorHonorSettlementPdfLayoutTest::document()), 'admin.laporan.doctor-honor-settlement-pdf', DoctorHonorSettlementPdfLayoutTest::document()],
            'journal' => [app(GeneralJournalPdfLayout::class)->render('admin.laporan.jurnal-umum-pdf', GeneralJournalPdfLayoutTest::document()), null, null],
            'ledger' => [app(GeneralLedgerPdfLayout::class)->render(AdminLedgerPdfTest::document()), null, null],
            'sales' => [app(SalesReportPdfLayout::class)->render('admin.laporan.penjualan-pdf', SalesReportPdfLayoutTest::document()), 'admin.laporan.penjualan-pdf', SalesReportPdfLayoutTest::document()],
        };
        if ($view) {
            $html = view($view, $document)->render();
            $this->assertSame(1, substr_count($html, public_path('images/logo-kamari.png')));
            $this->assertStringContainsString($kind === 'prescription' ? 'width: 25mm; height: auto;' : 'width: 32mm; height: auto;', $html);
        }
        $callback = $pdf->getDomPDF()->getCallbacks()['end_document'][0];
        $images = [];
        $pdf->setCallbacks([
            ['event' => 'end_document', 'f' => $callback],
            ['event' => 'end_frame', 'f' => function ($frame, Canvas $canvas) use (&$images): void {
                $node = $frame->get_node();
                if ($node instanceof \DOMElement && $node->tagName === 'img') {
                    $images[] = [$canvas->get_page_number(), $node->getAttribute('src')];
                    $this->assertLessThan($canvas->get_height() - 30, $frame->get_position()['y'] + $frame->get_margin_height());
                }
            }],
        ]);
        $pdf->render();
        $this->assertGreaterThanOrEqual(2, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $bytes = $pdf->output();
        $this->assertStringStartsWith('%PDF-', $bytes);
        if ($kind === 'journal') {
            $this->assertSame([], $images);
            $this->assertStringNotContainsString('/Subtype /Image', $bytes);
        } else {
            $this->assertSame([[1, public_path('images/logo-kamari.png')]], $images);
            $this->assertStringContainsString('/Subtype /Image', $bytes);
        }
    }

    public static function reports(): array
    {
        return [['prescription'], ['honor'], ['journal'], ['ledger'], ['sales']];
    }

    private function assertGuestBranding(string $html): void
    {
        $this->assertStringContainsString('<title>Apotek Kamari Farma</title>', $html);
        $this->assertStringContainsString(asset('images/logo-kamari.png'), $html);
        $this->assertStringContainsString('max-w-[240px]', $html);
        $this->assertStringNotContainsString('viewBox="0 0 316 316"', $html);
    }
}
