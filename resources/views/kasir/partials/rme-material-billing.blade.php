@if ($selected && $rmeMaterials->isNotEmpty())
    <section class="mt-4 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm">
        <h3 class="font-semibold text-slate-800">Material Tindakan &amp; Layanan</h3>
        @if (! $cartEditingDisabled && $rmeMaterials->contains(fn ($row) => ! $row['detail']))
            <form method="POST" action="{{ route('kasir.pos.materials.import', $selected->id_transaksi) }}" class="mt-2">
                @csrf
                <input type="hidden" name="id_rme" value="{{ $selected->id_rme }}">
                <button class="rounded bg-teal-700 px-3 py-2 text-white">Sinkronkan material</button>
            </form>
        @endif
        @foreach ($rmeMaterials->groupBy('service_id') as $materials)
            <div class="mt-3 rounded border border-slate-200 bg-white p-3">
                <h4 class="font-semibold">{{ $materials->first()['service_name'] }}</h4>
                @foreach ($materials as $material)
                    <div class="mt-2 border-t border-slate-100 pt-2">
                        <p>{{ $material['name'] }}</p>
                        <p class="text-xs text-slate-600">Pemakaian tercatat: {{ $material['clinical_qty'] }} {{ $material['clinical_unit'] }}</p>
                        @if ($detail = $material['detail'])
                            <p class="text-xs text-slate-700">Tagihan: {{ $detail->qty }} {{ $detail->satuan_snapshot }} · {{ $detail->billing_resolution === 'manual' ? 'manual' : 'otomatis' }}</p>
                            <p class="text-xs text-slate-700">Rp {{ number_format($detail->harga_satuan, 0, ',', '.') }} / {{ $detail->satuan_snapshot }} · Subtotal Rp {{ number_format($detail->subtotal, 0, ',', '.') }}</p>
                        @elseif (! $cartEditingDisabled)
                            <p class="text-xs text-amber-700">Belum ditagihkan. Sinkronkan atau tetapkan satuan dan jumlah tagihan.</p>
                            <form method="POST" action="{{ route('kasir.pos.materials.import', $selected->id_transaksi) }}" class="mt-2 flex flex-wrap items-end gap-2">
                                @csrf
                                <input type="hidden" name="id_rme" value="{{ $selected->id_rme }}">
                                <label class="text-xs">Satuan tagihan
                                    <select name="manual[{{ $material['id'] }}][item_unit_id]" required class="rounded border border-slate-200 p-1">
                                        <option value="">Pilih satuan</option>
                                        @foreach ($material['units'] as $unit)
                                            <option value="{{ $unit->id }}">{{ $unit->satuan->kode }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="text-xs">Jumlah tagihan
                                    <input type="number" name="manual[{{ $material['id'] }}][qty]" min="1" step="1" required class="w-20 rounded border border-slate-200 p-1">
                                </label>
                                <button class="rounded border border-teal-700 px-2 py-1 text-xs text-teal-800" @disabled($material['units']->isEmpty())>Tetapkan tagihan</button>
                            </form>
                        @else
                            <p class="text-xs text-slate-500">Resolusi tagihan tidak tersedia pada transaksi terkunci.</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </section>
@endif
