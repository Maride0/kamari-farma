<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Dokter;
use App\Models\Item;
use App\Models\User;
use App\Services\AdminDashboardAnalyticsService;
use App\Services\AdminRegistrationTrendService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    public function index(Request $request, AdminDashboardAnalyticsService $analytics): View
    {
        $validated = $request->validate([
            'registration_period' => ['sometimes', 'string', Rule::in(array_keys(AdminRegistrationTrendService::PERIODS))],
        ]);

        return view('admin.dashboard', [
            'userCount' => User::count(),
            'dokterCount' => Dokter::count(),
            'itemCount' => Item::count(),
        ] + $analytics->dashboardData($validated['registration_period'] ?? 'week'));
    }
}
