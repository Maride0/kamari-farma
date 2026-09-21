<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class MidtransHttpClient
{
    public function getTransactionStatus(string $orderId): array
    {
        $serverKey = config('midtrans.server_key');
        if (! $serverKey) {
            throw new RuntimeException('Midtrans server key belum dikonfigurasi.');
        }

        $baseUrl = config('midtrans.is_production')
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';

        try {
            $response = Http::withBasicAuth($serverKey, '')
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(30)
                ->retry(2, 300)
                ->get($baseUrl.'/v2/'.rawurlencode($orderId).'/status');
        } catch (\Throwable $exception) {
            throw new RuntimeException('Gagal terhubung ke layanan status Midtrans.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Gagal mengambil status transaksi Midtrans: HTTP %s %s',
                $response->status(),
                $response->body()
            ));
        }

        return $response->json() ?? [];
    }

    public function createSnapTransaction(array $payload): array
    {
        if (filter_var(config('midtrans.fake', false), FILTER_VALIDATE_BOOLEAN)) {
            $now = now()->format('YmdHis');

            return [
                'snap_token' => "fake-snap-token-{$now}",
                'redirect_url' => null,
                'raw' => [
                    'token' => "fake-snap-token-{$now}",
                    'redirect_url' => null,
                    'transaction_id' => "fake-mid-{$now}",
                    'status' => 'FAKE',
                ],
            ];
        }

        $serverKey = config('midtrans.server_key');
        if (! $serverKey) {
            throw new RuntimeException('Midtrans server key belum dikonfigurasi.');
        }

        $baseUrl = config('midtrans.is_production')
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';

        $response = Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(30)
            ->retry(2, 300)
            ->post($baseUrl . '/snap/v1/transactions', $payload);

        if (! $response->successful()) {
            $msg = sprintf(
                'Gagal membuat transaksi Midtrans: HTTP %s %s',
                $response->status(),
                $response->body()
            );
            throw new RuntimeException($msg);
        }

        $data = $response->json();

        return [
            'snap_token' => $data['token'] ?? null,
            'redirect_url' => $data['redirect_url'] ?? null,
            'raw' => $data,
        ];
    }
}
