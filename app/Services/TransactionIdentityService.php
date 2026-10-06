<?php

namespace App\Services;

use App\Models\EResep;
use App\Models\Rme;
use App\Models\Setting;
use App\Models\TransaksiPenjualan;
use RuntimeException;

class TransactionIdentityService
{
    /** Call inside the transaction lock; validate everything before filling null fields. */
    public function inherit(TransaksiPenjualan $trx, ?Rme $rme = null, ?EResep $prescription = null): void
    {
        if ($trx->exists) {
            $current = TransaksiPenjualan::whereKey($trx->id_transaksi)->lockForUpdate()->firstOrFail();
            app(\App\Services\Kasir\PosCartService::class)->assertEditable($current);
        }
        $trx->fill($this->resolve($trx, $rme, $prescription));
    }

    public function assertConsistent(TransaksiPenjualan $trx, bool $consultation = false): void
    {
        if ($consultation && (! $trx->id_pasien || ! $trx->id_dokter || ! $trx->id_rme)) {
            throw new RuntimeException('Transaksi konsultasi harus memiliki pasien dan dokter yang merawat serta RME yang sesuai.');
        }

        $identity = $this->resolve($trx);
        foreach ($identity as $field => $value) {
            if ($trx->{$field} !== $value) {
                throw new RuntimeException('Identitas transaksi belum lengkap sesuai RME. Lampirkan kunjungan terlebih dahulu.');
            }
        }
    }

    public function assertFinalizable(TransaksiPenjualan $trx): void
    {
        $details = $trx->detailTransaksis()->with(['item', 'akunPendapatan', 'eResepItem'])->get();
        $doctorRevenueCode = (string) Setting::get('coa_pendapatan_jasa_dokter_code', '412');
        $consultation = $details->contains(fn ($detail) =>
            ! ($detail->racikan_component_type === 'fee' && $detail->id_item === \App\Services\Kasir\RacikanPosComponentService::FEE_ITEM_ID)
            && ($detail->item?->tipe_item === 'jasa'
            || $detail->kode_akun_pendapatan === $doctorRevenueCode
            || $detail->akunPendapatan?->nama_akun === 'Pendapatan Jasa Konsultasi')
        );
        $this->assertConsistent($trx, $consultation);

        foreach ($details as $detail) {
            if ($detail->eresep_item_id && $detail->eResepItem?->id_eresep !== $trx->id_eresep) {
                throw new RuntimeException('Detail resep tidak sesuai dengan resep transaksi.');
            }
        }
    }

    private function resolve(TransaksiPenjualan $trx, ?Rme $candidateRme = null, ?EResep $candidatePrescription = null): array
    {
        $identity = $trx->only(['id_pasien', 'id_dokter', 'id_rme']);
        $prescriptions = [];
        if ($trx->id_eresep) {
            $prescriptions[] = EResep::whereKey($trx->id_eresep)->lockForUpdate()->firstOrFail();
        }
        if ($candidatePrescription) {
            $this->match($trx->id_eresep, $candidatePrescription->id_eresep, 'e-Resep');
            $prescriptions[] = EResep::whereKey($candidatePrescription->id_eresep)->lockForUpdate()->firstOrFail();
        }

        $rmeId = $candidateRme?->id_rme ?? $trx->id_rme;
        $this->match($trx->id_rme, $rmeId, 'RME');
        foreach ($prescriptions as $prescription) {
            // A linked RME is authoritative even for legacy records with an incorrect source label.
            if ($prescription->id_rme) {
                $this->match($rmeId, $prescription->id_rme, 'RME resep');
                $rmeId = $prescription->id_rme;
            } elseif ($prescription->source !== 'external') {
                throw new RuntimeException('e-Resep internal harus memiliki RME.');
            }
        }

        if ($rmeId) {
            $rme = Rme::whereKey($rmeId)->lockForUpdate()->firstOrFail();
            if (! $rme->id_pasien || ! $rme->id_dokter || ! $rme->pasien()->exists() || ! $rme->dokter()->exists()) {
                throw new RuntimeException('RME harus memiliki pasien dan dokter yang merawat.');
            }
            foreach (['id_pasien' => 'Pasien', 'id_dokter' => 'Dokter', 'id_rme' => 'RME'] as $field => $label) {
                $this->match($identity[$field], $rme->{$field}, $label);
                $identity[$field] = $rme->{$field};
            }
        }

        foreach ($prescriptions as $prescription) {
            if ($prescription->id_pasien) {
                $this->match($identity['id_pasien'], $prescription->id_pasien, 'Pasien resep');
                // External doctor text is never a source of structured doctor identity.
                $identity['id_pasien'] ??= $prescription->id_pasien;
            }
        }

        return $identity;
    }

    private function match(?string $existing, ?string $incoming, string $label): void
    {
        if ($existing !== null && $existing !== $incoming) {
            throw new RuntimeException($label.' transaksi berbeda dengan kunjungan/resep terpilih. Identitas tidak dapat diganti.');
        }
    }
}
