<?php

use App\Http\Controllers\Kasir\ItemController;
use App\Http\Controllers\Kasir\InvoiceController;
use App\Http\Controllers\Kasir\KasirDashboardController;
use App\Http\Controllers\Kasir\KasirPosController;
// use App\Http\Controllers\Kasir\PasienController;
use App\Http\Controllers\Kasir\PendaftaranController;
use App\Http\Controllers\Kasir\TransaksiPaymentController;
use App\Http\Controllers\Kasir\TransaksiPostingController;
use App\Http\Controllers\Kasir\TransaksiQrisController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\DokterUi\AntrianPageController;
use App\Http\Controllers\DokterUi\DashboardPageController;
use App\Http\Controllers\DokterUi\EresepCreatePageController;
use App\Http\Controllers\DokterUi\EresepIndexPageController;
use App\Http\Controllers\DokterUi\EResepPageController;
use App\Http\Controllers\DokterUi\ItemSearchController;
use App\Http\Controllers\DokterUi\PasienPageController;
use App\Http\Controllers\DokterUi\PasienSearchController;
use App\Http\Controllers\DokterUi\RmeIndexPageController;
use App\Http\Controllers\DokterUi\RmePageController;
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

Route::middleware(['auth', 'verified', 'role:kasir'])->group(function () {
    Route::get('/kasir', [KasirDashboardController::class, 'index'])->name('kasir.dashboard');
    
    // POS Main
    Route::get('/kasir/pos', [KasirPosController::class, 'index'])->name('kasir.pos.index');

    // Items
    Route::get('/kasir/items', [ItemController::class, 'index'])->name('kasir.items.index');
    Route::get('/kasir/items/create', [ItemController::class, 'create'])->name('kasir.items.create');
    Route::post('/kasir/items', [ItemController::class, 'store'])->name('kasir.items.store');
    Route::get('/kasir/items/{item}/edit', [ItemController::class, 'edit'])->name('kasir.items.edit');
    Route::put('/kasir/items/{item}', [ItemController::class, 'update'])->name('kasir.items.update');
    Route::delete('/kasir/items/{item}', [ItemController::class, 'destroy'])->name('kasir.items.destroy');
    Route::post('/kasir/items/{item}/toggle', [ItemController::class, 'toggle'])->name('kasir.items.toggle');
    Route::post('/kasir/items/bulk-delete', [ItemController::class, 'bulkDelete'])->name('kasir.items.bulk-delete');
    Route::post('/kasir/items/bulk-toggle', [ItemController::class, 'bulkToggle'])->name('kasir.items.bulk-toggle');

    // Pendaftaran
    Route::get('/kasir/pendaftaran', [PendaftaranController::class, 'index'])->name('kasir.pendaftaran.index');
    Route::post('/kasir/pendaftaran', [PendaftaranController::class, 'store'])->name('kasir.pendaftaran.store');

    // Pasien
    /*
    Route::get('/kasir/pasien', [PasienController::class, 'index'])->name('kasir.pasien.index');
    Route::get('/kasir/pasien/create', [PasienController::class, 'create'])->name('kasir.pasien.create');
    Route::post('/kasir/pasien', [PasienController::class, 'store'])->name('kasir.pasien.store');
    Route::get('/kasir/pasien/{pasien}/edit', [PasienController::class, 'edit'])->name('kasir.pasien.edit');
    Route::put('/kasir/pasien/{pasien}', [PasienController::class, 'update'])->name('kasir.pasien.update');
    */
    
    // POS Actions
    Route::post('/kasir/pos/transaksi/create', [KasirPosController::class, 'createTransaction'])
        ->name('kasir.pos.transaksi.create');
    Route::post('/kasir/pos/transaksi/{id_transaksi}/select', [KasirPosController::class, 'selectTransaction'])
        ->name('kasir.pos.transaksi.select');
    
    // POS Items
    Route::get('/kasir/pos/items/search', [KasirPosController::class, 'searchItems'])
        ->name('kasir.pos.items.search');
    Route::post('/kasir/pos/transaksi/{id_transaksi}/items', [KasirPosController::class, 'addItem'])
        ->name('kasir.pos.items.add');
    Route::post('/kasir/pos/transaksi/{id_transaksi}/items/{id_detail}/qty', [KasirPosController::class, 'updateQty'])
        ->name('kasir.pos.items.qty');
    Route::post('/kasir/pos/transaksi/{id_transaksi}/items/{id_detail}/remove', [KasirPosController::class, 'removeItem'])
        ->name('kasir.pos.items.remove');

    // Payments
    Route::post('/kasir/transaksi/{id_transaksi}/pay-cash', [TransaksiPaymentController::class, 'payCash'])
        ->name('kasir.transaksi.pay-cash');
    Route::post('/kasir/transaksi/{id_transaksi}/pay-qris', [TransaksiQrisController::class, 'payQris'])
        ->name('kasir.transaksi.pay-qris');
        
    // Invoice
    Route::get('/kasir/transaksi/{id_transaksi}/invoice', [InvoiceController::class, 'show'])
        ->name('kasir.transaksi.invoice');
});

Route::middleware(['auth', 'verified', 'role:kasir'])->post(
    '/kasir/transaksi/{id_transaksi}/finalize',
    [TransaksiPostingController::class, 'finalize']
)->name('kasir.transaksi.finalize');

Route::middleware(['auth', 'verified', 'role:dokter'])->get('/dokter', function () {
    return redirect()->route('dokter.ui.dashboard');
})->name('dokter.dashboard');

Route::middleware(['auth', 'verified', 'role:dokter'])
    ->prefix('dokter/ui')
    ->name('dokter.ui.')
    ->group(function () {
        Route::get('/dashboard', [DashboardPageController::class, 'index'])->name('dashboard');
        Route::get('/antrian', [AntrianPageController::class, 'index'])->name('antrian.index');
        Route::get('/pasien', [PasienPageController::class, 'index'])->name('pasien.index');
        Route::get('/pasien/{pasien}', [PasienPageController::class, 'show'])->name('pasien.show');
        Route::get('/pasien/search', PasienSearchController::class)->name('pasien.search');
        Route::get('/items/search', ItemSearchController::class)->name('items.search');
        Route::get('/eresep', [EresepIndexPageController::class, 'index'])->name('eresep.index');
        Route::get('/eresep/create', [EresepCreatePageController::class, 'create'])->name('eresep.create');
        Route::post('/eresep/bulk-delete', [EresepIndexPageController::class, 'bulkDelete'])->name('eresep.bulkDelete');
        Route::post('/eresep/from-rme', [EresepCreatePageController::class, 'storeFromRme'])->name('eresep.store-from-rme');
        Route::post('/eresep/from-pasien', [EresepCreatePageController::class, 'storeFromPasien'])->name('eresep.store-from-pasien');
        Route::post('/eresep/standalone', [EresepCreatePageController::class, 'storeStandalone'])->name('eresep.store-standalone');
        Route::get('/eresep/{eresep}', [EResepPageController::class, 'show'])->name('eresep.show');
        Route::post('/eresep/{eresep}', [EResepPageController::class, 'update'])->name('eresep.update');
        Route::post('/eresep/{eresep}/finalize', [EResepPageController::class, 'finalize'])->name('eresep.finalize');
        Route::get('/rme', [RmeIndexPageController::class, 'index'])->name('rme.index');
        Route::get('/rme/{rme}', [RmePageController::class, 'show'])->name('rme.show');
        Route::put('/rme/{rme}', [RmePageController::class, 'update'])->name('rme.update');
        Route::post('/rme/{rme}/finalize', [RmePageController::class, 'finalize'])->name('rme.finalize');
        Route::post('/rme/{rme}/cancel', [RmePageController::class, 'cancel'])->name('rme.cancel');
    });

// profile (all roles)
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
