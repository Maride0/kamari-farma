<?php

namespace App\Services;

use App\Models\Dokter;
use App\Models\Rme;
use App\Models\RmeLayanan;
use App\Models\User;
use App\Models\VisitRegistration;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RmeService
{
    private const CANCELLATION_BLOCKING_FIELDS = [
        'pemeriksaan',
        'tekanan_darah',
        'nadi',
        'suhu',
        'rr',
        'spo2',
        'berat_badan',
        'tinggi_badan',
        'lingkar_kepala',
        'lingkar_perut',
        'lokasi_nyeri',
        'skala_nyeri',
        'assessment',
        'diagnosis',
        'icd10_code_id',
        'diagnosis_text',
        'tindakan',
    ];

    public function updateDraft(Rme $rme, Dokter $dokter, array $payload, ?array $layananRows = null): Rme
    {
        return DB::transaction(function () use ($rme, $dokter, $payload, $layananRows) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureEditable($rme, $dokter);
            if (array_key_exists('alergi', $payload)) {
                app(PatientAllergyService::class)->update($rme, $dokter, $payload['alergi']);
            }

            $updates = [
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
                'lingkar_kepala',
                'lingkar_perut',
                'lokasi_nyeri',
                'skala_nyeri',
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

            if ($layananRows !== null) {
                $this->syncLayanan($rme, $dokter, $layananRows);
            }

            return $rme->refresh();
        });
    }

    public function finalize(Rme $rme, Dokter $dokter): Rme
    {
        return DB::transaction(function () use ($rme, $dokter) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            $this->ensureEditable($rme, $dokter);

            $hasDiagnosis = (string) ($rme->diagnosis ?? '') !== '' || (string) ($rme->diagnosis_text ?? '') !== '';
            if (! $rme->keluhan || ! $hasDiagnosis) {
                throw new RuntimeException('Keluhan dan diagnosis wajib diisi sebelum finalisasi. Diagnosis dapat berasal dari ICD-10 atau diagnosis tambahan.');
            }

            $draftEresep = $rme->eResep()->first();
            if ($draftEresep && $draftEresep->status_eresep !== 'final') {
                throw new RuntimeException('Masih ada e-Resep draft. Finalisasi e-Resep dulu sebelum finalisasi RME.');
            }

            $rme->status_rme = Rme::STATUS_FINAL;
            $rme->save();
            $this->markRegistrationCompleted($rme);

            return $rme->refresh();
        });
    }

    public function claim(Rme $rme, Dokter $dokter): Rme
    {
        return DB::transaction(function () use ($rme, $dokter) {
            // Same doctor-first lock as cashier calls; an empty peer set must also serialize.
            Dokter::whereKey($dokter->id_dokter)->lockForUpdate()->firstOrFail();
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            if (! $rme->id_dokter) {
                throw new RuntimeException('RME belum memiliki dokter yang ditugaskan.');
            }

            if ($rme->id_dokter !== $dokter->id_dokter) {
                throw new RuntimeException('RME sedang ditangani dokter lain.');
            }

            if (! in_array($rme->status_rme, [Rme::STATUS_DRAFT, Rme::STATUS_CLAIMED], true)) {
                throw new RuntimeException('Pemeriksaan RME ini tidak dapat dimulai.');
            }

            // Query under the doctor/RME locks, never a caller's cached null legacy relation.
            $registration = $rme->visitRegistration()->lockForUpdate()->first();
            $rme->setRelation('visitRegistration', $registration);
            if ($rme->status_rme === Rme::STATUS_DRAFT && $registration) {
                $error = app(DoctorScheduleService::class)->registrationSessionError($registration);
                if ($error !== null) {
                    throw new RuntimeException($error);
                }
            }
            $action = $this->examinationAction($rme, $dokter);
            if ($action === null) {
                throw new RuntimeException('Pemeriksaan baru hanya dapat dimulai untuk pasien hadir yang sudah dipanggil. Pemeriksaan berjalan harus berstatus sedang diperiksa.');
            }
            $this->assertNoOtherExamination($rme, $dokter);
            if ($action === 'start') {
                $rme->status_rme = Rme::STATUS_CLAIMED;
                $rme->save();
            }
            $this->markRegistrationInService($rme);

            return $rme->refresh();
        });
    }

    /** Shared UI/claim policy. Claim supplies a freshly locked registration relation. */
    public function examinationAction(Rme $rme, Dokter $dokter): ?string
    {
        if ($rme->id_dokter !== $dokter->id_dokter) {
            return null;
        }
        $registration = $rme->visitRegistration;
        if ($registration && ($registration->id_dokter !== $dokter->id_dokter
            || $registration->id_pasien !== $rme->id_pasien
            || $registration->attendance_status !== VisitRegistration::ATTENDANCE_ARRIVED)) {
            return null;
        }

        if ($rme->status_rme === Rme::STATUS_DRAFT
            && $registration
            && $registration->queue_status === VisitRegistration::QUEUE_CALLED
            && $registration->isInOpenSession()) {
            return 'start';
        }
        if ($rme->status_rme === Rme::STATUS_CLAIMED
            && (! $registration || $registration->queue_status === VisitRegistration::QUEUE_IN_SERVICE)) {
            return 'continue';
        }

        return null;
    }

    public function cancel(Rme $rme, User $actor, bool $requireWaitingRegistration = false): void
    {
        DB::transaction(function () use ($rme, $actor, $requireWaitingRegistration) {
            $rme = Rme::whereKey($rme->getKey())->lockForUpdate()->firstOrFail();

            if ($actor->status !== 'active') {
                throw new RuntimeException('Akun tidak aktif dan tidak dapat membatalkan RME.');
            }

            if ($rme->status_rme === Rme::STATUS_FINAL) {
                throw new RuntimeException('RME yang sudah final tidak dapat dibatalkan.');
            }

            if ($rme->status_rme === Rme::STATUS_DRAFT) {
                if ($actor->role !== 'kasir') {
                    throw new RuntimeException('Kunjungan yang masih menunggu hanya dapat dibatalkan oleh kasir.');
                }
            } elseif ($rme->status_rme === Rme::STATUS_CLAIMED) {
                if ($actor->role !== 'dokter') {
                    throw new RuntimeException('Pemeriksaan yang sedang berlangsung hanya dapat dibatalkan oleh dokter yang menangani.');
                }

                $dokter = $actor->dokter;
                if (! $dokter || $rme->id_dokter !== $dokter->id_dokter) {
                    throw new RuntimeException('Pemeriksaan ini bukan milik dokter tersebut.');
                }
            } else {
                throw new RuntimeException('Status RME tidak dapat dibatalkan.');
            }

            if ($this->hasMeaningfulClinicalData($rme)) {
                throw new RuntimeException('RME tidak dapat dibatalkan karena data pemeriksaan sudah dicatat.');
            }

            if ($rme->eResep()->exists() || $rme->layanan()->exists() || $rme->transaksiPenjualans()->exists()) {
                throw new RuntimeException('RME tidak dapat dibatalkan karena sudah memiliki resep, layanan, transaksi, pembayaran, atau catatan akuntansi terkait.');
            }

            if ($rme->status_rme === Rme::STATUS_CLAIMED) {
                throw new RuntimeException('Pemeriksaan yang sudah dimulai tidak dapat dibatalkan. Selesaikan melalui alur pemeriksaan yang berlaku.');
            }

            $registration = $rme->visitRegistration()->lockForUpdate()->first();
            if ($registration) {
                if (! $registration->isCancellationEligible()) {
                    throw new RuntimeException('Kunjungan hanya dapat dibatalkan untuk reservasi yang belum hadir dan belum memulai pelayanan.');
                }
                $registration->forceFill([
                    'queue_status' => VisitRegistration::QUEUE_CANCELLED,
                    'cancelled_at' => now(config('app.timezone')),
                ])->save();
            } elseif ($requireWaitingRegistration) {
                throw new RuntimeException('Kunjungan tanpa reservasi aktif tidak dapat dibatalkan dari antrean.');
            }
            $rme->delete();
        });
    }

    private function hasMeaningfulClinicalData(Rme $rme): bool
    {
        foreach (self::CANCELLATION_BLOCKING_FIELDS as $field) {
            $value = $rme->{$field};

            if ($value !== null && (! is_string($value) || trim($value) !== '')) {
                return true;
            }
        }

        return false;
    }

    private function ensureEditable(Rme $rme, Dokter $dokter): void
    {
        if ($rme->status_rme !== Rme::STATUS_CLAIMED) {
            throw new RuntimeException('Pemeriksaan RME harus sudah dimulai sebelum dapat diubah atau difinalisasi.');
        }

        if ($rme->id_dokter !== $dokter->id_dokter) {
            throw new RuntimeException('RME bukan milik dokter ini.');
        }
    }

    private function assertNoOtherExamination(Rme $rme, Dokter $dokter): void
    {
        // Include legacy claimed RMEs without a registration and unresolved registration rows.
        $otherRme = Rme::where('id_dokter', $dokter->id_dokter)
            ->whereKeyNot($rme->getKey())->where('status_rme', Rme::STATUS_CLAIMED)
            ->lockForUpdate()->first();
        $otherRegistration = VisitRegistration::where('id_dokter', $dokter->id_dokter)
            ->where('queue_status', VisitRegistration::QUEUE_IN_SERVICE)
            ->where(fn ($query) => $query->whereNull('id_rme')->orWhere('id_rme', '!=', $rme->getKey()))
            ->lockForUpdate()->first();
        if ($otherRme || $otherRegistration) {
            throw new RuntimeException('Dokter masih memeriksa pasien lain. Selesaikan pemeriksaan tersebut terlebih dahulu.');
        }
    }

    private function markRegistrationInService(Rme $rme): void
    {
        $registration = $rme->visitRegistration()->lockForUpdate()->first();
        if (! $registration || in_array($registration->queue_status, [
            VisitRegistration::QUEUE_CANCELLED,
            VisitRegistration::QUEUE_COMPLETED,
            VisitRegistration::QUEUE_NO_SHOW,
        ], true)) {
            return;
        }

        $registration->queue_status = VisitRegistration::QUEUE_IN_SERVICE;
        $registration->started_at ??= now(config('app.timezone'));
        $registration->save();
    }

    private function markRegistrationCompleted(Rme $rme): void
    {
        $registration = $rme->visitRegistration()->lockForUpdate()->first();
        if (! $registration || in_array($registration->queue_status, [
            VisitRegistration::QUEUE_CANCELLED,
            VisitRegistration::QUEUE_NO_SHOW,
        ], true)) {
            return;
        }

        $registration->queue_status = VisitRegistration::QUEUE_COMPLETED;
        $registration->completed_at ??= now(config('app.timezone'));
        $registration->save();
    }

    private function syncLayanan(Rme $rme, Dokter $dokter, array $rows): void
    {
        $existing = $rme->layanan()->get()->keyBy('id');
        $keptIds = [];

        foreach ($rows as $row) {
            $payload = [
                'id_item' => $row['item_id'] ?? null,
                'jenis_layanan' => $row['jenis'],
                'nama_layanan' => $row['nama'],
                'qty' => (int) $row['qty'],
                'tarif' => (int) $row['tarif'],
                'kode_akun_pendapatan_snapshot' => $row['kode_akun_pendapatan'] ?? null,
                'catatan' => $row['catatan'] ?? null,
            ];

            if (! empty($row['id'])) {
                $record = $existing->get((int) $row['id']);
                if (! $record) {
                    throw new RuntimeException('Layanan tidak ditemukan.');
                }
                if ($record->id_rme !== $rme->id_rme) {
                    throw new RuntimeException('Layanan tidak sesuai RME.');
                }
                $record->fill($payload);
                $record->save();
                if (! empty($row['has_materials'])) {
                    app(RmeLayananMaterialService::class)->replaceMaterials($record, $dokter, $row['materials'] ?? []);
                }
                $keptIds[] = $record->id;

                continue;
            }

            $record = new RmeLayanan($payload + ['id_rme' => $rme->id_rme]);
            $record->save();
            if (! empty($row['has_materials'])) {
                app(RmeLayananMaterialService::class)->replaceMaterials($record, $dokter, $row['materials'] ?? []);
            }
            $keptIds[] = $record->id;
        }

        $deleteQuery = $rme->layanan();
        if ($keptIds !== []) {
            $deleteQuery->whereNotIn('id', $keptIds);
        }
        $deleteQuery->delete();
    }
}
