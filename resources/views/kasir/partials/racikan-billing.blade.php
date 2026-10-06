@if ($selected && ($racikanIngredients->isNotEmpty() || $racikanPrescriptions->isNotEmpty()))
    <div class="mt-4 rounded-lg border border-teal-200 bg-teal-50 p-3 text-sm">
        <div class="font-semibold text-slate-800">Racikan</div>
        @if (! $selected->id_eresep)
            <form method="POST" action="{{ route('kasir.pos.racikan.import', $selected->id_transaksi) }}" class="mt-2 flex flex-wrap gap-2">
                @csrf
                <select name="id_eresep" required class="min-w-0 rounded border border-slate-200 p-2" @disabled($cartEditingDisabled)>
                    <option value="">Pilih resep final racikan</option>
                    @foreach ($racikanPrescriptions as $prescription)
                        <option value="{{ $prescription->id_eresep }}">{{ $prescription->pasien?->nama_pasien ?? 'Resep racikan' }} — {{ $prescription->tgl_eresep?->format('d-m-Y') }}</option>
                    @endforeach
                </select>
                <button type="submit" class="rounded bg-teal-700 px-3 py-2 text-white disabled:opacity-50" @disabled($cartEditingDisabled)>Impor bahan</button>
            </form>
        @else
            <p class="mt-1 text-xs text-slate-600">Penggunaan klinis dihitung untuk seluruh hasil racikan. Selesaikan keputusan kemasan setiap kelompok sebelum pembayaran.</p>
            @if (! $selected->racikan_pos_resolved_at && ! $cartEditingDisabled)
                <form method="POST" action="{{ route('kasir.pos.racikan.import', $selected->id_transaksi) }}" class="mt-2">
                    @csrf
                    <input type="hidden" name="id_eresep" value="{{ $selected->id_eresep }}">
                    <button type="submit" class="rounded bg-teal-700 px-3 py-2 text-white">Impor bahan dengan satuan terverifikasi</button>
                </form>
            @endif
            @foreach ($racikanIngredients->groupBy('group_id') as $groupId => $ingredients)
                @php
                    $state = $racikanGroupStates->get($groupId);
                    $purchased = $ingredients->contains(fn ($ingredient) => $ingredient['detail'] !== null);
                    $packaging = $cartItems->first(fn ($detail) => $detail->racikan_component_type === 'packaging' && $detail->e_resep_racikan_id === $groupId);
                @endphp
                <div class="mt-3 rounded border border-slate-200 bg-white p-3">
                    <div class="flex items-center justify-between gap-2">
                        <div class="font-semibold">{{ $ingredients->first()['racikan_name'] }}</div>
                        @if ($state && ! $state->is_removed && ! $cartEditingDisabled)
                            <form method="POST" action="{{ route('kasir.pos.racikan.remove', [$selected->id_transaksi, $groupId]) }}">
                                @csrf
                                <button type="submit" class="rounded border border-red-200 px-2 py-1 text-xs text-red-700">Hapus seluruh racikan</button>
                            </form>
                        @endif
                    </div>
                    @foreach ($ingredients as $ingredient)
                        <div class="mt-2 border-t border-slate-100 pt-2" data-racikan-ingredient="{{ $ingredient['ingredient_id'] }}">
                            <div>{{ $ingredient['ingredient_name'] }}</div>
                            <div class="mt-1 text-xs text-slate-600">Total klinis: {{ $ingredient['total_usage'] }} {{ $ingredient['clinical_unit'] }}</div>
                            @if ($ingredient['detail'])
                                <div class="mt-1 text-xs text-slate-700">Tagihan: {{ $ingredient['detail']->qty }} {{ $ingredient['detail']->satuan_snapshot }} ({{ $ingredient['detail']->billing_resolution === 'manual' ? 'manual' : 'otomatis' }})</div>
                            @elseif ($ingredient['removed'])
                                <div class="mt-1 text-xs text-slate-600">Racikan dihapus dari pembelian; impor ulang tidak memulihkannya.</div>
                            @elseif ($ingredient['automatic'])
                                <div class="mt-1 text-xs text-slate-600">Tagihan otomatis tersedia: {{ $ingredient['automatic']['qty'] }} {{ $ingredient['automatic']['unit']['unit'] }}. Bahan belum diimpor.</div>
                            @elseif (! $cartEditingDisabled)
                                <form method="POST" action="{{ route('kasir.pos.racikan.import', $selected->id_transaksi) }}" class="mt-2 flex flex-wrap items-center gap-2">
                                    @csrf
                                    <input type="hidden" name="id_eresep" value="{{ $selected->id_eresep }}">
                                    <label class="text-xs">Satuan tagihan
                                        <select name="manual[{{ $ingredient['ingredient_id'] }}][item_unit_id]" required class="rounded border border-slate-200 p-1">
                                            <option value="">Pilih satuan</option>
                                            @foreach ($ingredient['units'] as $unit)
                                                <option value="{{ $unit['id'] }}">{{ $unit['code'] }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <label class="text-xs">Jumlah tagihan
                                        <input type="number" name="manual[{{ $ingredient['ingredient_id'] }}][qty]" min="1" step="1" required class="w-20 rounded border border-slate-200 p-1">
                                    </label>
                                    <button type="submit" class="rounded border border-teal-700 px-2 py-1 text-xs text-teal-800" @disabled($ingredient['units']->isEmpty())>Tetapkan tagihan</button>
                                </form>
                                @if ($ingredient['units']->isEmpty())
                                    <div class="mt-1 text-xs text-amber-700">Lengkapi ItemUnit pada master barang untuk tagihan manual.</div>
                                @endif
                            @else
                                <div class="mt-1 text-xs text-slate-600">Bahan belum ditagihkan.</div>
                            @endif
                        </div>
                    @endforeach
                    @if ($purchased && ! $state?->is_removed)
                        <div class="mt-3 border-t border-slate-200 pt-2 text-xs">
                            @if ($packaging)
                                <div>Kemasan: {{ $packaging->nama_item_snapshot }} — {{ $packaging->qty }} {{ $packaging->satuan_snapshot }} ({{ $packaging->billing_resolution === 'automatic' ? 'otomatis' : 'manual' }})</div>
                            @elseif ($state?->packaging_required === false)
                                <div>Tidak memerlukan bahan kemasan.</div>
                            @else
                                <div class="text-amber-700">Keputusan kemasan belum selesai.</div>
                            @endif
                            @if (! $cartEditingDisabled)
                                <form method="POST" action="{{ route('kasir.pos.racikan.packaging', [$selected->id_transaksi, $groupId]) }}" class="mt-2 flex flex-wrap items-center gap-2">
                                    @csrf
                                    <input type="hidden" name="expected_packaging" value="{{ app(\App\Services\Kasir\RacikanPosComponentService::class)->packagingToken($selected, $groupId) }}">
                                    <input type="hidden" name="mode" value="manual">
                                    <input type="hidden" name="id_item" value="{{ $packaging?->id_item }}">
                                    <label>Bahan kemasan dan satuan
                                        <select name="item_unit_id" required class="rounded border border-slate-200 p-1" onchange="this.form.elements['id_item'].value = this.options[this.selectedIndex].dataset.item || ''">
                                            <option value="">Pilih kemasan</option>
                                            @foreach ($packagingItems as $item)
                                                @foreach ($item->itemUnits as $unit)
                                                    <option value="{{ $unit->id }}" data-item="{{ $item->id_item }}" @selected($packaging?->id_item === $item->id_item && $packaging?->satuan_snapshot === strtolower(trim((string) $unit->satuan?->kode)))>{{ $item->nama_item }} — {{ $unit->satuan?->kode }}</option>
                                                @endforeach
                                            @endforeach
                                        </select>
                                    </label>
                                    <label>Jumlah kemasan
                                        <input type="number" name="qty" min="1" step="1" required value="{{ $packaging?->qty }}" class="w-20 rounded border border-slate-200 p-1">
                                    </label>
                                    <button type="submit" class="rounded border border-teal-700 px-2 py-1 text-teal-800">Tetapkan kemasan</button>
                                </form>
                                <form method="POST" action="{{ route('kasir.pos.racikan.packaging', [$selected->id_transaksi, $groupId]) }}" class="mt-2">
                                    @csrf
                                    <input type="hidden" name="expected_packaging" value="{{ app(\App\Services\Kasir\RacikanPosComponentService::class)->packagingToken($selected, $groupId) }}">
                                    <input type="hidden" name="mode" value="none">
                                    <button type="submit" class="rounded border border-slate-300 px-2 py-1 text-slate-600">Tidak memerlukan kemasan</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
            @if ($fee = $cartItems->firstWhere('racikan_component_type', 'fee'))
                <div class="mt-3 font-semibold">{{ $fee->nama_item_snapshot }} — 1 kali per transaksi — Rp {{ number_format($fee->harga_satuan, 0, ',', '.') }}</div>
            @endif
        @endif
    </div>
@endif
