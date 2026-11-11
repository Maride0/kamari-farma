@php
    $clinicalReadOnly = app(\App\Services\Kasir\PosCartService::class)->isClinicalDetail($detail, $selected);
    $prescriptionEditable = ! $cartEditingDisabled
        && $selected->id_kasir === auth()->user()?->kasir?->id_kasir
        && app(\App\Services\Kasir\PrescriptionBillingQuantityService::class)->canAdjust($detail, $selected);
    $billingRemovable = app(\App\Services\Kasir\PosCartService::class)->canRemoveBillingDetail($detail, $selected);
@endphp
<tr class="hover:bg-slate-50" @if ($detail->racikan_component_type) data-racikan-component="{{ $detail->racikan_component_type }}" @endif>
    <td class="{{ ($subordinate ?? false) ? 'py-2 pl-8 pr-4' : 'px-4 py-2' }}">
        <div class="flex min-w-0 items-start gap-2 text-sm font-semibold text-slate-800">
            <span class="min-w-0 flex-1 font-semibold leading-snug whitespace-normal break-words">
                {{ $detail->nama_item_snapshot ?? $detail->item?->nama_item ?? '-' }}
            </span>
        </div>
        <div class="mt-1 flex min-w-0 flex-wrap items-center gap-2 text-xs text-slate-500">
            @if ($detail->racikan_component_type === null && $detail->rme_layanan_material_id === null)
                <span class="min-w-0 whitespace-normal break-words">ID: {{ $detail->id_item ?? '-' }}</span>
            @endif
            @if ($detail->source === 'eresep' && $detail->racikan_component_type === null)
                <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">
                    E-Resep
                </span>
            @endif
            @if (! empty($detail->keterangan))
                <span class="min-w-0 whitespace-normal break-words text-xs text-slate-500">
                    {{ $detail->keterangan }}
                </span>
            @endif
        </div>
        @if ($detail->eresep_item_id && $detail->eResepItem)
            <div class="mt-1 text-xs text-slate-500">Diresepkan: {{ $detail->eResepItem->qty }} {{ $detail->satuan_snapshot }}</div>
            @if ($detail->qty < $detail->eResepItem->qty)
                <div class="mt-1 text-xs text-teal-700">Dibeli sebagian: {{ $detail->qty }} dari {{ $detail->eResepItem->qty }}</div>
            @endif
        @endif
    </td>
    <td class="px-4 py-2 text-right text-sm text-slate-700 tabular-nums whitespace-nowrap">
        <x-rupiah :amount="$detail->harga_satuan ?? 0" />
    </td>
    <td class="px-4 py-2 text-center">
        @php
            $isServiceItem = ($detail->item?->tipe_item ?? '') === 'jasa'
                || str_starts_with((string) $detail->id_item, 'JSA');
            $defaultUnit = collect($detail->item?->itemUnits ?? [])
                ->firstWhere('is_default', true)
                ?? collect($detail->item?->itemUnits ?? [])->first();
            $unitSelected = strtolower(
                $detail->satuan_snapshot
                ?? $defaultUnit?->satuan?->kode
                ?? $detail->item?->satuan
                ?? 'unit'
            );
        @endphp
        @if ($clinicalReadOnly && ! $prescriptionEditable)
            <span class="text-sm text-slate-700 tabular-nums">{{ $detail->qty }}</span>
        @else
        <form
            method="POST"
            action="{{ route('kasir.pos.items.qty', [$selected->id_transaksi, $detail->id_detail]) }}"
            class="flex items-center justify-center"
            @if ($prescriptionEditable) data-prescription-qty-form @else data-qty-form @endif
        >
            @csrf
            <input
                type="number"
                name="qty"
                min="1"
                step="1"
                @if ($prescriptionEditable) max="{{ $detail->eResepItem->qty }}" @endif
                value="{{ $detail->qty }}"
                class="w-16 rounded-lg border border-slate-200 px-2 py-1 text-center text-sm tabular-nums focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-200 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-500"
                data-qty-input
                data-cart-control="quantity"
                @if ($cartEditingDisabled || $detail->racikan_component_type !== null || $detail->rme_layanan_material_id !== null) disabled @endif
            />
            @if ($prescriptionEditable)
                <button type="submit" class="ml-1 rounded border border-teal-700 px-2 py-1 text-xs text-teal-800">Terapkan</button>
            @endif
        </form>
        @endif
    </td>
    <td class="px-4 py-2 text-sm text-slate-700">
        @php
            $unitOptions = ! $cartEditingDisabled && ! $clinicalReadOnly && app(\App\Services\Kasir\PosCartService::class)->isManualOrdinary($detail) && $detail->item
                ? app(\App\Services\Kasir\PosCartService::class)->manualUnitOptions($detail->item) : [];
        @endphp
        @if ($unitOptions)
            <form method="POST" action="{{ route('kasir.pos.items.unit', [$selected->id_transaksi, $detail->id_detail]) }}">
                @csrf
                <select name="satuan" aria-label="Satuan {{ $detail->nama_item_snapshot }}" data-manual-unit-select class="rounded-lg border border-slate-200 px-2 py-1 text-sm focus:border-blue-700 focus:ring-blue-700" onchange="this.form.requestSubmit()">
                    @foreach ($unitOptions as $code => $factor)
                        <option value="{{ $code }}" @selected($unitSelected === $code)>{{ strtoupper($code) }}</option>
                    @endforeach
                </select>
            </form>
        @elseif ($isServiceItem)
            <span class="text-slate-700">{{ trim((string) $detail->satuan_snapshot) !== '' ? $detail->satuan_snapshot : '-' }}</span>
        @else
            <span class="text-slate-700" data-cart-control="unit">
                {{ strtoupper($unitSelected) }}
            </span>
        @endif
    </td>
    <td class="px-4 py-2 text-right text-sm font-semibold text-slate-800 tabular-nums whitespace-nowrap">
        <x-rupiah :amount="$detail->subtotal ?? 0" />
    </td>
    <td class="px-4 py-2 text-right whitespace-nowrap">
        @if ($billingRemovable)
        <form
            method="POST"
            action="{{ route('kasir.pos.items.remove', [$selected->id_transaksi, $detail->id_detail]) }}"
        >
            @csrf
            <button
                type="submit"
                data-cart-control="remove-item"
                class="inline-flex items-center rounded-lg border border-red-200 bg-red-50 px-3 py-1 text-xs font-semibold text-red-700 hover:bg-red-100 whitespace-nowrap disabled:cursor-not-allowed disabled:opacity-50"
                @if ($cartEditingDisabled || $detail->racikan_component_type !== null || $detail->rme_layanan_material_id !== null) disabled @endif
            >
                Hapus
            </button>
        </form>
        @endif
    </td>
</tr>
