<?php

namespace App\View;

use Illuminate\Support\Str;

/** PDF-only context; never modifies the report payload or the technical web detail. */
final class JournalPdfContext
{
    private const EVENTS = [
        'payment' => 'Penjualan', 'revenue' => 'Pengakuan Penjualan',
        'qris_payout' => 'Pencairan QRIS ke Bank',
        'doctor_fee_settlement' => 'Pembayaran Honor Dokter', 'doctor_fee' => 'Pembayaran Jasa Dokter per Transaksi',
    ];

    public static function group(string $key, array $display, array $firstEntry): array
    {
        $type = explode('|', $key, 2)[0];
        $source = $display['reference'] ?? [];
        $reference = trim((string) ($source['trx_no'] ?? ''));
        if (preg_match('/^TRX-?(\d+)$/i', $reference, $match)) {
            $reference = JournalReference::format($reference);
        } else {
            $reference = JournalReference::format((string) ($display['display_ref'] ?? ''));
            if (strlen($reference) > 32 || preg_match('/^(?:ORD|ORDER|MIDTRANS|SNAP)[-_:]/i', $reference)
                || (str_starts_with(strtoupper($reference), 'INV-') && ! preg_match('/^INV-\d{1,8}$/i', $reference))
                || $reference === ($source['order_id'] ?? null)
                || $reference === ($source['gateway_transaction_id'] ?? null)) {
                $reference = '';
            }
        }
        if ($reference === '') {
            $reference = isset($firstEntry['id']) ? 'JRN-'.$firstEntry['id'] : '—';
        }

        $context = [];
        if ($type !== 'qris_payout' && filled($source['doctor_name'] ?? null)) {
            $context[] = 'Dokter '.Str::limit($source['doctor_name'], 55);
        }
        if (in_array($type, ['doctor_fee_settlement', 'doctor_fee'], true) && filled($source['honor_period'] ?? null)) {
            $context[] = 'Periode '.$source['honor_period'];
        }
        $method = ['cash' => 'Tunai', 'qris' => 'QRIS', 'bank' => 'Bank'][$source['payment_method'] ?? ''] ?? null;
        if ($method) {
            $context[] = $method;
        } elseif ($type === 'doctor_fee_settlement' && filled($source['settlement_asset_name'] ?? null)) {
            $context[] = Str::limit($source['settlement_asset_name'], 40);
        }

        return ['reference' => $reference, 'event' => $display['event_description'] ?? self::EVENTS[$type] ?? ($display['jenis_label'] ?? 'Penyesuaian'),
            'secondary' => $display['description_context'] ?? implode(' · ', $context), 'known_event' => isset(self::EVENTS[$type])];
    }
}
