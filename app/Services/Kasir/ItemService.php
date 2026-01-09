<?php

namespace App\Services\Kasir;

use App\Models\Coa;
use App\Models\Item;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

class ItemService
{
    public function create(array $validated, bool $isActiveProvided, bool $isActiveValue): Item
    {
        $validated['id_item'] = $this->generateIdItem($validated['tipe_item'] ?? null);
        $validated['kode_akun_pendapatan'] = $this->resolveKodeAkunPendapatan($validated['tipe_item'] ?? null);
        $validated['is_active'] = $isActiveProvided ? $isActiveValue : true;

        return Item::create($validated);
    }

    public function update(Item $item, array $validated, bool $isActiveValue): Item
    {
        $validated['is_active'] = $isActiveValue;

        if (($validated['tipe_item'] ?? null) !== $item->tipe_item) {
            $validated['kode_akun_pendapatan'] = $this->resolveKodeAkunPendapatan($validated['tipe_item'] ?? null);
        }

        $item->update($validated);

        return $item;
    }

    public function toggle(Item $item): Item
    {
        $item->is_active = ! $item->is_active;
        $item->save();

        return $item;
    }

    public function deleteOrArchive(Item $item): bool
    {
        if (! $item->detailTransaksis()->exists()) {
            try {
                return (bool) $item->delete();
            } catch (QueryException $exception) {
                return $this->archiveItem($item);
            }
        }

        return $this->archiveItem($item);
    }

    public function bulkDeleteOrArchive(iterable $items): array
    {
        $deletedCount = 0;
        $archivedCount = 0;

        foreach ($items as $item) {
            $deleted = $this->deleteOrArchive($item);
            if ($deleted) {
                $deletedCount++;
            } else {
                $archivedCount++;
            }
        }

        return [$deletedCount, $archivedCount];
    }

    public function bulkToggle(iterable $items, bool $isActive): int
    {
        $count = 0;
        foreach ($items as $item) {
            if ($item->is_active !== $isActive) {
                $item->is_active = $isActive;
                $item->save();
                $count++;
            }
        }

        return $count;
    }

    private function generateIdItem(?string $tipeItem): string
    {
        $prefix = match ($tipeItem) {
            'obat' => 'OBT',
            'jasa' => 'JSA',
            'lainnya' => 'ITM',
            default => 'ITM',
        };

        $existingIds = Item::where('id_item', 'like', $prefix . '%')
            ->pluck('id_item');

        $max = 0;
        foreach ($existingIds as $id) {
            $suffix = substr($id, strlen($prefix));
            if ($suffix !== '' && ctype_digit($suffix)) {
                $max = max($max, (int) $suffix);
            }
        }

        $next = $max + 1;
        $candidate = $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT);

        return $candidate;
    }

    private function archiveItem(Item $item): bool
    {
        $item->is_active = false;
        if (! str_starts_with($item->nama_item, '[ARSIP] ')) {
            $item->nama_item = '[ARSIP] ' . $item->nama_item;
        }
        $item->save();

        return false;
    }

    private function resolveKodeAkunPendapatan(?string $tipeItem): string
    {
        $mapping = [
            'obat' => '4101',
            'jasa' => '4102',
            'lainnya' => '4101',
        ];

        $kodeAkun = $mapping[$tipeItem] ?? '4101';

        if (! Coa::whereKey($kodeAkun)->exists()) {
            throw ValidationException::withMessages([
                'tipe_item' => 'Akun pendapatan untuk tipe item ini belum tersedia.',
            ]);
        }

        return $kodeAkun;
    }
}
