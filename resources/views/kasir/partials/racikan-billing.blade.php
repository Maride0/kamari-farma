@if ($selected && ($racikanIngredients->isNotEmpty() || $racikanPrescriptions->isNotEmpty()))
    <div class="mt-4 rounded-lg border border-teal-200 bg-teal-50 p-3 text-sm">
        <div class="font-semibold text-slate-800">Bahan racikan</div>
        @if (! $selected->id_eresep)
            <form method="POST" action="{{ route('kasir.pos.racikan.import', $selected->id_transaksi) }}" class="mt-2 flex flex-wrap gap-2">
                @csrf
                <select name="id_eresep" required class="min-w-0 rounded border border-slate-200 p-2" @disabled($cartEditingDisabled)>
                    <option value="">Pilih resep final racikan</option>
                    @foreach ($racikanPrescriptions as $prescription)
                        <option value="{{ $prescription->id_eresep }}">{{ $prescription->id_eresep }} — {{ $prescription->pasien?->nama_pasien ?? '-' }}</option>
                    @endforeach
                </select>
                <button type="submit" class="rounded bg-teal-700 px-3 py-2 text-white disabled:opacity-50" @disabled($cartEditingDisabled)>Impor bahan</button>
            </form>
        @else
            <p class="mt-1 text-xs text-slate-600">Penggunaan klinis dihitung untuk seluruh hasil racikan. Satuan yang tidak dapat dikonversi memerlukan pilihan tagihan kasir.</p>
            @if (! $selected->racikan_pos_resolved_at && ! $cartEditingDisabled)
                <form method="POST" action="{{ route('kasir.pos.racikan.import', $selected->id_transaksi) }}" class="mt-2">
                    @csrf
                    <input type="hidden" name="id_eresep" value="{{ $selected->id_eresep }}">
                    <button type="submit" class="rounded bg-teal-700 px-3 py-2 text-white">Impor bahan dengan satuan terverifikasi</button>
                </form>
            @endif
            @foreach ($racikanIngredients as $ingredient)
                <div class="mt-3 rounded border border-slate-200 bg-white p-2" data-racikan-ingredient="{{ $ingredient['ingredient_id'] }}">
                    <div class="font-semibold">{{ $ingredient['racikan_name'] }} — {{ $ingredient['ingredient_name'] }}</div>
                    <div class="mt-1 text-xs text-slate-600">Total klinis: {{ $ingredient['total_usage'] }} {{ $ingredient['clinical_unit'] }}</div>
                    @if ($ingredient['detail'])
                        <div class="mt-1 text-xs text-slate-700">Tagihan: {{ $ingredient['detail']->qty }} {{ $ingredient['detail']->satuan_snapshot }}
                            ({{ $ingredient['detail']->billing_resolution === 'manual' ? 'manual' : 'otomatis' }})
                        </div>
                    @elseif ($ingredient['removed'])
                        <div class="mt-1 text-xs text-slate-600">Bahan sudah dihapus dari keranjang; impor ulang tidak memulihkannya.</div>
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
                            <div class="mt-1 text-xs text-amber-700">Satuan tagihan manual belum tersedia. Lengkapi ItemUnit pada master barang.</div>
                        @endif
                    @else
                        <div class="mt-1 text-xs text-slate-600">Bahan belum ditagihkan.</div>
                    @endif
                </div>
            @endforeach
        @endif
    </div>
@endif
