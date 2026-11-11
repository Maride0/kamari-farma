@php
    $coverage = $accounting['coverage'];
    $hasSupportedAmounts = $coverage['covered_count'] > 0 || $coverage['payment_count'] === 0;
    $accountingMoney = static fn ($value) => 'Rp '.number_format($value, 0, ',', '.');
    $scopeDifference = $coverage['receipts'] - ($accounting['net'] + $coverage['doctor_liability']);
    $billDifference = isset($billTotal) ? $coverage['receipts'] - $billTotal : null;
    $accountingPdf = $accountingPdf ?? false;
    $needsReview = $coverage['flagged_count'] > 0 || ! $hasSupportedAmounts
        || $coverage['difference'] != 0 || $scopeDifference != 0
        || $coverage['legacy_count'] > 0 || count($accounting['account_warnings']) > 0
        || ($billDifference !== null && $billDifference != 0);
    $cards = [
        ['label' => 'Pendapatan Apotek', 'amount' => $hasSupportedAmounts ? $accountingMoney($accounting['net']) : 'Belum dapat ditentukan'],
        ['label' => 'Pembayaran Pelanggan', 'amount' => $accountingMoney($coverage['receipts'])],
        ['label' => 'Porsi Honor Dokter', 'amount' => $hasSupportedAmounts ? $accountingMoney($coverage['doctor_liability']) : 'Belum dapat ditentukan'],
    ];
@endphp
<style>
    .revenue-summary { color: #1e293b; margin-bottom: 20px; }
    .revenue-summary * { box-sizing: border-box; min-width: 0; }
    .revenue-summary h2 { font-size: 14px; font-weight: 600; margin: 0 0 12px; }
    .revenue-summary .rs-cards { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
    .revenue-summary .rs-card { display: flex; flex-direction: column; justify-content: space-between; min-height: 82px; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px; }
    .revenue-summary .rs-label { color: #475569; font-size: 14px; font-weight: 600; line-height: 1.5; margin: 0; }
    .revenue-summary .rs-money { text-align: right; font-variant-numeric: tabular-nums; font-size: 14px; font-weight: 600; line-height: 1.5; margin: 12px 0 0; overflow-wrap: anywhere; }
    .revenue-summary .rs-warning { border: 1px solid #fecaca; background: #fff7f7; border-radius: 8px; padding: 12px; font-size: 13px; line-height: 1.6; color: #991b1b; margin: 12px 0 0; overflow-wrap: anywhere; }
    .revenue-summary .rs-warning p { margin: 0 0 4px; }
    .revenue-summary .rs-warning ul { margin: 6px 0 0; padding-left: 18px; }
    .revenue-summary .rs-empty { color: #64748b; font-size: 13px; margin: 10px 0 0; }
    @media (max-width: 767px) {
        .revenue-summary .rs-cards { grid-template-columns: minmax(0, 1fr); gap: 12px; }
    }
    .revenue-summary.is-pdf h2 { font-size: 12px; font-weight: 700; }
    .revenue-summary.is-pdf .rs-pdf-cards { width: 100%; border-collapse: separate; border-spacing: 0; table-layout: fixed; }
    .revenue-summary.is-pdf .rs-card { display: table-cell; width: 32%; min-height: 0; height: 62px; padding: 10px; border-radius: 6px; vertical-align: top; }
    .revenue-summary.is-pdf .rs-spacer { width: 2%; border: 0; padding: 0; }
    .revenue-summary.is-pdf .rs-label, .revenue-summary.is-pdf .rs-money { font-family: DejaVu Sans, sans-serif; font-size: 11px; font-weight: 700; }
    .revenue-summary.is-pdf .rs-warning, .revenue-summary.is-pdf .rs-empty { font-size: 10px; }
    .revenue-summary.is-pdf .rs-warning li { page-break-inside: avoid; }
</style>
<section class="revenue-summary{{ $accountingPdf ? ' is-pdf' : '' }}" data-revenue-summary aria-label="Ringkasan Pendapatan">
    <h2>Ringkasan Pendapatan</h2>
    @if ($accountingPdf)
        <table class="rs-pdf-cards" role="presentation"><tbody><tr>
            @foreach ($cards as $card)
                @if (! $loop->first)<td class="rs-spacer"></td>@endif
                <td class="rs-card" data-revenue-card>
                    <p class="rs-label">{{ $card['label'] }}</p>
                    <div class="rs-money" @if($loop->first) data-recognized-revenue @endif>{{ $card['amount'] }}</div>
                </td>
            @endforeach
        </tr></tbody></table>
    @else
        <div class="rs-cards" data-revenue-cards>
            @foreach ($cards as $card)
                <div class="rs-card" data-revenue-card>
                    <p class="rs-label">{{ $card['label'] }}</p>
                    <div class="rs-money" @if($loop->first) data-recognized-revenue @endif>{{ $card['amount'] }}</div>
                </div>
            @endforeach
        </div>
    @endif
    @if ($needsReview)
        <div class="rs-warning" role="alert">
            @if ($coverage['flagged_count'] > 0)
                <p><strong>Cakupan belum lengkap:</strong> {{ $coverage['covered_count'] }} dari {{ $coverage['payment_count'] }} pembayaran didukung jurnal yang valid. Pendapatan dan honor hanya mencakup pembayaran tersebut.</p>
            @endif
            @if (! $hasSupportedAmounts)
                <p>Pendapatan dan honor belum dapat ditentukan dari jurnal yang tersedia.</p>
            @endif
            @if ($coverage['difference'] != 0 || $scopeDifference != 0)
                <p><strong>Angka perlu diperiksa.</strong> Selisih jurnal tercakup: {{ $accountingMoney($coverage['difference']) }}; selisih terhadap seluruh pembayaran: {{ $accountingMoney($scopeDifference) }}.</p>
            @endif
            @if ($billDifference !== null && $billDifference != 0)
                <p>Pembayaran berbeda dari total tagihan transaksi: {{ $accountingMoney($billDifference) }}.</p>
            @endif
            @if ($coverage['legacy_count'] > 0)
                <p>{{ $coverage['legacy_count'] }} pembayaran terkait jurnal pengakuan terpisah yang perlu diperiksa. Jurnal di luar referensi pembayaran tidak digabungkan.</p>
            @endif
            @if (count($coverage['diagnostics']) || count($accounting['account_warnings']))
                <ul>
                    @foreach ($coverage['diagnostics'] as $issue)
                        <li>{{ $issue['payment_id'] }} / {{ $issue['transaction_id'] }}: {{ $issue['reason'] }}; selisih {{ $accountingMoney($issue['difference']) }}.</li>
                    @endforeach
                    @foreach ($accounting['account_warnings'] as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($coverage['flagged_count'] > count($coverage['diagnostics']))
                <p>Ditampilkan {{ count($coverage['diagnostics']) }} masalah pertama dari {{ $coverage['flagged_count'] }} pembayaran bermasalah.</p>
            @endif
        </div>
    @elseif ($coverage['payment_count'] === 0)
        <p class="rs-empty">Tidak ada pembayaran pelanggan pada cakupan ini.</p>
    @endif
</section>
