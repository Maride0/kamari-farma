<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

class KasirDashboardController extends Controller
{
    public function index(): View
    {
        $kpi_total_pasien_hari_ini = 128; // Total pasien hari ini.
        $kpi_total_transaksi_hari_ini = 96; // Total transaksi hari ini.
        $kpi_total_pendapatan_hari_ini = 'Rp ' . number_format(24500000, 0, ',', '.'); // Net paid hari ini.
        $kpi_piutang_outstanding = 'Rp ' . number_format(1250000, 0, ',', '.'); // Piutang belum lunas.

        return view('dashboards.kasir', compact(
            'kpi_total_pasien_hari_ini',
            'kpi_total_transaksi_hari_ini',
            'kpi_total_pendapatan_hari_ini',
            'kpi_piutang_outstanding',
        ));
    }
}
