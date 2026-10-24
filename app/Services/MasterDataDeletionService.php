<?php

namespace App\Services;

use App\Models\Coa;
use App\Models\CoaHeader;
use App\Models\DoctorFeeSettlement;
use App\Models\DoctorFeeSettlementDetail;
use App\Models\Pasien;
use App\Models\Satuan;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MasterDataDeletionService
{
    private const ACCOUNT_SETTING_KEYS = [
        'coa_kas_code',
        'coa_kas_bank_code',
        'coa_bank_code',
        'coa_qris_settlement_code',
        'coa_mdr_qris_code',
        'coa_penjualan_obat_code',
        'coa_pendapatan_jasa_dokter_code',
        'coa_utang_jasa_dokter_code',
    ];

    public function deletePatient(Pasien $patient): bool
    {
        return $this->deleteIfUnused($patient, fn (Pasien $locked) => $this->patientHasHistory($locked));
    }

    public function patientHasHistory(Pasien $patient): bool
    {
        return $patient->visitRegistrations()->exists()
            || $patient->rmes()->exists()
            || $patient->eReseps()->exists()
            || $patient->transaksiPenjualans()->exists()
            || DoctorFeeSettlementDetail::where('patient_id', $patient->id_pasien)->exists();
    }

    public function deleteSatuan(Satuan $satuan): bool
    {
        return $this->deleteIfUnused($satuan, fn (Satuan $locked) => $locked->itemUnits()->exists());
    }

    public function assertSatuanCodeEditable(Satuan $satuan, string $newCode): void
    {
        if ($newCode !== $satuan->kode && $satuan->itemUnits()->exists()) {
            throw ValidationException::withMessages([
                'kode' => 'Kode satuan yang sudah digunakan item tidak dapat diubah. Nama satuan tetap dapat diperbarui.',
            ]);
        }
    }

    public function deleteCoa(Coa $coa): bool
    {
        return $this->deleteIfUnused($coa, fn (Coa $locked) => $this->coaHasDependencies($locked));
    }

    public function coaHasDependencies(Coa $coa): bool
    {
        return array_key_exists($coa->kode_akun, CoaHeader::CANONICAL_HEADERS)
            || $coa->items()->exists()
            || $coa->detailTransaksis()->exists()
            || $coa->jurnalEntries()->exists()
            || $coa->openingBalances()->exists()
            || DoctorFeeSettlement::where('payment_account_code', $coa->kode_akun)->exists()
            || Setting::whereIn('key', self::ACCOUNT_SETTING_KEYS)->where('value', $coa->kode_akun)->exists();
    }

    /** COA headers currently have no delete endpoint; keep this rule for any future caller. */
    public function deleteCoaHeader(CoaHeader $header): bool
    {
        return $this->deleteIfUnused($header, fn (CoaHeader $locked) => isset(CoaHeader::DEFINITIONS[$locked->code])
            || $locked->coas()->exists());
    }

    /**
     * Lock the master row before checking its dependants. The FK catch remains
     * only a race-condition backstop and is never exposed as normal UI flow.
     */
    private function deleteIfUnused(Model $model, callable $hasDependencies): bool
    {
        try {
            return DB::transaction(function () use ($model, $hasDependencies): bool {
                $locked = $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->first();
                if (! $locked) {
                    return true;
                }
                if ($hasDependencies($locked)) {
                    return false;
                }

                return (bool) $locked->delete();
            });
        } catch (QueryException) {
            return false;
        }
    }
}
