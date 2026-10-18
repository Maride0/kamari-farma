<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DoctorFeeSettlement;
use App\Services\DoctorHonorSettlementPrintPresenter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class DoctorHonorSettlementPrintController extends Controller
{
    public function __invoke(Request $request, DoctorFeeSettlement $settlement, DoctorHonorSettlementPrintPresenter $presenter): Response
    {
        abort_unless($request->user()->hasVerifiedEmail(), 403);

        try {
            $document = $presenter->present($settlement);
        } catch (ValidationException $exception) {
            return response()->view('admin.laporan.doctor-honor-settlement-unavailable', [
                'reason' => $exception->errors()['print'][0],
            ], 422);
        }

        $filename = 'bukti-honor-'.preg_replace('/[^A-Za-z0-9_-]/', '_', $settlement->settlement_reference).'.pdf';

        return app('dompdf.wrapper')->loadView('admin.laporan.doctor-honor-settlement-pdf', $document)
            ->setPaper('A4', 'portrait')->stream($filename);
    }
}
