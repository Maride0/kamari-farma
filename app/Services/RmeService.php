<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Rme;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RmeService
{
    public function updateDraft(Rme $rme, Dokter $dokter, array $payload): Rme
    {
        return DB::transaction(function () use ($rme, $dokter, $payload) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureEditable($rme, $dokter);

            if ($rme->id_dokter === null) {
                $rme->id_dokter = $dokter->id_dokter;
            }

            $updates = [
                'tgl_kunjungan' => $payload['tgl_kunjungan'] ?? $rme->tgl_kunjungan,
                'keluhan' => $payload['keluhan'] ?? $rme->keluhan,
                'pemeriksaan' => $payload['pemeriksaan'] ?? $rme->pemeriksaan,
                'assessment' => $payload['assessment'] ?? $payload['catatan_tambahan'] ?? $rme->assessment,
                'diagnosis' => $payload['diagnosis'] ?? $rme->diagnosis,
                'diagnosis_text' => $payload['diagnosis_text'] ?? $rme->diagnosis_text,
                'icd10_code_id' => $payload['icd10_code_id'] ?? $rme->icd10_code_id,
                'tindakan' => $payload['tindakan'] ?? $rme->tindakan,
            ];

            $vitalFields = [
                'tekanan_darah',
                'nadi',
                'suhu',
                'rr',
                'spo2',
                'berat_badan',
                'tinggi_badan',
            ];

            foreach ($vitalFields as $field) {
                if (! array_key_exists($field, $payload)) {
                    continue;
                }
                $value = $payload[$field];
                if ($value === null || $value === '') {
                    continue;
                }
                $updates[$field] = $value;
            }

            $rme->fill($updates);
            $rme->save();

            return $rme->refresh();
        });
    }

    public function finalize(Rme $rme, Dokter $dokter): Rme
    {
        return DB::transaction(function () use ($rme, $dokter) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureEditable($rme, $dokter);

            if (! $rme->keluhan || ! $rme->diagnosis) {
                throw new RuntimeException('Keluhan dan diagnosis wajib diisi sebelum final.');
            }

            $draftEresep = $rme->eResep()->first();
            if ($draftEresep && $draftEresep->status_eresep !== 'final') {
                throw new RuntimeException('Masih ada e-Resep draft. Finalisasi e-Resep dulu sebelum finalisasi RME.');
            }

            $rme->status_rme = 'final';
            $rme->save();

            return $rme->refresh();
        });
    }

    public function claim(Rme $rme, Dokter $dokter): Rme
    {
        return DB::transaction(function () use ($rme, $dokter) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            if ($rme->status_rme !== 'draft') {
                throw new RuntimeException('RME sudah final, tidak bisa diklaim.');
            }

            if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
                throw new RuntimeException('RME sudah diklaim dokter lain.');
            }

            if ($rme->id_dokter === null) {
                $rme->id_dokter = $dokter->id_dokter;
                $rme->save();
            }

            return $rme->refresh();
        });
    }

    private function ensureEditable(Rme $rme, Dokter $dokter): void
    {
        if ($rme->status_rme === 'final') {
            throw new RuntimeException('RME sudah final, tidak bisa diubah.');
        }

        if ($rme->id_dokter && $rme->id_dokter !== $dokter->id_dokter) {
            throw new RuntimeException('RME bukan milik dokter ini.');
        }
    }
}
