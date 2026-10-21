<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\EResepRacikan;
use App\Models\EResepRacikanIngredient;
use App\Models\Item;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use RuntimeException;

class EResepService
{
    public function deleteDrafts(array $ids, Dokter $dokter): int
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => trim((string) $id), $ids),
            static fn (string $id) => $id !== ''
        )));
        sort($ids, SORT_STRING);

        if ($ids === []) {
            throw new RuntimeException('Pilih minimal 1 e-Resep.');
        }

        return DB::transaction(function () use ($ids, $dokter) {
            $ereceps = EResep::query()
                ->whereIn('id_eresep', $ids)
                ->orderBy('id_eresep')
                ->lockForUpdate()
                ->get();

            if ($ereceps->count() !== count($ids)) {
                throw new RuntimeException('Sebagian e-Resep tidak ditemukan. Tidak ada data yang dihapus.');
            }

            $rmeIds = $ereceps->pluck('id_rme')
                ->filter()
                ->unique()
                ->sort()
                ->values();
            $rmes = Rme::query()
                ->whereIn('id_rme', $rmeIds)
                ->orderBy('id_rme')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_rme');

            foreach ($ereceps as $eresep) {
                $rme = $eresep->id_rme ? $rmes->get($eresep->id_rme) : null;

                if (! $rme) {
                    throw new RuntimeException('e-Resep tanpa RME tidak dapat dihapus.');
                }

                $this->ensureDoctorOwnsRme($rme, $dokter);

                if ($eresep->status_eresep !== 'draft') {
                    throw new RuntimeException('e-Resep final tidak dapat dihapus.');
                }

                $this->ensureRmeAllowsPrescriptionChanges($rme);

                if (TransaksiPenjualan::where('id_eresep', $eresep->id_eresep)->exists()) {
                    throw new RuntimeException('e-Resep tidak dapat dihapus karena sudah terhubung ke transaksi penjualan.');
                }

                if (DetailTransaksi::whereIn(
                    'eresep_item_id',
                    $eresep->items()->select('id')
                )->exists()) {
                    throw new RuntimeException('e-Resep tidak dapat dihapus karena itemnya sudah terhubung ke transaksi penjualan.');
                }
            }

            foreach ($ereceps as $eresep) {
                $eresep->delete();
            }

            return $ereceps->count();
        });
    }

    public function createFromFinalRme(Rme $rme, Dokter $dokter): EResep
    {
        return DB::transaction(function () use ($rme, $dokter) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureDoctorOwnsRme($rme, $dokter);

            $existing = $rme->eResep()->first();
            if ($existing) {
                if ($existing->status_eresep === 'final') {
                    return $existing->refresh();
                }

                $this->ensureRmeAllowsPrescriptionChanges($rme);
                if (! $existing->id_pasien && $rme->id_pasien) {
                    $existing->id_pasien = $rme->id_pasien;
                    $existing->save();
                }
                return $existing->refresh();
            }

            $this->ensureRmeAllowsPrescriptionChanges($rme);

            $eresep = new EResep([
                'id_eresep' => $this->generateId('ERSP'),
                'id_rme' => $rme->id_rme,
                'id_pasien' => $rme->id_pasien,
                'tgl_eresep' => now()->toDateString(),
                'status_eresep' => 'draft',
            ]);
            $eresep->save();

            return $eresep->refresh();
        });
    }

    /** Browser coordination token: detect stale collection resubmissions, including lost responses. */
    public function draftRevision(EResep $eresep, bool $lock = false): string
    {
        $header = EResep::whereKey($eresep->getKey())->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $items = $header->items()->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->map(fn ($item) => $item->getAttributes())->all();

        $racikans = $header->racikans()->orderBy('id_racikan')->when($lock, fn ($query) => $query->lockForUpdate())->get()
            ->map(fn ($racikan) => [$racikan->getAttributes(), $racikan->ingredients()->orderBy('id')
                ->when($lock, fn ($query) => $query->lockForUpdate())->get()->map(fn ($ingredient) => $ingredient->getAttributes())->all()])->all();

        return hash('sha256', serialize([$header->getRawOriginal('tgl_eresep'), $header->getRawOriginal('catatan'), $items, $racikans]));
    }

    public function updateDraft(EResep $eresep, Dokter $dokter, array $headerPayload, ?array $itemsPayload): EResep
    {
        return DB::transaction(function () use ($eresep, $dokter, $headerPayload, $itemsPayload) {
            $eresep = EResep::whereKey($eresep->getKey())->lockForUpdate()->firstOrFail();
            $rme = $eresep->rme()->firstOrFail();

            $this->ensureDoctorOwnsRme($rme, $dokter);
            $this->ensureRmeAllowsPrescriptionChanges($rme);

            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final, tidak bisa diubah.');
            }

            if (isset($headerPayload['draft_revision']) && ! hash_equals($this->draftRevision($eresep, true), $headerPayload['draft_revision'])) {
                throw new RuntimeException('Draft resep sudah berubah. Muat ulang dan periksa data tersimpan sebelum mencoba lagi.');
            }

            $eresep->fill([
                'tgl_eresep' => $headerPayload['tgl_eresep'] ?? $eresep->tgl_eresep,
                'catatan' => $headerPayload['catatan'] ?? $eresep->catatan,
            ]);
            $eresep->save();

            if (is_array($itemsPayload)) {
                $existing = $eresep->items()->get()->keyBy('id');
                $incomingIds = [];

                foreach ($itemsPayload as $payload) {
                    $rowId = $payload['id'] ?? null;
                    $itemId = $payload['id_item'] ?? null;
                    if (! $itemId) {
                        continue;
                    }

                    $item = Item::whereKey($itemId)->firstOrFail();

                    $data = [
                        'id_eresep' => $eresep->id_eresep,
                        'id_item' => $itemId,
                        'nama_item_snapshot' => $item->nama_item,
                        'satuan_snapshot' => $item->prescriptionUnitCode(),
                        'qty' => (int) $payload['qty'],
                        'dosis' => $payload['dosis'] ?? null,
                        'aturan_pakai' => $payload['aturan_pakai'] ?? null,
                        'catatan_item' => $payload['catatan_item'] ?? null,
                    ];

                    if ($rowId && $existing->has($rowId)) {
                        $existing->get($rowId)->update($data);
                        $incomingIds[] = $rowId;
                    } else {
                        $created = EResepItem::create($data);
                        $incomingIds[] = $created->getKey();
                    }
                }

                if ($incomingIds !== []) {
                    $eresep->items()->whereNotIn('id', $incomingIds)->delete();
                } else {
                    $eresep->items()->delete();
                }
            }

            return $eresep->refresh();
        });
    }

    public function finalize(EResep $eresep, Dokter $dokter): EResep
    {
        return DB::transaction(function () use ($eresep, $dokter) {
            $eresep = EResep::whereKey($eresep->getKey())->lockForUpdate()->firstOrFail();
            $rme = $eresep->rme()->firstOrFail();

            $this->ensureDoctorOwnsRme($rme, $dokter);
            $this->ensureRmeAllowsPrescriptionChanges($rme);

            if ($eresep->status_eresep === 'final') {
                throw new RuntimeException('e-Resep sudah final.');
            }

            if ($eresep->items()->count() < 1 && $eresep->racikans()->count() < 1) {
                throw new RuntimeException('e-Resep harus memiliki minimal 1 item atau racikan.');
            }

            foreach ($eresep->racikans()->withCount('ingredients')->get() as $racikan) {
                foreach ($racikan->ingredients as $ingredient) app(RacikanDoseCalculator::class)->validateSnapshot($ingredient);
                if ((float) $racikan->qty_hasil <= 0 || trim((string) $racikan->satuan_hasil_snapshot) === '' || $racikan->ingredients_count < 1) {
                    throw new RuntimeException('Setiap racikan harus memiliki hasil dan minimal 1 bahan.');
                }
            }

            $eresep->status_eresep = 'final';
            $eresep->save();

            return $eresep->refresh();
        });
    }

    public function createRacikan(EResep $eresep, Dokter $dokter, array $header, array $ingredients): EResepRacikan
    {
        return DB::transaction(function () use ($eresep, $dokter, $header, $ingredients) {
            $eresep = $this->lockMutablePrescription($eresep, $dokter);
            $rows = $this->prepareRacikanIngredients($ingredients);

            $racikan = new EResepRacikan([
                'id_racikan' => $this->generateId('RCK'),
                'id_eresep' => $eresep->id_eresep,
                'nama_racikan' => $this->requiredText($header['nama_racikan'] ?? null, 'Nama racikan wajib diisi.', 150),
                'qty_hasil' => $this->positiveOutputQuantity($header['qty_hasil'] ?? null, 'Jumlah hasil racikan harus lebih besar dari 0.'),
                'satuan_hasil_snapshot' => 'bungkus',
                'aturan_pakai' => $this->optionalText($header['aturan_pakai'] ?? null, 150),
                'catatan' => $this->optionalText($header['catatan'] ?? null, 5000),
                'urutan' => ((int) $eresep->racikans()->max('urutan')) + 1,
            ]);
            $racikan->save();

            $this->reconcileRacikanIngredients($racikan, $rows, collect());

            return $racikan->load('ingredients');
        });
    }

    public function updateRacikan(EResepRacikan $racikan, Dokter $dokter, array $header, array $ingredients): EResepRacikan
    {
        return DB::transaction(function () use ($racikan, $dokter, $header, $ingredients) {
            $eresep = $this->lockMutablePrescription($racikan->eresep, $dokter);
            $racikan = EResepRacikan::whereKey($racikan->getKey())->lockForUpdate()->firstOrFail();
            if ($racikan->id_eresep !== $eresep->id_eresep) {
                throw new AuthorizationException('Racikan bukan bagian dari e-Resep ini.');
            }
            $existing = $racikan->ingredients()->lockForUpdate()->get()->keyBy('id');
            // Delete/recreate previously hit restrictive POS foreign keys. Keep
            // that immutability when updating the same ingredient in place.
            if (DetailTransaksi::where('e_resep_racikan_id', $racikan->id_racikan)
                ->orWhereIn('e_resep_racikan_ingredient_id', $existing->keys())->exists()) {
                throw new RuntimeException('Racikan sudah ditautkan ke transaksi POS dan tidak dapat diubah.');
            }
            $rows = $this->prepareRacikanIngredients($ingredients, $existing);

            $racikan->fill([
                'nama_racikan' => $this->requiredText($header['nama_racikan'] ?? $racikan->nama_racikan, 'Nama racikan wajib diisi.', 150),
                'qty_hasil' => $this->positiveOutputQuantity($header['qty_hasil'] ?? $racikan->qty_hasil, 'Jumlah hasil racikan harus lebih besar dari 0.'),
                'satuan_hasil_snapshot' => 'bungkus',
                'aturan_pakai' => array_key_exists('aturan_pakai', $header) ? $this->optionalText($header['aturan_pakai'], 150) : $racikan->aturan_pakai,
                'catatan' => array_key_exists('catatan', $header) ? $this->optionalText($header['catatan'], 5000) : $racikan->catatan,
            ]);
            $racikan->save();
            $this->reconcileRacikanIngredients($racikan, $rows, $existing);

            return $racikan->load('ingredients')->setRelation('eresep', $eresep);
        });
    }

    public function deleteRacikan(EResepRacikan $racikan, Dokter $dokter): void
    {
        DB::transaction(function () use ($racikan, $dokter) {
            $this->lockMutablePrescription($racikan->eresep, $dokter);
            $racikan = EResepRacikan::whereKey($racikan->getKey())->lockForUpdate()->firstOrFail();
            $racikan->delete();
        });
    }

    private function lockMutablePrescription(EResep $eresep, Dokter $dokter): EResep
    {
        $eresep = EResep::whereKey($eresep->getKey())->lockForUpdate()->firstOrFail();
        $rme = $eresep->rme()->lockForUpdate()->firstOrFail();

        $this->ensureDoctorOwnsRme($rme, $dokter);
        $this->ensureRmeAllowsPrescriptionChanges($rme);

        if ($eresep->status_eresep !== 'draft') {
            throw new RuntimeException('e-Resep sudah final, racikan tidak dapat diubah.');
        }

        return $eresep->refresh();
    }

    private function prepareRacikanIngredients(array $ingredients, ?Collection $existing = null): array
    {
        if ($ingredients === []) {
            throw new RuntimeException('Racikan harus memiliki minimal 1 bahan.');
        }

        $rows = [];
        $seen = [];
        foreach (array_values($ingredients) as $index => $payload) {
            if (! is_array($payload)) throw new RuntimeException('Bahan racikan tidak valid.');
            $ingredientId = $payload['ingredient_id'] ?? null;
            $stored = null;
            if ($ingredientId !== null && $ingredientId !== '') {
                if ((! is_int($ingredientId) && ! is_string($ingredientId))
                    || filter_var($ingredientId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    throw new RuntimeException('Identitas bahan racikan tidak valid.');
                }
                $ingredientId = (int) $ingredientId;
                if (isset($seen[$ingredientId])) throw new RuntimeException('Identitas bahan racikan tidak boleh duplikat.');
                $seen[$ingredientId] = true;
                $stored = $existing?->get($ingredientId);
                if (! $stored) {
                    throw new RuntimeException('Bahan racikan tidak ditemukan pada racikan ini. Muat ulang halaman sebelum menyimpan.');
                }
            } else {
                $ingredientId = null;
            }

            $itemId = trim((string) ($payload['id_item'] ?? ''));
            if ($itemId === '') throw new RuntimeException('Bahan racikan tidak valid.');
            if ($stored && $itemId !== $stored->id_item) {
                throw new RuntimeException('Untuk mengganti obat, hapus bahan lama dan tambahkan bahan baru.');
            }
            $item = Item::whereKey($itemId)->first();
            if (! $item || $item->tipe_item !== 'obat' || ! $item->is_active) {
                throw new RuntimeException('Bahan racikan harus berupa obat aktif.');
            }

            $calculator = app(RacikanDoseCalculator::class);
            $structured = [];
            if ($stored) {
                $calculator->validateSnapshot($stored);
                $requested = $payload['satuan_snapshot'] ?? $payload['satuan'] ?? $stored->satuan_snapshot;
                if (mb_strtolower(trim((string) $requested)) !== mb_strtolower(trim((string) $stored->satuan_snapshot))) {
                    throw new RuntimeException('Satuan fisik bahan tersimpan tidak boleh diubah.');
                }
                $unit = $stored->satuan_snapshot;
                $name = $stored->nama_item_snapshot;
            } else {
                // Lock the approved master while taking its immutable clinical snapshots.
                $item = Item::whereKey($itemId)->lockForUpdate()->firstOrFail();
                if (! app(MedicineStrengthService::class)->eligible($item)) {
                    throw new RuntimeException('Obat belum disetujui sebagai bahan racikan terstruktur.');
                }
                $unit = $item->strength_denominator_unit;
                $name = $item->nama_item;
            }
            if (! $stored || $stored->isStructuredDose()) {
                if (strtoupper(trim((string) ($payload['dose_unit'] ?? ''))) !== 'MG') {
                    throw new RuntimeException('Satuan dosis racikan harus MG.');
                }
                foreach (['strength_value_snapshot', 'strength_unit_snapshot', 'strength_denominator_snapshot'] as $field) {
                    if (array_key_exists($field, $payload)) throw new RuntimeException('Snapshot kekuatan ditentukan oleh server.');
                }
                if (array_key_exists('qty', $payload)) throw new RuntimeException('Jumlah fisik racikan terstruktur dihitung oleh server.');
                $structured = [
                    'dose_value' => $calculator->positiveDose($payload['dose_value'] ?? null),
                    'dose_unit' => 'MG',
                    'strength_value_snapshot' => $stored?->strength_value_snapshot ?? $item->strength_value,
                    'strength_unit_snapshot' => $stored?->strength_unit_snapshot ?? $item->strength_unit,
                    'strength_denominator_snapshot' => $unit,
                ];
                $qty = $calculator->cache($structured['dose_value'], $structured['strength_value_snapshot']);
            } else {
                foreach (\App\Models\EResepRacikanIngredient::STRUCTURED_FIELDS as $field) {
                    if (isset($payload[$field])) throw new RuntimeException('Bahan lama tetap menggunakan jumlah fisik tersimpan.');
                }
                $qty = $this->positiveDecimal($payload['qty'] ?? $stored->qty, 'Jumlah bahan racikan harus lebih besar dari 0.');
            }
            $rows[] = [
                'ingredient_id' => $ingredientId,
                'id_item' => $item->id_item,
                'nama_item_snapshot' => $name,
                'satuan_snapshot' => $unit,
                'qty' => $qty,
                'dosis' => $this->optionalText(array_key_exists('dosis', $payload) ? $payload['dosis'] : $stored?->dosis, 50),
                'catatan_item' => $this->optionalText(array_key_exists('catatan_item', $payload) ? $payload['catatan_item'] : $stored?->catatan_item, 5000),
                'urutan' => $index + 1,
                ...$structured,
            ];
        }

        return $rows;
    }

    private function reconcileRacikanIngredients(EResepRacikan $racikan, array $rows, Collection $existing): void
    {
        $retained = [];
        foreach ($rows as $data) {
            $id = $data['ingredient_id'];
            unset($data['ingredient_id']);
            if ($id !== null) {
                $ingredient = $existing->get($id);
                $ingredient->fill($data);
                if ($ingredient->isDirty()) $ingredient->save();
                $retained[] = $id;
            } else {
                $racikan->ingredients()->create($data);
            }
        }
        foreach ($existing as $id => $ingredient) {
            if (! in_array($id, $retained, true)) $ingredient->delete();
        }
    }

    private function positiveOutputQuantity(mixed $value, string $message): string
    {
        if (! is_numeric($value)) throw new RuntimeException($message);
        $decimal = \Brick\Math\BigDecimal::of((string) $value);
        if ($decimal->isLessThanOrEqualTo(0) || $decimal->isGreaterThan('999999999.999')) throw new RuntimeException($message);

        return (string) $decimal->toScale(3, \Brick\Math\RoundingMode::HALF_UP);
    }

    // Preserve the existing legacy/manual three-place input normalization.
    private function positiveDecimal(mixed $value, string $message): string
    {
        if (! is_numeric($value) || (float) $value <= 0 || (float) $value > 999999999.999) {
            throw new RuntimeException($message);
        }

        return number_format((float) $value, 3, '.', '');
    }

    private function requiredText(mixed $value, string $message, int $max): string
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '' || mb_strlen($value) > $max) {
            throw new RuntimeException($message);
        }

        return $value;
    }

    private function optionalText(mixed $value, int $max): ?string
    {
        $value = $value === null ? null : trim((string) $value);
        if ($value !== null && mb_strlen($value) > $max) {
            throw new RuntimeException('Isi racikan melebihi batas yang diizinkan.');
        }

        return $value === '' ? null : $value;
    }

    private function ensureDoctorOwnsRme(Rme $rme, Dokter $dokter): void
    {
        if (! $rme->id_dokter || $rme->id_dokter !== $dokter->id_dokter) {
            throw new AuthorizationException('e-Resep bukan milik dokter ini.');
        }
    }

    private function ensureRmeAllowsPrescriptionChanges(Rme $rme): void
    {
        if ($rme->status_rme !== Rme::STATUS_CLAIMED) {
            throw new RuntimeException('RME harus sudah diklaim dokter sebelum e-Resep dapat dibuat atau diubah.');
        }
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }
}
