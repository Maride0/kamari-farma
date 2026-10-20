<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Services\KasirDashboardService;
use Illuminate\View\View;

class KasirDashboardController extends Controller
{
    public function index(KasirDashboardService $dashboard): View
    {
        return view('dashboards.kasir', $dashboard->data());
    }
}
