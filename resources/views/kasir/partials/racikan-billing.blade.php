@foreach ($racikanIngredients->groupBy('group_id') as $groupId => $ingredients)
    @php
        $state = $racikanGroupStates->get($groupId);
        $packagingRows = $cartItems->filter(fn ($detail) => $detail->racikan_component_type === 'packaging' && $detail->e_resep_racikan_id === $groupId);
    @endphp
    @continue($state?->is_removed)
    <tr class="hover:bg-slate-50" data-racikan-group>
        <td colspan="4" class="px-4 py-2 text-sm font-semibold text-slate-800">RACIKAN: {{ $ingredients->first()['racikan_name'] }} <span class="ml-2 inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">E-RESEP</span></td>
        <td class="px-4 py-2 text-right text-sm font-semibold text-slate-800 tabular-nums whitespace-nowrap" data-racikan-group-total><x-rupiah :amount="$racikanGroupTotals->get($groupId, 0)" /></td>
        <td class="px-4 py-2 text-right whitespace-nowrap">
            @if (! $cartEditingDisabled)
                <form method="POST" action="{{ route('kasir.pos.racikan.remove', [$selected->id_transaksi, $groupId]) }}">
                    @csrf
                    <button type="submit" class="inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1 text-xs font-semibold text-red-700 hover:bg-red-100">Hapus</button>
                </form>
            @endif
        </td>
    </tr>
    @foreach ($ingredients as $ingredient)
        @continue($ingredient['removed'] && ! $ingredient['detail'])
        @if ($ingredient['detail'])
            @include('kasir.partials.pos-item-row', ['detail' => $ingredient['detail'], 'subordinate' => true])
            @if ($ingredient['clinical'] ?? null)
                @php $clinical = $ingredient['clinical']; @endphp
                <tr data-racikan-clinical><td colspan="6" class="pb-2 pl-8 pr-4 text-xs text-slate-600 break-words">
                    <details><summary class="cursor-pointer">Dosis &amp; kebutuhan klinis</summary>
                        <div class="mt-1 space-y-1">
                            <p>Dosis: {{ $clinical['dose'] }}/{{ $clinical['output_unit'] }} × {{ $clinical['output'] }} {{ $clinical['output_unit'] }}</p>
                            <p>Kekuatan Obat: {{ $clinical['strength'] }}</p>
                            <p>Setara: {{ $clinical['equivalent'] }} per {{ $clinical['output_unit'] }}</p>
                            <p>Kebutuhan: {{ $clinical['batch'] }}</p>
                            <p>Ditagihkan: {{ \App\View\RacikanPresentation::number($ingredient['detail']->qty) }} {{ $ingredient['detail']->satuan_snapshot }}</p>
                        </div>
                    </details>
                </td></tr>
            @endif
        @else
            <tr class="hover:bg-slate-50" data-racikan-unresolved>
                <td class="py-2 pl-8 pr-4 text-sm text-slate-800">{{ $ingredient['ingredient_name'] }}</td>
                <td colspan="5" class="px-4 py-2">
                    <div class="text-xs text-amber-700">Perlu penyesuaian satuan</div>
                    @if (! $cartEditingDisabled)
                        <form method="POST" action="{{ route('kasir.pos.racikan.import', $selected->id_transaksi) }}" class="mt-1 flex flex-wrap items-end gap-2">
                            @csrf
                            <input type="hidden" name="id_eresep" value="{{ $selected->id_eresep }}">
                            <label class="text-xs text-slate-600">Satuan tagihan
                                <select name="manual[{{ $ingredient['ingredient_id'] }}][item_unit_id]" required class="rounded border border-slate-200 p-1">
                                    <option value="">Pilih satuan</option>
                                    @foreach ($ingredient['units'] as $unit)
                                        <option value="{{ $unit['id'] }}">{{ $unit['code'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-xs text-slate-600">Jumlah tagihan
                                <input type="number" name="manual[{{ $ingredient['ingredient_id'] }}][qty]" min="1" step="1" required class="w-16 rounded border border-slate-200 p-1">
                            </label>
                            <button class="rounded border border-teal-700 px-2 py-1 text-xs text-teal-800" @disabled($ingredient['units']->isEmpty())>Konfirmasi</button>
                        </form>
                        @if ($ingredient['units']->isEmpty())
                            <div class="mt-1 text-xs text-amber-700">Satuan barang perlu dilengkapi pada master.</div>
                        @endif
                    @endif
                </td>
            </tr>
        @endif
    @endforeach
    @foreach ($packagingRows as $detail)
        @include('kasir.partials.pos-item-row', ['detail' => $detail, 'subordinate' => true])
    @endforeach
@endforeach
