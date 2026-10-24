    @php
        $formatMoney = static fn ($value) => 'Rp '.number_format($value, 0, ',', '.');
    @endphp
    <table class="ledger-table">
        <thead>
            @if ($allAccounts ?? false)<tr><th colspan="7" class="account-heading">Akun: {{ $accountLabel }}</th></tr>@endif
            <tr>
            <th style="width: 10%">Tanggal</th>
            <th style="width: 14%">Referensi</th>
            <th style="width: 24%">Keterangan</th>
            <th style="width: 16%">Akun</th>
            <th style="width: 12%" class="money">Debit</th>
            <th style="width: 12%" class="money">Kredit</th>
            <th style="width: 12%" class="money">{{ $normalBalance === 'K' ? 'Saldo (K)' : 'Saldo (D)' }}</th>
        </tr></thead>
        <tbody>
            @forelse ($entries as $entry)
                @php
                    $reference = $ledgerReferences[$entry->id] ?? [];
                    $labels = $cellParts($reference['label'] ?? ($entry->keterangan ?? '-'), 0.24);
                    $references = $cellParts($reference['reference'] ?? ($entry->ref_id ?? '-'), 0.14);
                    $accounts = $cellParts($accountLabel, 0.16);
                    $partCount = max(count($labels), count($references), count($accounts));
                @endphp
                @for ($part = 0; $part < $partCount; $part++)
                    <tr class="{{ $part === 0 ? 'ledger-entry' : 'ledger-continuation' }}">
                        <td>{{ $part === 0 ? optional($entry->tgl_jurnal)->format('d-m-Y') : '' }}</td>
                        <td><div class="reference">{{ $references[$part] ?? '' }}</div></td>
                        <td><div class="description">{{ $labels[$part] ?? '' }}</div></td>
                        <td>{{ $accounts[$part] ?? '' }}</td>
                        <td class="money">{{ $part === 0 ? ($entry->posisi_dr_cr === 'D' ? $formatMoney($entry->nominal) : '-') : '' }}</td>
                        <td class="money">{{ $part === 0 ? ($entry->posisi_dr_cr === 'K' ? $formatMoney($entry->nominal) : '-') : '' }}</td>
                        <td class="money">{{ $part === 0 ? $formatMoney($runningBalances[$entry->id] ?? 0) : '' }}</td>
                    </tr>
                @endfor
            @empty
                <tr><td colspan="7">Tidak ada mutasi untuk akun ini.</td></tr>
            @endforelse
        </tbody>
    </table>
