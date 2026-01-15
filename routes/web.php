<?php

use App\Http\Controllers\Kasir\ItemController;
use App\Http\Controllers\Kasir\InvoiceController;
use App\Http\Controllers\Kasir\KasirDashboardController;
use App\Http\Controllers\Kasir\KasirPosController;
use App\Http\Controllers\Kasir\KasirRiwayatController;
use App\Http\Controllers\Kasir\LaporanAkuntansiController;
use App\Http\Controllers\Kasir\LaporanPenjualanController;
use App\Http\Controllers\Kasir\PasienController;
use App\Http\Controllers\Kasir\PendaftaranController;
use App\Http\Controllers\Kasir\CoaController;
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
use App\Http\Controllers\MidtransWebhookController;

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome'));
Route::post('/midtrans/webhook', [MidtransWebhookController::class, 'handle'])
    ->name('midtrans.webhook.alias');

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

/**
 * =========================
 * KASIR
 * =========================
 */
Route::middleware(['auth', 'verified', 'role:kasir'])
    ->prefix('kasir')
    ->name('kasir.')
    ->group(function () {

        Route::get('/', [KasirDashboardController::class, 'index'])->name('dashboard');

        // POS Main
        Route::get('/pos', [KasirPosController::class, 'index'])->name('pos.index');
        Route::get('/riwayat', [KasirRiwayatController::class, 'index'])->name('riwayat.index');
        Route::get('/riwayat/{id_transaksi}', [KasirRiwayatController::class, 'show'])->name('riwayat.show');
        Route::post('/riwayat/bulk-delete', [KasirRiwayatController::class, 'bulkDelete'])->name('riwayat.bulk-delete');
        Route::get('/laporan/jurnal-umum', [LaporanAkuntansiController::class, 'jurnalUmum'])->name('laporan.jurnal-umum');
        Route::get('/laporan/jurnal-umum/cetak', [LaporanAkuntansiController::class, 'jurnalUmumCetak'])->name('laporan.jurnal-umum.cetak');
        Route::get('/laporan/buku-besar', [LaporanAkuntansiController::class, 'bukuBesar'])->name('laporan.buku-besar');
        Route::get('/laporan/penjualan', [LaporanPenjualanController::class, 'index'])->name('laporan.penjualan');
        Route::get('/laporan/jasa-dokter', [LaporanAkuntansiController::class, 'laporanJasaDokter'])->name('laporan.jasa-dokter');
        Route::post('/laporan/jasa-dokter/{id_transaksi}/bayar', [LaporanAkuntansiController::class, 'bayarJasaDokter'])->name('laporan.jasa-dokter.bayar');

        // Items
        Route::get('/items', [ItemController::class, 'index'])->name('items.index');
        Route::get('/items/create', [ItemController::class, 'create'])->name('items.create');
        Route::post('/items', [ItemController::class, 'store'])->name('items.store');
        Route::get('/items/{item}/edit', [ItemController::class, 'edit'])->name('items.edit');
        Route::put('/items/{item}', [ItemController::class, 'update'])->name('items.update');
        Route::delete('/items/{item}', [ItemController::class, 'destroy'])->name('items.destroy');
        Route::post('/items/{item}/toggle', [ItemController::class, 'toggle'])->name('items.toggle');
        Route::post('/items/bulk-delete', [ItemController::class, 'bulkDelete'])->name('items.bulk-delete');
        Route::post('/items/bulk-toggle', [ItemController::class, 'bulkToggle'])->name('items.bulk-toggle');

        // COA
        Route::get('/coa', [CoaController::class, 'index'])->name('coa.index');
        Route::get('/coa/create', [CoaController::class, 'create'])->name('coa.create');
        Route::post('/coa', [CoaController::class, 'store'])->name('coa.store');
        Route::get('/coa/{coa}/edit', [CoaController::class, 'edit'])->name('coa.edit');
        Route::put('/coa/{coa}', [CoaController::class, 'update'])->name('coa.update');
        Route::delete('/coa/{coa}', [CoaController::class, 'destroy'])->name('coa.destroy');

        // Pendaftaran
        Route::get('/pendaftaran', [PendaftaranController::class, 'index'])->name('pendaftaran.index');
        Route::post('/pendaftaran', [PendaftaranController::class, 'store'])->name('pendaftaran.store');

        // Pasien (REST-ish lite)
        Route::get('/pasien', [PasienController::class, 'index'])->name('pasien.index');
        Route::get('/pasien/create', [PasienController::class, 'create'])->name('pasien.create');
        Route::post('/pasien', [PasienController::class, 'store'])->name('pasien.store');
        Route::post('/pasien/bulk-delete', [PasienController::class, 'bulkDelete'])->name('pasien.bulk-delete');
        Route::get('/pasien/{pasien}/edit', [PasienController::class, 'edit'])->name('pasien.edit');
        Route::put('/pasien/{pasien}', [PasienController::class, 'update'])->name('pasien.update');

        // POS Actions
        Route::post('/pos/transaksi/create', [KasirPosController::class, 'createTransaction'])
            ->name('pos.transaksi.create');
        Route::post('/pos/transaksi/{id_transaksi}/select', [KasirPosController::class, 'selectTransaction'])
            ->name('pos.transaksi.select');
        Route::post('/pos/transaksi/{id_transaksi}/identity', [KasirPosController::class, 'updateIdentity'])
            ->name('pos.transaksi.identity');
        Route::post('/pos/transaksi/{id_transaksi}/discount', [KasirPosController::class, 'applyDiscount'])
            ->name('pos.transaksi.discount');
        Route::post('/pos/transaksi/{id_transaksi}/reset-payment', [KasirPosController::class, 'resetPayment'])
            ->name('pos.transaksi.reset-payment');
        Route::delete('/transaksi/{id_transaksi}', [KasirPosController::class, 'destroyTransaction'])
            ->name('pos.transaksi.destroy');

        // POS Items
        Route::get('/pos/items/search', [KasirPosController::class, 'searchItems'])
            ->name('pos.items.search');
        Route::post('/pos/transaksi/{id_transaksi}/items', [KasirPosController::class, 'addItem'])
            ->name('pos.items.add');
        Route::post('/pos/transaksi/{id_transaksi}/items/{id_detail}/qty', [KasirPosController::class, 'updateQty'])
            ->name('pos.items.qty');
        Route::post('/pos/transaksi/{id_transaksi}/items/{id_detail}/remove', [KasirPosController::class, 'removeItem'])
            ->name('pos.items.remove');

        // Payments
        Route::post('/transaksi/{id_transaksi}/pay-cash', [TransaksiPaymentController::class, 'payCash'])
            ->name('transaksi.pay-cash');
        Route::post('/transaksi/{id_transaksi}/pay-qris', [TransaksiQrisController::class, 'payQris'])
            ->name('transaksi.pay-qris');

        // Finalize (dibawa masuk group biar konsisten middleware/prefix)
        Route::post('/transaksi/{id_transaksi}/finalize', [TransaksiPostingController::class, 'finalize'])
            ->name('transaksi.finalize');

        // Invoice
        Route::get('/transaksi/{id_transaksi}/invoice', [InvoiceController::class, 'show'])
            ->name('transaksi.invoice');
    });

/**
 * =========================
 * DOKTER
 * =========================
 */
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
        Route::get('/pasien/search', PasienSearchController::class)->name('pasien.search');
        Route::get('/pasien/{pasien}', [PasienPageController::class, 'show'])->name('pasien.show');

        Route::get('/items/search', ItemSearchController::class)->name('items.search');

        Route::get('/eresep', [EresepIndexPageController::class, 'index'])->name('eresep.index');
        Route::get('/eresep/create', [EresepCreatePageController::class, 'create'])->name('eresep.create');
        Route::post('/eresep/bulk-delete', [EresepIndexPageController::class, 'bulkDelete'])->name('eresep.bulkDelete');
        Route::post('/eresep/from-rme', [EresepCreatePageController::class, 'storeFromRme'])->name('eresep.store-from-rme');
        Route::post('/eresep/from-pasien', [EresepCreatePageController::class, 'storeFromPasien'])->name('eresep.store-from-pasien');
        Route::post('/eresep/standalone', [EresepCreatePageController::class, 'storeStandalone'])->name('eresep.store-standalone');
        Route::get('/eresep/{eresep}', [EResepPageController::class, 'show'])->name('eresep.show');
        Route::put('/eresep/{eresep}', [EResepPageController::class, 'update'])->name('eresep.update');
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
