<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SettingController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->route('admin.settings.umum');
    }

    public function umum(): View
    {
        return view('admin.settings.umum', [
            'apotekName' => (string) Setting::get('apotek_name', 'Apotek Kamari Farma'),
            'apotekSia' => (string) Setting::get('apotek_sia', ''),
            'apotekAddress' => (string) Setting::get('apotek_address', ''),
            'apotekPhone' => (string) Setting::get('apotek_phone', ''),
            'apotekOperationalHours' => (string) Setting::get('apotek_operational_hours', ''),
            'apotekerName' => (string) Setting::get('apoteker_penanggung_jawab_name', ''),
            'apotekerSipa' => (string) Setting::get('apoteker_sipa', ''),
            'apotekerStra' => (string) Setting::get('apoteker_stra', ''),
        ]);
    }

    public function akuntansi(): View
    {
        return view('admin.settings.akuntansi', [
            'coaKas' => (string) Setting::get('coa_kas_code', Setting::get('coa_kas_bank_code', '111')),
            'coaBank' => (string) Setting::get('coa_bank_code', '112'),
            'coaQrisSettlement' => (string) Setting::get('coa_qris_settlement_code', '113'),
            'coaMdrQris' => (string) Setting::get('coa_mdr_qris_code', '521'),
            'coaPenjualanObat' => (string) Setting::get('coa_penjualan_obat_code', '411'),
            'coaPendapatanJasaDokter' => (string) Setting::get('coa_pendapatan_jasa_dokter_code', '412'),
            'coaUtangJasaDokter' => (string) Setting::get('coa_utang_jasa_dokter_code', '212'),
        ]);
    }

    public function feeDokter(): View
    {
        return view('admin.settings.fee-dokter', [
            'doctorFeePercent' => (float) Setting::get('doctor_fee_percent', 60),
        ]);
    }

    public function qris(): View
    {
        return view('admin.settings.qris', [
            'qrisMdrPercent' => (float) Setting::get('qris_mdr_percent', 0.007),
            'qrisMdrFreeThreshold' => (int) Setting::get('qris_mdr_free_threshold', 100000),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $section = (string) $request->input('section');

        if ($section === 'umum') {
            $validated = $request->validate([
                'apotek_name' => ['required', 'string', 'max:255'],
                'apotek_sia' => ['nullable', 'string', 'max:100'],
                'apotek_address' => ['nullable', 'string', 'max:1000'],
                'apotek_phone' => ['nullable', 'string', 'max:50'],
                'apotek_operational_hours' => ['nullable', 'string', 'max:255'],
                'apoteker_penanggung_jawab_name' => ['nullable', 'string', 'max:255'],
                'apoteker_sipa' => ['nullable', 'string', 'max:100'],
                'apoteker_stra' => ['nullable', 'string', 'max:100'],
            ]);

            Setting::set('apotek_name', $validated['apotek_name']);
            Setting::set('apotek_sia', $validated['apotek_sia'] ?? '');
            Setting::set('apotek_address', $validated['apotek_address'] ?? '');
            Setting::set('apotek_phone', $validated['apotek_phone'] ?? '');
            Setting::set('apotek_operational_hours', $validated['apotek_operational_hours'] ?? '');
            Setting::set('apoteker_penanggung_jawab_name', $validated['apoteker_penanggung_jawab_name'] ?? '');
            Setting::set('apoteker_sipa', $validated['apoteker_sipa'] ?? '');
            Setting::set('apoteker_stra', $validated['apoteker_stra'] ?? '');

            return redirect()
                ->route('admin.settings.umum')
                ->with('success', 'Pengaturan umum berhasil diperbarui.');
        }

        if ($section === 'akuntansi') {
            $validated = $request->validate([
                'coa_kas_code' => ['nullable', 'string', 'max:20'],
                'coa_kas_bank_code' => ['nullable', 'string', 'max:20'],
                'coa_bank_code' => ['nullable', 'string', 'max:20'],
                'coa_qris_settlement_code' => ['nullable', 'string', 'max:20'],
                'coa_mdr_qris_code' => ['nullable', 'string', 'max:20'],
                'coa_penjualan_obat_code' => ['required', 'string', 'max:20'],
                'coa_pendapatan_jasa_dokter_code' => ['required', 'string', 'max:20'],
                'coa_utang_jasa_dokter_code' => ['required', 'string', 'max:20'],
            ]);

            $codes = [
                'coa_kas_code' => $validated['coa_kas_code']
                    ?? $validated['coa_kas_bank_code']
                    ?? Setting::get('coa_kas_code', Setting::get('coa_kas_bank_code', '111')),
                'coa_bank_code' => $validated['coa_bank_code'] ?? Setting::get('coa_bank_code', '112'),
                'coa_qris_settlement_code' => $validated['coa_qris_settlement_code'] ?? Setting::get('coa_qris_settlement_code', '113'),
                'coa_mdr_qris_code' => $validated['coa_mdr_qris_code'] ?? Setting::get('coa_mdr_qris_code', '521'),
                'coa_penjualan_obat_code' => $validated['coa_penjualan_obat_code'],
                'coa_pendapatan_jasa_dokter_code' => $validated['coa_pendapatan_jasa_dokter_code'],
                'coa_utang_jasa_dokter_code' => $validated['coa_utang_jasa_dokter_code'],
            ];
            foreach ($codes as $key => $code) {
                if (! \App\Models\Coa::whereKey($code)->exists()) {
                    throw ValidationException::withMessages([$key => "COA '{$code}' tidak ditemukan."]);
                }
            }

            Setting::set('coa_kas_code', $codes['coa_kas_code']);
            // Keep the legacy key synchronized for older consumers.
            Setting::set('coa_kas_bank_code', $codes['coa_kas_code']);
            Setting::set('coa_bank_code', $codes['coa_bank_code']);
            Setting::set('coa_qris_settlement_code', $codes['coa_qris_settlement_code']);
            Setting::set('coa_mdr_qris_code', $codes['coa_mdr_qris_code']);
            Setting::set('coa_penjualan_obat_code', $codes['coa_penjualan_obat_code']);
            Setting::set('coa_pendapatan_jasa_dokter_code', $codes['coa_pendapatan_jasa_dokter_code']);
            Setting::set('coa_utang_jasa_dokter_code', $codes['coa_utang_jasa_dokter_code']);

            return redirect()
                ->route('admin.settings.akuntansi')
                ->with('success', 'Pengaturan akuntansi berhasil diperbarui.');
        }

        if ($section === 'qris') {
            $validated = $request->validate([
                'qris_mdr_percent' => ['required', 'numeric', 'min:0', 'max:100'],
                'qris_mdr_free_threshold' => ['required', 'integer', 'min:0', 'max:2147483647'],
            ]);
            Setting::set('qris_mdr_percent', (string) ((float) $validated['qris_mdr_percent'] / 100));
            Setting::set('qris_mdr_free_threshold', (string) $validated['qris_mdr_free_threshold']);

            return redirect()
                ->route('admin.settings.qris')
                ->with('success', 'Pengaturan MDR QRIS berhasil diperbarui.');
        }

        if ($section === 'fee-dokter') {
            $validated = $request->validate([
                'doctor_fee_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            ]);

            Setting::set('doctor_fee_percent', (string) $validated['doctor_fee_percent']);

            return redirect()
                ->route('admin.settings.fee-dokter')
                ->with('success', 'Pengaturan honor dokter berhasil diperbarui.');
        }

        return redirect()
            ->route('admin.settings.qris')
            ->with('success', 'Pengaturan berhasil diperbarui.');
    }
}
