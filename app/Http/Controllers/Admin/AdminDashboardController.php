<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Item;
use App\Models\User;
use App\Services\AdminDashboardAnalyticsService;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    public function index(AdminDashboardAnalyticsService $analytics): View
    {
        return view('admin.dashboard', [
            'userCount' => User::count(),
            'dokterCount' => Dokter::count(),
            'itemCount' => Item::count(),
        ] + $analytics->dashboardData());
    }
}
