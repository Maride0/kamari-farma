<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Rme;
use Carbon\CarbonImmutable;

class DoctorDashboardAnalyticsService
{
    public function forDoctor(Dokter $doctor): array
    {
        $user = auth()->user();
        abort_unless($user && $user->role === 'dokter' && (int) $doctor->user_id === (int) $user->id, 403);

        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $start = $today->subDays(6)->toDateString();
        $tomorrow = $today->addDay()->toDateString();
        $prescriptions = EResep::query()
            ->whereHas('rme', fn ($query) => $query->where('id_dokter', $doctor->id_dokter))
            ->where('tgl_eresep', '>=', $start)
            ->where('tgl_eresep', '<', $tomorrow);
        $statuses = (clone $prescriptions)
            ->selectRaw("COALESCE(SUM(CASE WHEN status_eresep = 'draft' THEN 1 ELSE 0 END), 0) AS draft_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN status_eresep = 'final' THEN 1 ELSE 0 END), 0) AS final_count")
            ->first();
        $racikanCount = (clone $prescriptions)->whereHas('racikans')->count();
        $patientsToday = Rme::query()
            ->where('id_dokter', $doctor->id_dokter)
            ->whereHas('eResep', fn ($query) => $query
                ->where('status_eresep', 'final')
                ->where('tgl_eresep', '>=', $today->toDateString())
                ->where('tgl_eresep', '<', $tomorrow))
            ->distinct()->count('id_pasien');

        $finalRecords = Rme::query()
            ->where('rmes.id_dokter', $doctor->id_dokter)
            ->where('rmes.status_rme', Rme::STATUS_FINAL)
            ->where('rmes.tgl_kunjungan', '>=', $start)
            ->where('rmes.tgl_kunjungan', '<', $tomorrow);
        $daily = (clone $finalRecords)
            // DATE is equivalent for MySQL DATE columns and also normalizes SQLite date casts.
            ->selectRaw('DATE(tgl_kunjungan) AS visit_date, COUNT(*) AS total')
            ->groupByRaw('DATE(tgl_kunjungan)')->orderBy('visit_date')
            ->pluck('total', 'visit_date');
        $points = [];
        for ($offset = 6; $offset >= 0; $offset--) {
            $date = $today->subDays($offset)->toDateString();
            $points[] = ['date' => $date, 'count' => (int) ($daily[$date] ?? 0)];
        }
        $diagnoses = (clone $finalRecords)
            ->join('icd10_codes', 'icd10_codes.id', '=', 'rmes.icd10_code_id')
            ->select('rmes.icd10_code_id', 'icd10_codes.code', 'icd10_codes.name')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('rmes.icd10_code_id', 'icd10_codes.code', 'icd10_codes.name')
            ->orderByDesc('total')->orderBy('icd10_codes.code')
            ->limit(5)->get()
            ->map(fn ($row) => ['id' => (int) $row->icd10_code_id, 'code' => $row->code, 'name' => $row->name, 'count' => (int) $row->total])
            ->all();

        return [
            'period' => ['start' => $start, 'end' => $today->toDateString()],
            'prescriptions' => [
                'draft' => (int) $statuses->draft_count,
                'final' => (int) $statuses->final_count,
                'patients_today' => $patientsToday,
                'racikan' => $racikanCount,
            ],
            'consultations' => $points,
            'final_rme_count' => array_sum(array_column($points, 'count')),
            'diagnoses' => $diagnoses,
            'uncoded_count' => (clone $finalRecords)->whereNull('rmes.icd10_code_id')->count(),
        ];
    }
}
