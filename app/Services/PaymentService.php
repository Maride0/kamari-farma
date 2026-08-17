<?php

namespace App\Services;

use App\Models\Pembayaran;
use App\Models\JurnalEntry;
use App\Models\TransaksiPenjualan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use App\Services\TransaksiPostingService;

class PaymentService
{
    public function payCash(string $id_transaksi): Pembayaran
    {
        return DB::transaction(function () use ($id_transaksi) {
            $trx = TransaksiPenjualan::with('detailTransaksis')->findOrFail($id_transaksi);

            if ($trx->detailTransaksis->isEmpty()) {
                throw new RuntimeException('Transaksi harus memiliki minimal 1 detail.');
            }

            $this->ensureFinalized($trx);

            $totalTagihan = $this->resolveTotalTagihan($trx);

            $pembayaran = Pembayaran::where('id_transaksi', $trx->id_transaksi)
                ->where('status_pembayaran', 'unpaid')
                ->latest('created_at')
                ->first();

            if (! $pembayaran) {
                $pembayaran = new Pembayaran([
                    // Keep ID short to fit pembayarans.id_pembayaran (max 30 chars).
                    'id_pembayaran' => $this->generatePembayaranId(),
                    'id_transaksi' => $trx->id_transaksi,
                ]);
            }

            $this->setPembayaranField($pembayaran, 'metode_pembayaran', 'cash');
            $this->setPembayaranField($pembayaran, 'gross_amount', $totalTagihan);
            $this->setPembayaranField($pembayaran, 'fee_mdr', 0);
            $this->setPembayaranField($pembayaran, 'net_amount', $totalTagihan);
            $this->setPembayaranField($pembayaran, 'tgl_pembayaran', now());
            $this->setPembayaranField($pembayaran, 'order_id', null);
            $this->setPembayaranField($pembayaran, 'status_pembayaran', 'paid_by_customer');
            $pembayaran->save();

            $trx->status_pembayaran = 'paid';
            $trx->save();

            app(InvoiceNumberService::class)->ensureInvoiceNumber($trx);

            app(PaymentJournalService::class)->postCustomerPayment($pembayaran);

            return $pembayaran->refresh();
        });
    }

    public function payQris(string $id_transaksi): Pembayaran
    {
        return DB::transaction(function () use ($id_transaksi) {
            $trx = TransaksiPenjualan::with(['detailTransaksis', 'pasien'])
                ->findOrFail($id_transaksi);

            if ($trx->detailTransaksis->isEmpty()) {
                throw new RuntimeException('Transaksi harus memiliki minimal 1 detail.');
            }

            $this->ensureFinalized($trx);

            $totalTagihan = (int) $this->resolveTotalTagihan($trx);

            // Reuse latest unpaid QRIS payment if exists (optional), else create new
            $pembayaran = Pembayaran::where('id_transaksi', $trx->id_transaksi)
                ->where('status_pembayaran', 'unpaid')
                ->where('metode_pembayaran', 'qris')
                ->latest('created_at')
                ->first();

            if (! $pembayaran) {
                $pembayaran = new Pembayaran([
                    // Keep ID short to fit pembayarans.id_pembayaran (max 30 chars).
                    'id_pembayaran' => $this->generatePembayaranId(),
                    'id_transaksi' => $trx->id_transaksi,
                ]);
            }

            // Midtrans order_id must be unique per attempt
            $orderId = $this->generateOrderId($trx);

            // Set base fields (do NOT set tgl_pembayaran here)
            $this->setPembayaranField($pembayaran, 'metode_pembayaran', 'qris');
            $this->setPembayaranField($pembayaran, 'gross_amount', $totalTagihan);
            $this->setPembayaranField($pembayaran, 'fee_mdr', 0);
            $this->setPembayaranField($pembayaran, 'net_amount', 0);
            $this->setPembayaranField($pembayaran, 'status_pembayaran', 'unpaid');
            $this->setPembayaranField($pembayaran, 'order_id', $orderId);

            // IMPORTANT: keep tgl_pembayaran NULL until webhook marks paid
            if (Schema::hasColumn('pembayarans', 'tgl_pembayaran')) {
                $pembayaran->tgl_pembayaran = null;
            }

            $pembayaran->save();

            // Build payload for Snap (ensure integers)
            $payload = $this->buildSnapPayload($trx, $orderId, $totalTagihan);

            // Call Midtrans (real or fake depending on config/env)
            $snap = app(MidtransHttpClient::class)->createSnapTransaction($payload);

            $this->setPembayaranField($pembayaran, 'snap_token', $snap['snap_token'] ?? null);
            $this->setPembayaranField($pembayaran, 'gateway_transaction_id', $snap['raw']['transaction_id'] ?? null);

            // Store raw payload if column exists
            if (Schema::hasColumn('pembayarans', 'snap_payload')) {
                $pembayaran->snap_payload = json_encode($snap['raw'] ?? []);
            }

            $pembayaran->save();

            // Transaksi stays unpaid until webhook confirms payment
            $trx->status_pembayaran = 'unpaid';
            $trx->save();

            return $pembayaran->refresh();
        });
    }

    public function handleMidtransSettlement(Pembayaran $pembayaran, array $payload): Pembayaran
    {
        $gross = $this->parseAmount($payload['gross_amount'] ?? $pembayaran->gross_amount);
        if ($gross <= 0) {
            throw new RuntimeException('Gross amount tidak valid untuk settlement.');
        }

        $mdrAmount = $this->computeMdr($gross);
        $netAmount = $gross - $mdrAmount;
        $settledAt = $this->parseSettlementTime($payload['settlement_time'] ?? null);

        $this->setPembayaranField($pembayaran, 'metode_pembayaran', 'qris');
        $this->setPembayaranField($pembayaran, 'gross_amount', $gross);
        $this->setPembayaranField($pembayaran, 'fee_mdr', $mdrAmount);
        $this->setPembayaranField($pembayaran, 'mdr_amount', $mdrAmount);
        $this->setPembayaranField($pembayaran, 'net_amount', $netAmount);
        $this->setPembayaranField($pembayaran, 'status_pembayaran', 'paid_by_customer');

        if (Schema::hasColumn('pembayarans', 'tgl_pembayaran')) {
            $pembayaran->tgl_pembayaran = $settledAt;
        }
        if (Schema::hasColumn('pembayarans', 'settled_at')) {
            $pembayaran->settled_at = $settledAt;
        }

        $transactionId = $payload['transaction_id'] ?? null;
        if ($transactionId) {
            if (Schema::hasColumn('pembayarans', 'gateway_transaction_id')) {
                $pembayaran->gateway_transaction_id = $transactionId;
            }
            if (Schema::hasColumn('pembayarans', 'midtrans_transaction_id')) {
                $pembayaran->midtrans_transaction_id = $transactionId;
            }
        }

        $pembayaran->save();

        $trx = $pembayaran->transaksiPenjualan;
        if ($trx) {
            $trx->status_pembayaran = 'paid';
            $trx->save();

            app(InvoiceNumberService::class)->ensureInvoiceNumber($trx);
        }

        app(PaymentJournalService::class)->postQrisSettlement($pembayaran);

        return $pembayaran->refresh();
    }

    private function resolveTotalTagihan(TransaksiPenjualan $trx): int
    {
        $totals = $this->calculateTotals($trx);

        return $totals['total'];
    }

    private function generateOrderId(TransaksiPenjualan $trx): string
    {
        $base = $trx->no_transaksi ?: $trx->id_transaksi;

        return $base.'-'.now()->format('YmdHis');
    }

    private function buildSnapPayload(TransaksiPenjualan $trx, string $orderId, int $grossAmount): array
    {
        $pasien = $trx->pasien;

        $totals = $this->calculateTotals($trx);
        $subtotal = $totals['subtotal'];
        $discountPercent = $totals['discount_percent'];
        $discountAmount = $totals['diskon'];
        $ppn = $totals['ppn'];

        $items = $trx->detailTransaksis->map(function ($detail) {
            $name = $detail->nama_item_snapshot ?? $detail->id_item ?? 'Item';
            $name = preg_replace('/\s+/', ' ', trim((string) $name)) ?: 'Item';
            if (str_starts_with($name, 'Layanan')) {
                $name = 'Layanan Medis';
            }
            if (mb_strlen($name) > 50) {
                $name = mb_substr($name, 0, 50);
            }

            return [
                'id' => $detail->id_item ?? $detail->id_detail,
                'price' => (int) $detail->harga_satuan,
                'quantity' => (int) $detail->qty,
                'name' => $name,
            ];
        })->values()->all();

        if ($discountAmount > 0) {
            $items[] = [
                'id' => 'DISKON',
                'price' => -$discountAmount,
                'quantity' => 1,
                'name' => sprintf('Diskon (%.2f%%)', $discountPercent),
            ];
        }
        if ($ppn > 0) {
            $items[] = [
                'id' => 'PPN',
                'price' => $ppn,
                'quantity' => 1,
                'name' => 'PPN 11%',
            ];
        }

        $itemsTotal = collect($items)->sum(fn ($item) => (int) $item['price'] * (int) $item['quantity']);
        if ($itemsTotal !== $grossAmount && $items !== []) {
            $delta = $grossAmount - $itemsTotal;
            $items[] = [
                'id' => 'PENYESUAIAN',
                'price' => $delta,
                'quantity' => 1,
                'name' => 'Penyesuaian',
            ];
            $itemsTotal = collect($items)->sum(fn ($item) => (int) $item['price'] * (int) $item['quantity']);
        }

        Log::info('midtrans.snap_payload_totals', [
            'id_transaksi' => $trx->id_transaksi,
            'order_id' => $orderId,
            'gross_amount' => $grossAmount,
            'items_total' => $itemsTotal,
            'diskon' => $discountAmount,
            'ppn' => $ppn,
        ]);

        $customerDetails = [
            'first_name' => $pasien?->no_rm ?? $pasien?->id_pasien ?? 'Customer',
        ];

        if (! empty($pasien?->no_telp)) {
            $customerDetails['phone'] = $pasien->no_telp;
        }
        if (! empty($pasien?->alamat)) {
            $customerDetails['address'] = $pasien->alamat;
        }

        return [
            'transaction_details' => [
                'order_id' => $orderId,
                'gross_amount' => $grossAmount,
            ],
            'customer_details' => $customerDetails,
            'item_details' => $items,
            'enabled_payments' => ['gopay', 'shopeepay'],
        ];
    }

    private function setPembayaranField(Pembayaran $pembayaran, string $field, $value): void
    {
        if (Schema::hasColumn('pembayarans', $field)) {
            $pembayaran->{$field} = $value;
        }
    }

    public function calculateTotals(TransaksiPenjualan $trx): array
    {
        $details = $trx->relationLoaded('detailTransaksis')
            ? $trx->detailTransaksis
            : $trx->detailTransaksis()->with('item')->get();

        $subtotal = 0;
        $subtotalObat = 0;
        foreach ($details as $detail) {
            $lineSubtotal = (int) $detail->qty * (int) $detail->harga_satuan;
            $subtotal += $lineSubtotal;
            if ($detail->item?->tipe_item === 'obat') {
                $subtotalObat += $lineSubtotal;
            }
        }

        $discountPercent = (float) ($trx->diskon ?? 0);
        $discountAmount = (int) round($subtotal * ($discountPercent / 100));
        $dpp = max($subtotal - $discountAmount, 0);
        $dppObat = $subtotal > 0
            ? (int) round(($subtotalObat / $subtotal) * $dpp)
            : 0;
        $ppn = (int) round($dppObat * 0.11);
        $total = (int) ($dpp + $ppn);

        if ($ppn > 0 && Schema::hasColumn('transaksi_penjualans', 'total') && $trx->total !== null) {
            if ((int) $trx->total === $dpp) {
                Log::warning('transaksi.total_missing_ppn', [
                    'id_transaksi' => $trx->id_transaksi,
                    'subtotal' => $subtotal,
                    'diskon_percent' => $discountPercent,
                    'dpp' => $dpp,
                    'ppn' => $ppn,
                    'total_db' => (int) $trx->total,
                ]);
            }
        }

        return [
            'subtotal' => $subtotal,
            'discount_percent' => $discountPercent,
            'diskon' => $discountAmount,
            'dpp' => $dpp,
            'ppn' => $ppn,
            'total' => $total,
        ];
    }

    private function ensureFinalized(TransaksiPenjualan $trx): void
    {
        $hasRevenue = JurnalEntry::where('ref_type', 'revenue')
            ->where('ref_id', $trx->id_transaksi)
            ->exists();

        if ($hasRevenue) {
            return;
        }

        // Revenue journals were missing because some POS flows created payments before finalize(),
        // so postRevenue never ran; finalize-before-payment guarantees the revenue entries exist.
        app(TransaksiPostingService::class)->finalize($trx);
    }

    private function generatePembayaranId(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $id = 'PB'.now()->format('ymdHis').Str::upper(Str::random(6));
            if (! Pembayaran::whereKey($id)->exists()) {
                return $id;
            }
        }

        throw new RuntimeException('Gagal membuat id pembayaran unik.');
    }

    private function computeMdr(int $grossAmount): int
    {
        $rate = (float) config('midtrans.mdr_rate', 0.007);
        if ($rate < 0) {
            $rate = 0;
        }

        return (int) round($grossAmount * $rate);
    }

    private function parseAmount($value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_numeric($value)) {
            return (int) round((float) $value);
        }

        return (int) preg_replace('/[^0-9\\-]/', '', (string) $value);
    }

    private function parseSettlementTime($value): Carbon
    {
        if (! $value) {
            return now();
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return now();
        }
    }
}
