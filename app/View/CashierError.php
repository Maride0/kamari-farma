<?php

namespace App\View;

use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Converts operational exceptions to cashier-facing text without exposing internals. */
final class CashierError
{
    private const FALLBACK = 'Transaksi belum dapat diproses. Muat ulang dan coba kembali; hubungi admin jika masalah berlanjut.';

    public static function message(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            $message = collect($exception->errors())->flatten()->first();
            if (is_string($message) && trim($message) !== '') {
                return trim($message);
            }
        }

        $message = trim($exception->getMessage());
        if ($exception instanceof RuntimeException && $message !== '') {
            if (str_starts_with($message, 'Gagal membuat transaksi Midtrans:')) {
                report($exception);

                return 'QRIS belum dapat dibuat. Coba kembali atau hubungi admin.';
            }
            if (str_starts_with($message, 'Gagal mengambil status transaksi Midtrans:')) {
                report($exception);

                return 'Status QRIS belum dapat diperiksa. Coba kembali atau hubungi admin.';
            }
            if (! preg_match('/SQLSTATE|\b(?:PDO|Query|Runtime|Logic|Error)?Exception\b|stack trace|vendor[\\\\\/]|\.php\s+(?:on\s+line|:\d+)/i', $message)) {
                return $message;
            }
        }

        report($exception);

        return self::FALLBACK;
    }
}
