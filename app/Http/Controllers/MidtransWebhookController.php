<?php

namespace App\Http\Controllers;

use App\Services\MidtransWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MidtransWebhookController extends Controller
{
   public function handle(Request $request, MidtransWebhookService $service): JsonResponse
    {
        $payload = $request->json()->all();
        if ($payload === []) {
            $payload = $request->all();
        }

        $serverKey = (string) config('midtrans.server_key');

        $orderId      = trim((string) ($payload['order_id'] ?? ''));
        $statusCode   = trim((string) ($payload['status_code'] ?? ''));
        $grossAmount  = trim((string) ($payload['gross_amount'] ?? ''));
        $signatureKey = trim((string) ($payload['signature_key'] ?? $request->header('X-Signature-Key', '')));

        if ($serverKey === '' || $orderId === '' || $statusCode === '' || $grossAmount === '' || $signatureKey === '') {
            return response()->json(['ok' => false, 'message' => 'bad request'], 400);
        }

        $signature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

        if (! hash_equals($signature, $signatureKey)) {
            return response()->json(['ok' => false, 'message' => 'invalid signature'], 401);
        }

        try {
            $pembayaran = $service->handle($payload);
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 409);
        }
        if (! $pembayaran) {
            return response()->json(['ok' => false, 'message' => 'pembayaran not found'], 404);
        }

        return response()->json(['ok' => true]);
    }
}
