<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only descriptions. No accounting amounts, dates, ordering or records are changed. */
class JournalDescriptionPresenter
{
    public function present(Collection $visible): array
    {
        if ($visible->isEmpty()) {
            return ['rows' => [], 'groups' => []];
        }
        $pairs = $visible->unique(fn ($row) => $row->ref_type.'|'.$row->ref_id);
        // Resolve complete groups independently of report/account/search/page filters.
        $complete = DB::table('jurnal_entries as j')->leftJoin('coas as c', 'c.kode_akun', '=', 'j.kode_akun')
            ->where(function ($query) use ($pairs) {
                foreach ($pairs as $pair) {
                    $query->orWhere(fn ($q) => $q->where('j.ref_type', $pair->ref_type)->where('j.ref_id', $pair->ref_id));
                }
            })->orderBy('j.id')->select('j.*', 'c.nama_akun as account_name')->get();
        $paymentIds = $pairs->whereIn('ref_type', ['payment', 'qris_payout'])->pluck('ref_id');
        $payments = $paymentIds->isEmpty() ? collect() : DB::table('pembayarans as p')
            ->leftJoin('transaksi_penjualans as t', 't.id_transaksi', '=', 'p.id_transaksi')
            ->whereIn('p.id_pembayaran', $paymentIds)
            ->get(['p.id_pembayaran', 'p.metode_pembayaran', 't.no_transaksi', 't.id_transaksi'])->keyBy('id_pembayaran');
        // Only persisted detail identity, name and account snapshots can establish
        // consultation exclusivity. Never consult the mutable item master.
        $transactionIds = $payments->pluck('id_transaksi')->filter()->unique();
        $consultations = $transactionIds->isEmpty() ? collect() : DB::table('detail_transaksis')
            ->whereIn('id_transaksi', $transactionIds)
            ->where(fn ($query) => $query->where('kode_akun_pendapatan', '412')->orWhere('id_item', 'JSA001'))
            ->get(['id_transaksi', 'id_item', 'nama_item_snapshot', 'kode_akun_pendapatan'])
            ->groupBy('id_transaksi')->map(fn ($details) => $details->every(fn ($detail) => $detail->id_item === 'JSA001' && $detail->kode_akun_pendapatan === '412'
                && mb_strtoupper(trim((string) $detail->nama_item_snapshot)) === 'KONSULTASI DOKTER'));
        $legacyIds = $pairs->whereIn('ref_type', ['revenue', 'doctor_fee'])->pluck('ref_id');
        $legacy = $legacyIds->isEmpty() ? collect() : DB::table('transaksi_penjualans')->whereIn('id_transaksi', $legacyIds)
            ->get(['id_transaksi', 'no_transaksi'])->keyBy('id_transaksi');
        $settlementIds = $complete->where('ref_type', 'doctor_fee_settlement')->pluck('doctor_fee_settlement_id')->filter()->unique();
        $settlements = $settlementIds->isEmpty() ? collect() : DB::table('doctor_fee_settlements')->whereIn('id', $settlementIds)->get()->keyBy('id');

        $groups = [];
        $rows = [];
        foreach ($complete->groupBy(fn ($row) => $row->ref_type.'|'.$row->ref_id) as $key => $entries) {
            $first = $entries->first();
            $payment = in_array($first->ref_type, ['payment', 'qris_payout'], true) ? $payments->get($first->ref_id) : null;
            $transaction = in_array($first->ref_type, ['revenue', 'doctor_fee'], true) ? $legacy->get($first->ref_id) : null;
            $linkedIds = $entries->pluck('doctor_fee_settlement_id')->filter()->unique();
            $settlement = $first->ref_type === 'doctor_fee_settlement' && $linkedIds->count() === 1
                ? $settlements->get($linkedIds->first()) : null;
            if ($settlement && $settlement->settlement_reference !== $first->ref_id) {
                $settlement = null;
            }
            $reference = $payment?->no_transaksi ?: ($transaction?->no_transaksi ?: ($first->ref_id ?: 'JRN-'.$first->id));
            $method = $payment?->metode_pembayaran;
            $verified = match ($first->ref_type) {
                'payment', 'qris_payout' => $payment !== null,
                'revenue', 'doctor_fee' => $transaction !== null,
                'doctor_fee_settlement' => $settlement !== null,
                default => false,
            };
            $snapshot = [];
            $honor = '';
            $source = '';
            if ($settlement) {
                $reference = $settlement->settlement_reference;
                $period = $this->period($settlement->period_year.'-'.str_pad($settlement->period_month, 2, '0', STR_PAD_LEFT));
                $accountSnapshot = $settlement->payment_account_name_snapshot ?: $settlement->payment_account_code;
                $source = $this->settlementSource($settlement, $entries);
                $honor = trim(($settlement->doctor_name_snapshot ?: 'dokter').' '.($period ? 'periode '.$period : ''));
                foreach ($entries as $entry) {
                    if ($entry->kode_akun === $settlement->payment_account_code) {
                        $entry->account_name = $accountSnapshot;
                    }
                }
                $snapshot = ['doctor_name' => $settlement->doctor_name_snapshot, 'doctor_id' => $settlement->doctor_id,
                    'honor_period' => sprintf('%04d-%02d', $settlement->period_year, $settlement->period_month),
                    'settlement_asset_code' => $settlement->payment_account_code, 'settlement_asset_name' => $accountSnapshot];
            }
            $medicineOnly = $entries->where('posisi_dr_cr', 'K')->pluck('kode_akun')->unique()->values()->all() === ['411'];
            $event = match ($first->ref_type) {
                'payment' => $method === 'cash' ? 'Pembayaran tunai'.($medicineOnly ? ' penjualan obat' : ' pelanggan')
                    : ($method === 'qris' ? 'Pembayaran pelanggan melalui QRIS' : 'Pembayaran pelanggan'),
                'qris_payout' => 'Pemindahan dana QRIS ke bank',
                'doctor_fee_settlement' => $honor ? 'Pembayaran honor '.$honor.($source ? ' melalui '.$source : '') : 'Pembayaran honor dokter',
                'revenue' => 'Pengakuan penjualan',
                'doctor_fee' => 'Pembayaran honor dokter',
                default => 'Penyesuaian',
            };
            $reference = \App\View\JournalReference::format($reference);
            $groups[$key] = ['event' => $event, 'reference' => $reference, 'secondary' => '', 'snapshot' => $snapshot];
            $consultationOnly = $first->ref_type === 'payment' && $payment !== null
                && $consultations->get($payment->id_transaksi, false);
            foreach ($entries as $entry) {
                $generated = $entry->ref_type !== 'doctor_fee_settlement'
                    || ($settlement && $this->isGeneratedSettlementDescription($entry, $settlement));
                $line = $generated ? $this->line($entry, $method, $verified, $honor, $consultationOnly, $source) : null;
                $original = $entry->ref_type === 'doctor_fee_settlement' && ! $generated
                    ? (string) $entry->keterangan : trim((string) $entry->keterangan);
                $description = $line ?: ($original ?: ('Jurnal '.($entry->ref_type ?: 'tanpa jenis').' · '.$reference.' · akun '.$entry->kode_akun));
                // Unknown/missing contexts retain their original text, not inferred identities.
                $traceDescription = $description.($line || ($original && ! str_contains($original, $reference)) ? ' — '.$reference : '');
                $description = $entry->ref_type === 'doctor_fee_settlement' ? $description : $traceDescription;
                $opposite = $entries->where('posisi_dr_cr', $entry->posisi_dr_cr === 'D' ? 'K' : 'D')
                    ->sortBy('kode_akun')->unique('kode_akun');
                $counterparts = $opposite->map(fn ($row) => $row->kode_akun.' — '.($row->account_name ?: 'Akun '.$row->kode_akun))->implode('; ');
                $counterparts = $counterparts === '' ? '' : ($entries->count() === 2 && $opposite->count() === 1 ? 'Akun lawan: ' : 'Akun lawan dalam jurnal: ').$counterparts;
                $movement = $generated ? $this->movement($entry, $method, $verified, $honor, $consultationOnly, $source) : null;
                $rows[$entry->id] = ['journal' => $description,
                    'movement' => $movement ? $movement.' — '.$reference : $traceDescription,
                    'counterparts' => $counterparts];
            }
        }

        return ['rows' => $rows, 'groups' => $groups];
    }

    private function period(string $value): ?string
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m', $value)->locale('id')->translatedFormat('F Y');
    }

    private function settlementSource(object $settlement, Collection $entries): string
    {
        // A label (including the historical "Kas / Bank") cannot establish a method.
        $expectedCode = (string) $settlement->payment_account_code;
        $credits = $entries->where('posisi_dr_cr', 'K')->where('kode_akun', '!=', '212');
        if (! in_array($settlement->payment_source, ['cash', 'bank'], true) || $expectedCode === ''
            || ($settlement->payment_source === 'cash' && $expectedCode === '112')
            || ($settlement->payment_source === 'bank' && $expectedCode === '111')
            || $credits->isEmpty() || ! $credits->every(fn ($row) => $row->kode_akun === $expectedCode)
            || ! $entries->every(fn ($row) => $row->doctor_fee_settlement_id == $settlement->id)) {
            return '';
        }

        return $settlement->payment_source === 'cash' ? 'Kas'
            : ($settlement->payment_account_name_snapshot ?: 'Bank');
    }

    private function isGeneratedSettlementDescription(object $entry, object $settlement): bool
    {
        // Recognize the writer's exact template; never rewrite arbitrary historical text.
        $expected = 'Pencairan honor dokter '.$settlement->doctor_name_snapshot.' ('.$settlement->doctor_id.') periode '
            .sprintf('%02d/%04d', $settlement->period_month, $settlement->period_year);
        if (! empty($settlement->note)) {
            $expected .= ' - '.$settlement->note;
        }

        return trim((string) $entry->keterangan) === ''
            || $entry->keterangan === \Illuminate\Support\Str::limit($expected, 255, '');
    }

    private function line(object $entry, ?string $method, bool $verified, string $honor, bool $consultationOnly, string $source = ''): ?string
    {
        if (! $verified) {
            return null;
        }
        $code = $entry->kode_akun;
        $side = $entry->posisi_dr_cr;
        if ($entry->ref_type === 'qris_payout') {
            return match ($code.':'.$side) {
                '112:D' => 'Penerimaan dana QRIS ke Bank', '113:K' => 'Pemindahan dana QRIS ke Bank',
                default => 'Mutasi '.($side === 'D' ? 'debit' : 'kredit').' pemindahan dana QRIS',
            };
        }
        if (in_array($entry->ref_type, ['doctor_fee_settlement', 'doctor_fee'], true)) {
            if ($code === '212' && $side === 'D') {
                return 'Pelunasan utang honor '.($honor ?: 'dokter');
            }
            if ($side === 'K' && (in_array($code, ['111', '112'], true)
                || ($entry->ref_type === 'doctor_fee_settlement' && $code !== '212'))) {
                if ($entry->ref_type === 'doctor_fee_settlement') {
                    return ($source ? 'Pengeluaran '.($source === 'Kas' ? 'kas' : $source) : 'Pengeluaran dana')
                        .' untuk pembayaran honor '.($honor ?: 'dokter');
                }
                return 'Pengeluaran '.($honor ? $entry->account_name : ($code === '111' ? 'Kas' : 'Bank')).' untuk honor '.($honor ?: 'dokter');
            }

            return 'Mutasi '.($side === 'D' ? 'debit' : 'kredit').' pembayaran honor dokter';
        }
        $label = match ($code.':'.$side) {
            '111:D' => $method === 'cash' ? 'Penerimaan kas dari pembayaran' : null,
            '113:D' => $method === 'qris' ? 'Pengakuan dana QRIS dalam settlement' : null,
            '212:K' => 'Pengakuan kewajiban honor dokter',
            '414:D' => 'Potongan penjualan tercatat',
            '521:D' => $method === 'qris' ? 'Pengakuan beban MDR QRIS' : null,
            '411:K' => 'Pengakuan pendapatan obat',
            '412:K' => $consultationOnly ? 'Pengakuan pendapatan jasa konsultasi dokter' : 'Pengakuan pendapatan jasa',
            '413:K' => 'Pengakuan pendapatan laboratorium',
            '415:K' => 'Pengakuan pendapatan jasa racik',
            '416:K' => 'Pengakuan pendapatan bahan kemasan',
            '417:K' => 'Pengakuan pendapatan bahan/alat medis',
            '418:K' => 'Pengakuan pendapatan tindakan medis',
            default => null,
        };
        if ($label) {
            return $label;
        }

        return 'Mutasi '.($side === 'D' ? 'debit' : 'kredit').' '.($entry->account_name ?: 'akun '.$code);
    }

    private function movement(object $entry, ?string $method, bool $verified, string $honor, bool $consultationOnly, string $source = ''): ?string
    {
        $line = $this->line($entry, $method, $verified, $honor, $consultationOnly, $source);
        if (! $line) {
            return null;
        }

        return match ($entry->kode_akun.':'.$entry->posisi_dr_cr) {
            '412:K' => $consultationOnly ? 'Pendapatan jasa konsultasi dokter' : 'Pendapatan jasa',
            '212:K' => in_array($entry->ref_type, ['payment', 'revenue'], true) ? 'Pengakuan utang honor dokter' : $line,
            '113:D' => $method === 'qris' && $entry->ref_type === 'payment' ? 'Penambahan dana QRIS dalam settlement' : $line,
            default => $line,
        };
    }
}
