<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BatchDUiPolishTest extends TestCase
{
    use RefreshDatabase;

    public static function accents(): array
    {
        return [
            ['admin', 'blue', 'admin.dashboard'],
            ['kasir', 'teal', 'kasir.dashboard'],
            ['dokter', 'indigo', 'dokter.ui.dashboard'],
            ['apoteker', 'emerald', 'apoteker.queue.index'],
        ];
    }

    #[DataProvider('accents')]
    public function test_shared_sidebar_uses_role_accent_without_recoloring_page_semantics(string $role, string $color, string $route): void
    {
        $user = User::factory()->create(['role' => $role, 'status' => 'active']);
        $this->actingAs($user);
        request()->setRouteResolver(fn () => Route::getRoutes()->getByName($route));
        $html = view('components.layouts.sidebar')->render();
        $this->assertStringContainsString('data-role-accent="'.$role.'"', $html);
        $this->assertStringContainsString('bg-'.$color.'-50 text-'.$color.'-700', $html);
        $this->assertSame(2, substr_count($html, 'from-'.$color.'-50/40')); // Desktop and mobile surfaces.
        $this->assertSame(2, substr_count($html, 'bg-white bg-gradient-to-b')); // Opaque base keeps mobile drawer light over its backdrop.
        $this->assertStringContainsString('ring-'.$color.'-100', $html);
        $this->assertStringContainsString(e($user->name), $html);
        $this->assertStringContainsString('data-pharmacy-brand', $html);
        $alert = view('components.ui.alert', ['type' => 'error', 'slot' => 'Important error'])->render();
        $this->assertStringContainsString('Important error', $alert);
        $this->assertStringNotContainsString('bg-'.$color.'-50', $alert);
    }

    #[DataProvider('accents')]
    public function test_long_role_pages_keep_viewport_shell_and_independent_scroll_regions(string $role, string $color, string $route): void
    {
        $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']));
        request()->setRouteResolver(fn () => Route::getRoutes()->getByName($route));
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
        $html = \Illuminate\Support\Facades\Blade::render('<x-layouts.app-shell><div style="height:5000px" data-long-content>Long role page</div></x-layouts.app-shell>');
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        $aside = $xpath->query('//aside')->item(0);
        foreach (['h-screen', 'max-h-screen', 'shrink-0', 'self-start', 'overflow-hidden'] as $class) $this->assertStringContainsString($class, $aside->getAttribute('class'));
        $this->assertSame(1, $xpath->query('//aside/div[contains(@class,"h-full") and contains(@class,"overflow-y-auto")]')->length);
        $this->assertSame(1, $xpath->query('//main[contains(@class,"min-h-0") and contains(@class,"overflow-y-auto")]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(@class,"fixed inset-0 z-40")]/div[contains(@class,"max-h-full") and contains(@class,"overflow-y-auto")]')->length);
        $this->assertSame(1, $xpath->query('//aside//form[@action="'.route('logout').'"]')->length);
        // Optional isolated browser fixture export, outside the repository.
        if ($directory = getenv('KAMARI_SIDEBAR_CAPTURE_DIR')) {
            file_put_contents($directory.'/'.$role.'.html', $html);
        }
    }

    public function test_admin_schedule_success_uses_shell_once(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        $message = 'Jadwal berhasil disimpan untuk verifikasi.';
        $html = $this->withSession(['success' => $message])->get(route('admin.schedules.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, $message));
    }
}
