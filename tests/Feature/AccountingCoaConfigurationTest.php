<?php

namespace Tests\Feature;

use App\Models\Coa;
use App\Models\Setting;
use App\Services\AccountingAccountResolver;
use App\Services\PaymentService;
use Database\Seeders\CoaSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class AccountingCoaConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase_c_accounts_are_seeded_with_expected_categories(): void
    {
        (new CoaSeeder())->run();

        $this->assertDatabaseHas('coas', [
            'kode_akun' => '111',
            'nama_akun' => 'Kas / Bank',
            'tipe' => 'aset',
        ]);
        $this->assertDatabaseHas('coas', ['kode_akun' => '112', 'nama_akun' => 'Bank', 'tipe' => 'aset']);
        $this->assertDatabaseHas('coas', ['kode_akun' => '113', 'nama_akun' => 'Dana QRIS dalam Settlement', 'tipe' => 'aset']);
        $this->assertDatabaseHas('coas', ['kode_akun' => '521', 'nama_akun' => 'Beban MDR QRIS', 'tipe' => 'beban']);
    }

    public function test_settings_seed_defaults_and_resolver_use_configured_codes(): void
    {
        (new CoaSeeder())->run();
        (new SettingSeeder())->run();
        $resolver = app(AccountingAccountResolver::class);

        $this->assertSame('111', $resolver->cash());
        $this->assertSame('112', $resolver->bank());
        $this->assertSame('113', $resolver->qrisSettlement());
        $this->assertSame('521', $resolver->mdrExpense());
        $this->assertSame('0.007', Setting::get('qris_mdr_percent'));

        Setting::set('coa_kas_code', '112');
        $this->assertSame('112', $resolver->cash());
    }

    public function test_resolver_rejects_a_configured_code_that_does_not_exist(): void
    {
        Coa::create(['kode_akun' => '111', 'nama_akun' => 'Kas / Bank', 'tipe' => 'aset']);
        Setting::set('coa_bank_code', '999');

        $this->expectException(RuntimeException::class);
        app(AccountingAccountResolver::class)->bank();
    }

    public function test_mdr_rate_uses_one_authoritative_setting_with_point_zero_zero_seven_default(): void
    {
        (new SettingSeeder())->run();
        $method = new ReflectionMethod(PaymentService::class, 'computeMdr');
        $method->setAccessible(true);
        $service = app(PaymentService::class);

        $this->assertSame(700, $method->invoke($service, 100000));

        Setting::set('qris_mdr_percent', '0.01');
        $this->assertSame(1000, $method->invoke($service, 100000));
    }

    public function test_qris_journal_remains_unimplemented_in_preparation_phase(): void
    {
        $this->assertSame([], app(\App\Services\PaymentJournalService::class)->postQrisSettlement(
            new \App\Models\Pembayaran(['id_pembayaran' => 'PAY-PREP'])
        )->all());
        $this->assertDatabaseCount('jurnal_entries', 0);
    }
}
