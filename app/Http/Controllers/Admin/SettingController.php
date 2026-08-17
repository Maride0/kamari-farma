<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            'apotekAddress' => (string) Setting::get('apotek_address', ''),
            'apotekPhone' => (string) Setting::get('apotek_phone', ''),
            'vatPercent' => (int) Setting::get('vat_percent', 11),
            'priceTaxMode' => (string) Setting::get('price_tax_mode', 'exclusive'),
        ]);
    }

    public function akuntansi(): View
    {
        return view('admin.settings.akuntansi', [
            'coaKasBank' => (string) Setting::get('coa_kas_bank_code', '111'),
            'coaPenjualanObat' => (string) Setting::get('coa_penjualan_obat_code', '411'),
            'coaPpnKeluaran' => (string) Setting::get('coa_ppn_keluaran_code', '213'),
            'coaPendapatanJasaDokter' => (string) Setting::get('coa_pendapatan_jasa_dokter_code', '412'),
            'coaUtangJasaDokter' => (string) Setting::get('coa_utang_jasa_dokter_code', '212'),
        ]);
    }

    public function feeDokter(): View
    {
        return view('admin.settings.fee-dokter', [
            'doctorFeePercent' => (int) Setting::get('doctor_fee_percent', 50),
        ]);
    }

    public function qris(): View
    {
        return view('admin.settings.qris', [
            'qrisMdrPercent' => (int) Setting::get('qris_mdr_percent', 0),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $section = (string) $request->input('section');

        if ($section === 'umum') {
            $validated = $request->validate([
                'apotek_name' => ['required', 'string', 'max:255'],
                'apotek_address' => ['nullable', 'string', 'max:1000'],
                'apotek_phone' => ['nullable', 'string', 'max:50'],
                'vat_percent' => ['required', 'integer', 'min:0', 'max:100'],
                'price_tax_mode' => ['required', 'in:inclusive,exclusive'],
            ]);

            $forcedExclusive = $validated['price_tax_mode'] === 'inclusive';
            if ($forcedExclusive) {
                $validated['price_tax_mode'] = 'exclusive';
            }

            Setting::set('apotek_name', $validated['apotek_name']);
            Setting::set('apotek_address', $validated['apotek_address'] ?? '');
            Setting::set('apotek_phone', $validated['apotek_phone'] ?? '');
            Setting::set('vat_percent', $validated['vat_percent']);
            Setting::set('price_tax_mode', $validated['price_tax_mode']);

            $response = redirect()
                ->route('admin.settings.umum')
                ->with('success', 'Pengaturan umum berhasil diperbarui.');

            if ($forcedExclusive) {
                $response->with('error', 'Mode harga termasuk pajak belum tersedia.');
            }

            return $response;
        }

        if ($section === 'akuntansi') {
            $validated = $request->validate([
                'coa_kas_bank_code' => ['required', 'string', 'max:20'],
                'coa_penjualan_obat_code' => ['required', 'string', 'max:20'],
                'coa_ppn_keluaran_code' => ['required', 'string', 'max:20'],
                'coa_pendapatan_jasa_dokter_code' => ['required', 'string', 'max:20'],
                'coa_utang_jasa_dokter_code' => ['required', 'string', 'max:20'],
            ]);

            Setting::set('coa_kas_bank_code', $validated['coa_kas_bank_code']);
            Setting::set('coa_penjualan_obat_code', $validated['coa_penjualan_obat_code']);
            Setting::set('coa_ppn_keluaran_code', $validated['coa_ppn_keluaran_code']);
            Setting::set('coa_pendapatan_jasa_dokter_code', $validated['coa_pendapatan_jasa_dokter_code']);
            Setting::set('coa_utang_jasa_dokter_code', $validated['coa_utang_jasa_dokter_code']);

            return redirect()
                ->route('admin.settings.akuntansi')
                ->with('success', 'Pengaturan akuntansi berhasil diperbarui.');
        }

        if ($section === 'fee-dokter') {
            $validated = $request->validate([
                'doctor_fee_percent' => ['required', 'integer', 'min:0', 'max:100'],
            ]);

            Setting::set('doctor_fee_percent', $validated['doctor_fee_percent']);

            return redirect()
                ->route('admin.settings.fee-dokter')
                ->with('success', 'Pengaturan fee dokter berhasil diperbarui.');
        }

        return redirect()
            ->route('admin.settings.qris')
            ->with('success', 'Pengaturan QRIS belum diaktifkan.');
    }
}
