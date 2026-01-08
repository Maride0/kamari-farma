<?php

use App\Http\Controllers\Kasir\KasirPosController;
use App\Http\Controllers\Kasir\TransaksiPostingController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome'));

Route::get('/dashboard', function () {
    return match (auth()->user()->role) {
        'admin'  => redirect()->route('admin.dashboard'),
        'kasir'  => redirect()->route('kasir.dashboard'),
        'dokter' => redirect()->route('dokter.dashboard'),
        default  => abort(403),
    };
})->middleware(['auth', 'verified'])->name('dashboard');

// dashboards per role
Route::middleware(['auth', 'verified', 'role:admin'])->get('/admin', fn () => view('dashboards.admin'))
    ->name('admin.dashboard');

Route::middleware(['auth', 'verified', 'role:kasir'])->get('/kasir', fn () => view('dashboards.kasir'))
    ->name('kasir.dashboard');

Route::middleware(['auth', 'verified', 'role:kasir'])->get('/kasir/pos', [KasirPosController::class, 'index'])
    ->name('kasir.pos.index');

Route::middleware(['auth', 'verified', 'role:kasir'])->post(
    '/kasir/transaksi/{id_transaksi}/finalize',
    [TransaksiPostingController::class, 'finalize']
)->name('kasir.transaksi.finalize');

Route::middleware(['auth', 'verified', 'role:dokter'])->get('/dokter', fn () => view('dashboards.dokter'))
    ->name('dokter.dashboard');

// profile (all roles)
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
