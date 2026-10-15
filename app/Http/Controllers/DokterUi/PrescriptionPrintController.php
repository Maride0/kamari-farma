<?php

namespace App\Http\Controllers\DokterUi;

use App\Http\Controllers\Controller;
use App\Models\EResep;
use App\Services\PrescriptionPrintPresenter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PrescriptionPrintController extends Controller
{
    public function __invoke(Request $request, EResep $eresep, PrescriptionPrintPresenter $presenter): Response
    {
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verifikasi email diperlukan untuk mencetak resep.');
        $doctor = $request->user()->dokter;
        abort_unless($doctor, 403, 'Profil dokter belum dibuat.');

        try {
            $document = $presenter->present($eresep, $doctor);
        } catch (ValidationException $exception) {
            return response()->view('dokter.ui.eresep_print_unavailable', [
                'reason' => $exception->errors()['print'][0],
                'eresep' => $eresep,
            ], 422);
        }

        $filename = 'resep-'.preg_replace('/[^A-Za-z0-9_-]/', '_', $document['number']).'.pdf';

        return app('dompdf.wrapper')->loadView('dokter.ui.eresep_pdf', $document)
            ->setPaper('A4', 'portrait')->stream($filename);
    }
}
