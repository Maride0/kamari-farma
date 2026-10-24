@foreach ($materials as $material)
    @php($materialDetail = $material['detail'])
    <tr class="bg-slate-50/50 hover:bg-slate-50" data-rme-material-row>
        <td class="py-2 pl-8 pr-4">
            <div class="text-sm font-medium text-slate-800">{{ $materialDetail?->nama_item_snapshot ?? $material['name'] }}</div>
            @if (! $materialDetail)
                <div class="mt-1 text-xs text-slate-500">Pemakaian tercatat: {{ \App\View\RacikanPresentation::number($material['clinical_qty']) }} {{ $material['clinical_unit'] }}</div>
            @endif
        </td>
        @if ($materialDetail)
            <td class="px-4 py-2 text-right text-sm text-slate-700 tabular-nums whitespace-nowrap"><x-rupiah :amount="$materialDetail->harga_satuan" /></td>
            <td class="px-4 py-2 text-center text-sm text-slate-700 tabular-nums">{{ $materialDetail->qty }}</td>
            <td class="px-4 py-2 text-sm text-slate-700">{{ strtoupper($materialDetail->satuan_snapshot) }}</td>
            <td class="px-4 py-2 text-right text-sm font-semibold text-slate-800 tabular-nums whitespace-nowrap"><x-rupiah :amount="$materialDetail->subtotal" /></td>
            <td class="px-4 py-2 text-right text-xs text-slate-500"></td>
        @else
            <td colspan="5" class="px-4 py-2">
                <div class="text-xs text-amber-700">Perlu penyesuaian satuan tagihan</div>
                @if (! $cartEditingDisabled)
                    <div class="mt-1 flex flex-wrap items-center gap-2">
                        <form method="POST" action="{{ route('kasir.pos.materials.import', $selected->id_transaksi) }}" class="flex flex-wrap items-end gap-2">
                            @csrf
                            <input type="hidden" name="id_rme" value="{{ $selected->id_rme }}">
                            <label class="text-xs text-slate-600">Satuan tagihan
                                <select name="manual[{{ $material['id'] }}][item_unit_id]" required class="rounded border border-slate-200 p-1">
                                    <option value="">Pilih satuan</option>
                                    @foreach ($material['units'] as $unit)
                                        <option value="{{ $unit->id }}">{{ $unit->satuan->kode }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-xs text-slate-600">Jumlah tagihan
                                <input type="number" name="manual[{{ $material['id'] }}][qty]" min="1" step="1" required class="w-16 rounded border border-slate-200 p-1">
                            </label>
                            <button class="rounded border border-teal-700 px-2 py-1 text-xs text-teal-800" @disabled($material['units']->isEmpty())>Konfirmasi</button>
                        </form>
                    </div>
                @else
                    <div class="mt-1 text-xs text-slate-500">Transaksi terkunci; perubahan tidak tersedia.</div>
                @endif
            </td>
        @endif
    </tr>
@endforeach
