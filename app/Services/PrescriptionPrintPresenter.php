<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\EResep;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class PrescriptionPrintPresenter
{
    public function present(EResep $prescription, Dokter $doctor): array
    {
        // Only clinical records and facility settings belong in this document.
        // In particular, do not load Item masters or any POS/billing relations.
        $prescription = EResep::query()
            ->select('id_eresep', 'id_rme', 'id_pasien', 'tgl_eresep', 'status_eresep', 'catatan')
            ->with(['rme' => fn ($query) => $query->select('id_rme', 'id_pasien', 'id_dokter', 'berat_badan')])
            ->findOrFail($prescription->getKey());

        $rme = $prescription->rme;
        abort_unless($rme && $rme->id_dokter === $doctor->id_dokter, 403, 'e-Resep bukan milik dokter ini.');
        abort_unless($prescription->status_eresep === 'final', 403, 'Hanya e-Resep final yang dapat dicetak.');

        $this->require($prescription->id_pasien === null || $prescription->id_pasien === $rme->id_pasien,
            'Identitas pasien resep berbeda dengan pasien RME.');

        $prescription->loadMissing([
            'rme.pasien' => fn ($query) => $query->select('id_pasien', 'nama_pasien', 'no_rm', 'tgl_lahir', 'jenis_kelamin'),
            'rme.dokter' => fn ($query) => $query->select('id_dokter', 'user_id', 'nomor_izin_praktik'),
            'rme.dokter.user' => fn ($query) => $query->select('id', 'name'),
            'items' => fn ($query) => $query->select('id', 'id_eresep', 'nama_item_snapshot', 'satuan_snapshot', 'qty', 'dosis', 'aturan_pakai', 'catatan_item')->orderBy('id'),
            'racikans.ingredients',
        ]);

        $patient = $rme->pasien;
        $this->require($patient !== null, 'Pasien RME tidak tersedia.');
        $date = $this->date($prescription->getRawOriginal('tgl_eresep'), 'Tanggal resep');
        $dob = $this->date($patient->getRawOriginal('tgl_lahir'), 'Tanggal lahir pasien');
        $this->require(! $dob->startOfDay()->isAfter($date->startOfDay()), 'Tanggal lahir pasien melebihi tanggal resep.');
        $this->require(in_array($patient->jenis_kelamin, ['L', 'P'], true), 'Jenis kelamin pasien belum tercatat.');

        $items = $prescription->items->map(fn ($item) => [
            'name' => $this->text($item->nama_item_snapshot, 'Nama snapshot obat belum tercatat.'),
            'quantity' => $this->quantity($item->getRawOriginal('qty'), 'Jumlah obat tidak valid.'),
            'unit' => $this->text($item->satuan_snapshot, 'Satuan snapshot obat belum tercatat.'),
            'dose' => $item->dosis,
            'instructions' => $item->aturan_pakai,
            'notes' => $item->catatan_item,
        ])->all();

        $compounds = $prescription->racikans->map(function ($compound) {
            $this->require($compound->ingredients->isNotEmpty(), 'Racikan belum memiliki bahan.');

            foreach ($compound->ingredients as $ingredient) {
                $ingredient->setRelation('racikan', $compound);
            }

            return [
                'name' => $this->text($compound->nama_racikan, 'Nama racikan belum tercatat.'),
                'quantity' => $this->quantity($compound->getRawOriginal('qty_hasil'), 'Jumlah hasil racikan tidak valid.'),
                'unit' => $this->text($compound->satuan_hasil_snapshot, 'Satuan hasil racikan belum tercatat.'),
                'instructions' => $compound->aturan_pakai,
                'notes' => $compound->catatan,
                'ingredients' => $compound->ingredients->map(fn ($ingredient) => [
                    'name' => $this->text($ingredient->nama_item_snapshot, 'Nama snapshot bahan racikan belum tercatat.'),
                    // Stored clinical quantity is PER ONE output, never a billed batch quantity.
                    'quantity' => $this->quantity($ingredient->qty, 'Jumlah klinis bahan racikan tidak valid.'),
                    'unit' => $this->text($ingredient->satuan_snapshot, 'Satuan klinis bahan racikan belum tercatat.'),
                    'dose' => $ingredient->dosis,
                    'requested_dose' => $ingredient->isStructuredDose() ? rtrim(rtrim($ingredient->dose_value, '0'), '.') : null,
                    'clinical' => \App\View\RacikanPresentation::structured($ingredient),
                    'notes' => $ingredient->catatan_item,
                ])->all(),
            ];
        })->all();
        $this->require($items !== [] || $compounds !== [], 'Resep belum memiliki obat atau racikan.');

        return [
            'facility' => [
                'name' => trim((string) Setting::get('apotek_name', '')) ?: 'Apotek Kamari Farma',
                'address' => trim((string) Setting::get('apotek_address', '')),
                'phone' => trim((string) Setting::get('apotek_phone', '')),
                'sia' => trim((string) Setting::get('apotek_sia', '')),
            ],
            'number' => $this->text($prescription->id_eresep, 'Nomor resep belum tercatat.'),
            'date' => $date->format('d/m/Y'),
            'patient' => [
                'name' => $this->text($patient->nama_pasien, 'Nama pasien belum tercatat.'),
                'number' => $this->text($patient->no_rm, 'Nomor RM pasien belum tercatat.'),
                'dob' => $dob->format('d/m/Y'),
                'age' => (int) $dob->diffInYears($date),
                'sex' => $patient->jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan',
                'weight' => $rme->berat_badan,
            ],
            'doctor' => [
                'name' => $this->text($rme->dokter?->user?->name, 'Nama dokter belum tercatat.'),
                'sip' => $this->text($rme->dokter?->nomor_izin_praktik, 'SIP dokter belum tercatat.'),
            ],
            'items' => $items,
            'compounds' => $compounds,
            'notes' => $prescription->catatan,
        ];
    }

    private function require(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['print' => 'Resep belum dapat dicetak karena data resep belum lengkap. '.$reason]);
        }
    }

    private function text(?string $value, string $reason): string
    {
        $value = trim((string) $value);
        $this->require($value !== '', $reason);

        return $value;
    }

    private function quantity(mixed $value, string $reason): string
    {
        $this->require(is_numeric($value) && is_finite((float) $value) && (float) $value > 0, $reason);

        return str_contains((string) $value, '.') ? rtrim(rtrim((string) $value, '0'), '.') : (string) $value;
    }

    private function date(?string $value, string $label): CarbonImmutable
    {
        $value = substr((string) $value, 0, 10);
        $date = null;
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));
        } catch (\Exception) {
            // Invalid legacy dates must not be replaced with a different date.
        }
        $this->require($date !== null && $date !== false && $date->format('Y-m-d') === $value, $label.' tidak tersedia atau tidak valid.');

        return $date;
    }
}
