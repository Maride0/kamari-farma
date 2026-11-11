<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Satuan;
use App\Models\User;
use App\Services\MedicineStrengthService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MedicineStrengthSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MedicineStrengthMasterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::where('role', 'admin')->sole());
    }

    private function payload(Item $item, array $extra = []): array
    {
        return array_merge(['nama_item' => $item->nama_item, 'tipe_item' => $item->tipe_item,
            'harga_default' => (string) $item->harga_default, 'stok' => $item->stok,
            'is_active' => 1, 'satuan_utama' => $item->sellingUnit()->satuan->kode], $extra);
    }

    public function test_fresh_seed_has_exactly_ten_reviewed_items_and_preserves_other_master_values_on_repeat(): void
    {
        $service = app(MedicineStrengthService::class);
        $this->assertSame(10, Item::where('dose_calculation_enabled', true)->count());
        foreach (MedicineStrengthSeeder::DEMO as $id => [$name, $value, $denominator]) {
            $item = Item::findOrFail($id);
            $this->assertTrue($service->eligible($item));
            $this->assertSame($denominator, $item->strength_denominator_unit);
            $this->assertSame('MG', $item->strength_unit);
            $this->assertSame((string) \Brick\Math\BigDecimal::of($value)->toScale(6), $item->strength_value);
        }
        foreach (['OBT002', 'OBT009', 'OBT015', 'OBT023', 'OBT024', 'OBT033', 'OBT003', 'OBT001'] as $id) {
            $item = Item::findOrFail($id);
            $this->assertFalse($service->eligible($item));
            $this->assertNull($item->strength_value);
            $this->assertFalse($item->dose_calculation_enabled);
        }
        // A supported custom admin configuration must survive the demo seeder.
        $custom = Item::findOrFail('OBT038');
        $service->saveAdminInput($custom, ['strength_value' => '40', 'strength_unit' => 'mg', 'dose_calculation_enabled' => true]);
        $before = DB::table('items')->orderBy('id_item')->get()->toJson();
        $units = DB::table('item_units')->orderBy('id')->get()->toJson();
        $this->seed(MedicineStrengthSeeder::class);
        $this->assertSame($before, DB::table('items')->orderBy('id_item')->get()->toJson());
        $this->assertSame($units, DB::table('item_units')->orderBy('id')->get()->toJson());
        $this->assertSame('500 mg/TABLET', $service->format(Item::findOrFail('OBT039')));
        $this->assertSame('0,75 mg/KAPLET', $service->format(Item::findOrFail('OBT036')));
    }

    public function test_admin_create_derives_denominator_and_preserves_decimal_strings(): void
    {
        $this->post(route('admin.items.store'), ['nama_item' => 'Reviewed demo', 'tipe_item' => 'obat',
            'harga_default' => '1000', 'stok' => 10, 'is_active' => 1, 'satuan_utama' => 'kaplet',
            'strength_value' => '0.750001', 'strength_unit' => 'mg', 'strength_denominator_unit' => 'BOTOL',
            'dose_calculation_enabled' => 1])->assertSessionHasNoErrors();
        $item = Item::where('nama_item', 'Reviewed demo')->sole();
        $this->assertSame('0.750001', $item->strength_value);
        $this->assertSame('MG', $item->strength_unit);
        $this->assertSame('KAPLET', $item->strength_denominator_unit);
        $this->assertTrue(app(MedicineStrengthService::class)->eligible($item));
    }

    public function test_create_form_renders_browser_parseable_supported_strength_units(): void
    {
        $html = $this->get(route('admin.items.create'))->assertOk()->getContent();
        $dom = new \DOMDocument;
        $this->assertTrue(@$dom->loadHTML($html));

        $field = (new \DOMXPath($dom))->query('//fieldset[@data-strength-section]')->item(0);
        $this->assertNotNull($field);
        $supportedUnits = json_decode($field->getAttribute('data-strength-supported-units'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['TABLET', 'KAPLET', 'KAPSUL'], $supportedUnits);
    }

    public function test_only_tablet_kaplet_and_kapsul_base_units_accept_structured_strength(): void
    {
        foreach (['tablet', 'kaplet', 'kapsul'] as $unit) {
            $name = 'Strength '.$unit;
            $this->post(route('admin.items.store'), ['nama_item' => $name, 'tipe_item' => 'obat',
                'harga_default' => '1000', 'stok' => 10, 'is_active' => 1, 'satuan_utama' => $unit,
                'strength_value' => '500', 'strength_unit' => 'mg', 'dose_calculation_enabled' => 1])
                ->assertSessionHasNoErrors();
            $item = Item::where('nama_item', $name)->sole();
            $this->assertSame(strtoupper($unit), $item->strength_denominator_unit);
            $this->assertTrue($item->dose_calculation_enabled);
            $this->get(route('admin.items.edit', $item))->assertSee('data-strength-supported="1"', false);
        }
    }

    public function test_unsupported_units_normalize_on_create_and_unconfigured_edit_unit_is_rejected_safely(): void
    {
        foreach (['botol', 'strip'] as $unit) {
            $name = 'Unsupported '.$unit;
            $this->post(route('admin.items.store'), ['nama_item' => $name, 'tipe_item' => 'obat',
                'harga_default' => '1000', 'stok' => 10, 'is_active' => 1, 'satuan_utama' => $unit,
                'strength_value' => '500', 'strength_unit' => 'mg', 'dose_calculation_enabled' => 1])
                ->assertSessionHasNoErrors();
            $item = Item::where('nama_item', $name)->sole();
            $this->assertNull($item->strength_value);
            $this->assertNull($item->strength_unit);
            $this->assertNull($item->strength_denominator_unit);
            $this->assertFalse($item->dose_calculation_enabled);
            $this->get(route('admin.items.edit', $item))
                ->assertSee('data-strength-supported="0"', false)
                ->assertSee('data-strength-section', false);
        }

        $item = Item::findOrFail('OBT039');
        $beforeUnits = $item->itemUnits()->orderBy('id')->get(['id', 'satuan_id', 'factor_to_base', 'is_default'])->toArray();
        $this->put(route('admin.items.update', $item), $this->payload($item, ['satuan_utama' => 'botol']))
            ->assertSessionHasErrors('satuan_utama');
        $item->refresh();
        $this->assertSame('500.000000', $item->strength_value);
        $this->assertTrue($item->dose_calculation_enabled);
        $this->assertSame($beforeUnits, $item->itemUnits()->orderBy('id')->get(['id', 'satuan_id', 'factor_to_base', 'is_default'])->toArray());
        $this->put(route('admin.items.update', $item), $this->payload($item, [
            'satuan_utama' => 'tablet', 'strength_value' => '250', 'strength_unit' => 'MG', 'dose_calculation_enabled' => 1,
        ]))
            ->assertSessionHasNoErrors();
        $this->assertSame('250.000000', $item->fresh()->strength_value);
        $this->assertTrue($item->fresh()->dose_calculation_enabled);
        $this->get(route('admin.items.edit', $item))->assertSee('data-strength-supported="1"', false);
    }

    public static function invalidStrengths(): array
    {
        return [
            [['strength_value' => '0', 'strength_unit' => 'MG']],
            [['strength_value' => '-1', 'strength_unit' => 'MG']],
            [['strength_value' => '0.0000001', 'strength_unit' => 'MG']],
            [['strength_value' => '1000000', 'strength_unit' => 'MG']],
            [['strength_value' => '1e2', 'strength_unit' => 'MG']],
            [['strength_value' => '500', 'strength_unit' => '']],
            [['strength_value' => '', 'strength_unit' => 'MG']],
            [['strength_value' => '500', 'strength_unit' => 'MCG']],
            [['strength_value' => '', 'strength_unit' => '', 'dose_calculation_enabled' => 1]],
        ];
    }

    #[DataProvider('invalidStrengths')]
    public function test_invalid_strength_submission_rolls_back_all_item_changes(array $strength): void
    {
        $item = Item::findOrFail('OBT039');
        $before = $item->getAttributes();
        $this->put(route('admin.items.update', $item), $this->payload($item, array_merge([
            'nama_item' => 'Must not persist', 'strength_form' => 1, 'dose_calculation_enabled' => 0,
        ], $strength)))->assertSessionHasErrors();
        $this->assertSame($before, $item->fresh()->getAttributes());
    }

    public function test_unsupported_and_non_medicine_payload_cannot_enable_structured_strength(): void
    {
        foreach (['OBT003', 'OBT001', 'JSA010', 'ITM002'] as $id) {
            $item = Item::findOrFail($id);
            $this->put(route('admin.items.update', $item), $this->payload($item, [
                'strength_value' => '500', 'strength_unit' => 'MG', 'dose_calculation_enabled' => 1,
            ]))->assertSessionHasNoErrors();
            $this->assertNull($item->fresh()->strength_value);
            $this->assertFalse($item->fresh()->dose_calculation_enabled);
        }
    }

    public function test_model_rejects_unsupported_or_mismatched_denominators_and_partial_tuple(): void
    {
        foreach ([['strength_denominator_unit' => 'BOTOL'], ['strength_denominator_unit' => 'KAPSUL'], ['strength_unit' => null]] as $data) {
            $item = Item::findOrFail('OBT039');
            try {
                $item->update($data);
                $this->fail('Invalid tuple accepted');
            } catch (ValidationException) {
                $this->assertSame('TABLET', $item->fresh()->strength_denominator_unit);
                $this->assertSame('MG', $item->fresh()->strength_unit);
            }
        }
    }

    public static function mutationRoles(): array
    {
        return [['admin'], ['kasir']];
    }

    #[DataProvider('mutationRoles')]
    public function test_enabled_item_cannot_change_base_or_remove_base_in_either_role(string $role): void
    {
        $this->actingAs(User::where('role', 'admin')->sole());
        $item = Item::findOrFail('OBT039');
        $before = $item->getAttributes();
        $units = $item->itemUnits()->get()->toJson();
        $this->put(route($role.'.items.update', $item), $this->payload($item, ['satuan_utama' => 'kapsul', 'harga_default' => '2000']))->assertSessionHasErrors();
        $this->assertSame($before, $item->fresh()->getAttributes());
        $this->assertSame($units, $item->itemUnits()->get()->toJson());
        $this->post(route($role.'.items.units.update', $item), ['units' => [
            ['satuan_id' => Satuan::where('kode', 'kapsul')->value('id'), 'factor_to_base' => 1],
        ], 'default_unit' => Satuan::where('kode', 'kapsul')->value('id')])->assertSessionHasErrors();
        $this->assertSame($units, $item->itemUnits()->get()->toJson());
        $packaged = Item::findOrFail('OBT019');
        $base = $packaged->itemUnits()->where('factor_to_base', 1)->sole();
        $this->delete(route($role.'.items.units.destroy', [$packaged, $base]))->assertSessionHasErrors();
        $this->assertTrue($base->fresh() !== null);
    }

    #[DataProvider('mutationRoles')]
    public function test_enabled_item_blocks_inactivation_and_atomic_bulk_status_change(string $role): void
    {
        $this->actingAs(User::where('role', 'admin')->sole());
        $item = Item::findOrFail('OBT039');
        $this->post(route($role.'.items.toggle', $item))->assertSessionHasErrors();
        $this->assertTrue($item->fresh()->is_active);
        $this->post(route($role.'.items.bulk-toggle'), ['ids' => ['OBT002', 'OBT039'], 'items' => ['OBT002', 'OBT039'], 'action' => 'deactivate'])->assertSessionHasErrors();
        $this->assertTrue(Item::findOrFail('OBT002')->is_active);
        $this->assertTrue($item->fresh()->is_active);
    }

    #[DataProvider('mutationRoles')]
    public function test_changing_supported_medicine_to_nonmedicine_clears_structured_strength(string $role): void
    {
        $item = Item::findOrFail('OBT039');
        $this->put(route($role.'.items.update', $item), $this->payload($item, ['tipe_item' => 'lainnya']))
            ->assertSessionHasNoErrors();
        $item->refresh();
        $this->assertSame('lainnya', $item->tipe_item);
        $this->assertNull($item->strength_value);
        $this->assertNull($item->strength_unit);
        $this->assertNull($item->strength_denominator_unit);
        $this->assertFalse($item->dose_calculation_enabled);
    }

    public function test_disabling_then_inactivation_is_explicit_and_legacy_items_remain_valid(): void
    {
        $item = Item::findOrFail('OBT039');
        $data = $this->payload($item, ['strength_value' => '500', 'strength_unit' => 'MG', 'dose_calculation_enabled' => 0]);
        unset($data['is_active']);
        $this->put(route('admin.items.update', $item), $data)->assertSessionHasNoErrors();
        $this->assertFalse($item->fresh()->is_active);
        $this->assertFalse($item->fresh()->dose_calculation_enabled);
        $legacy = Item::findOrFail('OBT040');
        $this->assertNull($legacy->strength_value);
        $this->assertFalse(app(MedicineStrengthService::class)->eligible($legacy));
        $this->assertNull(app(MedicineStrengthService::class)->format($legacy));
    }

    public function test_seeder_rejects_unexpected_base_without_partial_updates(): void
    {
        Item::whereIn('id_item', array_keys(MedicineStrengthSeeder::DEMO))->update([
            'strength_value' => null, 'strength_unit' => null, 'strength_denominator_unit' => null, 'dose_calculation_enabled' => false,
        ]);
        $item = Item::findOrFail('OBT029');
        $item->itemUnits()->where('factor_to_base', 1)->update(['satuan_id' => Satuan::where('kode', 'tablet')->value('id')]);
        try {
            $this->seed(MedicineStrengthSeeder::class);
            $this->fail('Unexpected base accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('OBT029', $e->getMessage());
        }
        $this->assertSame(0, Item::where('dose_calculation_enabled', true)->count());
    }

    public function test_inactive_medicine_and_ambiguous_base_cannot_be_enabled(): void
    {
        $service = app(MedicineStrengthService::class);
        $item = Item::findOrFail('OBT040');
        $item->update(['is_active' => false]);
        try {
            $service->saveAdminInput($item, ['strength_value' => '4', 'strength_unit' => 'MG', 'dose_calculation_enabled' => true]);
            $this->fail('Inactive medicine enabled');
        } catch (ValidationException) {
            $this->assertFalse($item->fresh()->dose_calculation_enabled);
        }
        $item = $item->fresh();
        $item->update(['is_active' => true]);
        ItemUnit::create(['id_item' => $item->id_item, 'satuan_id' => Satuan::where('kode', 'kaplet')->value('id'), 'factor_to_base' => 1, 'is_default' => false]);
        $service->saveAdminInput($item, ['strength_value' => '4', 'strength_unit' => 'MG', 'dose_calculation_enabled' => true]);
        $this->assertNull($item->fresh()->strength_value);
        $this->assertFalse($service->eligible($item->fresh()));
    }

    public function test_admin_form_is_medicine_only_and_does_not_submit_a_denominator(): void
    {
        $createHtml = $this->get(route('admin.items.create'))->assertOk()->getContent();
        $this->assertStringContainsString('Satuan Utama', $createHtml);
        $this->assertStringNotContainsString('Tambah Satuan Lainnya', $createHtml);
        $this->assertStringNotContainsString('satuan_lainnya[', $createHtml);

        $html = $this->get(route('admin.items.edit', 'OBT039'))->assertOk()->getContent();
        $this->assertStringContainsString('Satuan Utama', $html);
        $this->assertStringNotContainsString('Tambah Satuan Lainnya', $html);
        $this->assertStringNotContainsString('satuan_lainnya[', $html);
        $this->assertStringContainsString('Kekuatan Obat', $html);
        $this->assertStringContainsString('Dapat Digunakan sebagai Bahan Racikan', $html);
        $this->assertStringContainsString('data-strength-denominator readonly', $html);
        $this->assertStringNotContainsString('name="strength_denominator_unit"', $html);
        $html = $this->get(route('admin.items.edit', 'JSA010'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<fieldset[^>]*data-strength-section[^>]*disabled/', $html);
        $this->assertDoesNotMatchRegularExpression('/type="checkbox"[^>]*data-strength-enabled[^>]*checked/', $html);

        $cashierForm = file_get_contents(resource_path('views/kasir/items/_form.blade.php'));
        $this->assertStringNotContainsString('Tambah Satuan Lainnya', $cashierForm);
        $this->assertStringNotContainsString('satuan_lainnya[', $cashierForm);
    }

    public function test_admin_edit_without_equivalence_fields_preserves_existing_item_unit_rows(): void
    {
        $item = Item::findOrFail('OBT039');
        $usedUnitIds = $item->itemUnits()->pluck('satuan_id');
        $extraUnit = Satuan::whereNotIn('id', $usedUnitIds)->firstOrFail();
        ItemUnit::create([
            'id_item' => $item->id_item,
            'satuan_id' => $extraUnit->id,
            'factor_to_base' => 7,
            'is_default' => false,
        ]);
        $before = $item->itemUnits()->orderBy('id')->get(['id', 'satuan_id', 'factor_to_base', 'is_default'])->toArray();

        $this->put(route('admin.items.update', $item), $this->payload($item))
            ->assertSessionHasNoErrors();

        $after = $item->fresh()->itemUnits()->orderBy('id')->get(['id', 'satuan_id', 'factor_to_base', 'is_default'])->toArray();
        $this->assertSame($before, $after);
    }

    public function test_migration_rolls_back_and_reapplies_without_touching_legacy_item_values(): void
    {
        $migration = require database_path('migrations/2026_10_21_080000_add_structured_strength_to_items.php');
        $before = DB::table('items')->where('id_item', 'OBT039')->first();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('items', 'strength_value'));
        $migration->up();
        $after = DB::table('items')->where('id_item', 'OBT039')->first();
        foreach (['nama_item', 'stok', 'harga_default', 'satuan'] as $field) {
            $this->assertSame($before->$field, $after->$field);
        }
        $this->assertNull($after->strength_value);
        $this->assertFalse((bool) $after->dose_calculation_enabled);
    }
}
