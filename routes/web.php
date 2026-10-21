<?php

use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\CoaController as AdminCoaController;
use App\Http\Controllers\Admin\DokterController as AdminDokterController;
use App\Http\Controllers\Admin\ItemController as AdminItemController;
use App\Http\Controllers\Admin\LaporanAkuntansiController as AdminLaporanAkuntansiController;
use App\Http\Controllers\Admin\LaporanPenjualanController as AdminLaporanPenjualanController;
use App\Http\Controllers\Admin\PembayaranSettlementController;
use App\Http\Controllers\Admin\SatuanController as AdminSatuanController;
use App\Http\Controllers\Admin\SettingController as AdminSettingController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Kasir\ItemController;
use App\Http\Controllers\Kasir\InvoiceController;
use App\Http\Controllers\Kasir\KasirDashboardController;
use App\Http\Controllers\Kasir\KasirPosController;
use App\Http\Controllers\Kasir\KasirRiwayatController;
use App\Http\Controllers\Kasir\PasienController;
use App\Http\Controllers\Kasir\PendaftaranController;
use App\Http\Controllers\Kasir\CoaController;
use App\Http\Controllers\Kasir\SatuanController;
use App\Http\Controllers\Kasir\TransaksiPaymentController;
use App\Http\Controllers\Kasir\TransaksiPostingController;
use App\Http\Controllers\Kasir\TransaksiQrisController;

use App\Http\Controllers\ProfileController;

use App\Http\Controllers\DokterUi\AntrianPageController;
use App\Http\Controllers\DokterUi\DashboardPageController;
use App\Http\Controllers\DokterUi\EresepCreatePageController;
use App\Http\Controllers\DokterUi\EresepIndexPageController;
use App\Http\Controllers\DokterUi\EResepPageController;
use App\Http\Controllers\DokterUi\ItemJasaController;
use App\Http\Controllers\DokterUi\ItemSearchController;
use App\Http\Controllers\DokterUi\ItemMaterialController;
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
        'apoteker' => redirect()->route('apoteker.dashboard'),
        default  => abort(403),
    };
})->middleware(['auth', 'verified'])->name('dashboard');

// dashboards per role
Route::middleware(['auth', 'verified', 'role:admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

        // Laporan
        Route::get('/laporan/jurnal-umum', [AdminLaporanAkuntansiController::class, 'jurnalUmum'])->name('laporan.jurnal-umum');
        Route::get('/laporan/jurnal-umum/cetak', [AdminLaporanAkuntansiController::class, 'jurnalUmumCetak'])->name('laporan.jurnal-umum.cetak');
        Route::get('/laporan/buku-besar', [AdminLaporanAkuntansiController::class, 'bukuBesar'])->name('laporan.buku-besar');
        Route::get('/laporan/buku-besar/cetak', [AdminLaporanAkuntansiController::class, 'bukuBesarCetak'])->name('laporan.buku-besar.cetak');
        Route::get('/laporan/penjualan', [AdminLaporanPenjualanController::class, 'index'])->name('laporan.penjualan');
        Route::get('/laporan/penjualan/cetak', [AdminLaporanPenjualanController::class, 'cetak'])->name('laporan.penjualan.cetak');
        Route::get('/laporan/jasa-dokter', [AdminLaporanAkuntansiController::class, 'laporanJasaDokter'])->name('laporan.jasa-dokter');
        Route::get('/laporan/jasa-dokter/cetak', [AdminLaporanAkuntansiController::class, 'laporanJasaDokterCetak'])->name('laporan.jasa-dokter.cetak');
        Route::get('/laporan/jasa-dokter/settlement/{settlement}/cetak', \App\Http\Controllers\Admin\DoctorHonorSettlementPrintController::class)->name('laporan.jasa-dokter.settlement.cetak');
        Route::post('/laporan/jasa-dokter/cairkan', [AdminLaporanAkuntansiController::class, 'cairkanFeeDokter'])->name('laporan.jasa-dokter.cairkan');
        Route::post('/pembayaran/{id}/settle-bank', [PembayaranSettlementController::class, 'markSettled'])->name('pembayaran.settle-bank');

        // Master data
        Route::resource('users', AdminUserController::class)->names('users');
        Route::resource('dokter', AdminDokterController::class)->names('dokter');
        Route::get('/schedules', [\App\Http\Controllers\Admin\DoctorScheduleController::class, 'overview'])->name('schedules.index');
        Route::get('/schedules/create', [\App\Http\Controllers\Admin\DoctorScheduleController::class, 'create'])->name('schedules.create');
        Route::post('/schedules', [\App\Http\Controllers\Admin\DoctorScheduleController::class, 'storeBatch'])->name('schedules.store');
        Route::get('/dokter/{dokter}/schedules', [\App\Http\Controllers\Admin\DoctorScheduleController::class, 'index'])->name('dokter.schedules.index');
        Route::post('/dokter/{dokter}/schedules', [\App\Http\Controllers\Admin\DoctorScheduleController::class, 'store'])->name('dokter.schedules.store');
        Route::put('/dokter/{dokter}/schedules/{schedule}', [\App\Http\Controllers\Admin\DoctorScheduleController::class, 'update'])->name('dokter.schedules.update');
        Route::delete('/dokter/{dokter}/schedules/{schedule}', [\App\Http\Controllers\Admin\DoctorScheduleController::class, 'destroy'])->name('dokter.schedules.destroy');
        Route::resource('coa', AdminCoaController::class)->names('coa');
        Route::resource('satuan', AdminSatuanController::class)->names('satuan');
        Route::get('/settings', [AdminSettingController::class, 'index'])->name('settings.index');
        Route::get('/settings/umum', [AdminSettingController::class, 'umum'])->name('settings.umum');
        Route::get('/settings/akuntansi', [AdminSettingController::class, 'akuntansi'])->name('settings.akuntansi');
        Route::get('/settings/fee-dokter', [AdminSettingController::class, 'feeDokter'])->name('settings.fee-dokter');
        Route::get('/settings/qris', [AdminSettingController::class, 'qris'])->name('settings.qris');
        Route::post('/settings', [AdminSettingController::class, 'update'])->name('settings.update');
        Route::get('/items', [AdminItemController::class, 'index'])->name('items.index');
        Route::get('/items/create', [AdminItemController::class, 'create'])->name('items.create');
        Route::post('/items', [AdminItemController::class, 'store'])->name('items.store');
        Route::get('/items/{item}/edit', [AdminItemController::class, 'edit'])->name('items.edit');
        Route::put('/items/{item}', [AdminItemController::class, 'update'])->name('items.update');
        Route::post('/items/{item}/units', [AdminItemController::class, 'updateUnits'])->name('items.units.update');
        Route::delete('/items/{item}/units/{unit}', [AdminItemController::class, 'destroyUnit'])->name('items.units.destroy');
        Route::delete('/items/{item}', [AdminItemController::class, 'destroy'])->name('items.destroy');
        Route::post('/items/{item}/toggle', [AdminItemController::class, 'toggle'])->name('items.toggle');
        Route::post('/items/bulk-delete', [AdminItemController::class, 'bulkDelete'])->name('items.bulk-delete');
        Route::post('/items/bulk-toggle', [AdminItemController::class, 'bulkToggle'])->name('items.bulk-toggle');
    });

/**
 * =========================
 * KASIR
 * =========================
 */
Route::middleware(['auth', 'verified'])
    ->prefix('kasir')
    ->name('kasir.')
    ->group(function () {
        Route::middleware('role:kasir')->group(function () {

        Route::get('/', [KasirDashboardController::class, 'index'])->name('dashboard');

        // POS Main
        Route::get('/pos', [KasirPosController::class, 'index'])->name('pos.index');
        Route::get('/riwayat', [KasirRiwayatController::class, 'index'])->name('riwayat.index');
        Route::get('/riwayat/{id_transaksi}', [KasirRiwayatController::class, 'show'])->name('riwayat.show');
        Route::post('/riwayat/bulk-delete', [KasirRiwayatController::class, 'bulkDelete'])->name('riwayat.bulk-delete');
        Route::get('/antrean', [\App\Http\Controllers\Kasir\AntreanController::class, 'index'])->name('antrean.index');
        // Pendaftaran
        Route::get('/pendaftaran', [PendaftaranController::class, 'index'])->name('pendaftaran.index');
        Route::post('/pendaftaran', [PendaftaranController::class, 'store'])->name('pendaftaran.store');
        Route::get('/pendaftaran/sessions', [PendaftaranController::class, 'sessions'])->name('pendaftaran.sessions');
        Route::post('/pendaftaran/reservasi', [PendaftaranController::class, 'storeReservation'])->name('pendaftaran.reservasi.store');
        Route::post('/pendaftaran/registrasi/{registration}/check-in', [PendaftaranController::class, 'checkIn'])->name('pendaftaran.registration.check-in');
        Route::post('/pendaftaran/registrasi/{registration}/panggil', [PendaftaranController::class, 'callRegistration'])->name('pendaftaran.registration.call');
        Route::post('/pendaftaran/registrasi/{registration}/lewati', [PendaftaranController::class, 'skipRegistration'])->name('pendaftaran.registration.skip');
        Route::post('/pendaftaran/registrasi/{registration}/requeue', [PendaftaranController::class, 'requeueRegistration'])->name('pendaftaran.registration.requeue');
        Route::post('/pendaftaran/registrasi/{registration}/cancel', [PendaftaranController::class, 'cancelRegistration'])->name('pendaftaran.registration.cancel');
        Route::post('/pendaftaran/{rme}/cancel', [PendaftaranController::class, 'cancel'])->name('pendaftaran.cancel');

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
        Route::post('/pos/transaksi/{id_transaksi}/sync-qris-status', [KasirPosController::class, 'syncQrisStatus'])
            ->name('pos.transaksi.sync-qris-status');
        Route::delete('/transaksi/{id_transaksi}', [KasirPosController::class, 'destroyTransaction'])
            ->name('pos.transaksi.destroy');

        // POS Items
        Route::post('/pos/transaksi/{id_transaksi}/materials/import', [KasirPosController::class, 'importMaterials'])->name('pos.materials.import');
        Route::post('/pos/transaksi/{id_transaksi}/racikan/import', [KasirPosController::class, 'importRacikan'])
            ->name('pos.racikan.import');
        Route::post('/pos/transaksi/{id_transaksi}/racikan/{racikan}/packaging', [KasirPosController::class, 'resolveRacikanPackaging'])
            ->name('pos.racikan.packaging');
        Route::post('/pos/transaksi/{id_transaksi}/racikan/{racikan}/remove', [KasirPosController::class, 'removeRacikanGroup'])
            ->name('pos.racikan.remove');
        Route::get('/pos/items/search', [KasirPosController::class, 'searchItems'])
            ->name('pos.items.search');
        Route::post('/pos/transaksi/{id_transaksi}/items', [KasirPosController::class, 'addItem'])
            ->name('pos.items.add');
        Route::post('/pos/transaksi/{id_transaksi}/items/{id_detail}/qty', [KasirPosController::class, 'updateQty'])
            ->name('pos.items.qty');
        Route::post('/pos/transaksi/{id_transaksi}/items/{id_detail}/unit', [KasirPosController::class, 'updateUnit'])
            ->name('pos.items.unit');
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

        // Master-data management remains available only to admins for compatibility
        // with the historical /kasir URLs; POS continues using its operational endpoints above.
        Route::middleware('role:admin')->group(function () {
            Route::get('/items', [ItemController::class, 'index'])->name('items.index');
            Route::get('/items/create', [ItemController::class, 'create'])->name('items.create');
            Route::post('/items', [ItemController::class, 'store'])->name('items.store');
            Route::get('/items/{item}/edit', [ItemController::class, 'edit'])->name('items.edit');
            Route::put('/items/{item}', [ItemController::class, 'update'])->name('items.update');
            Route::post('/items/{item}/units', [ItemController::class, 'updateUnits'])->name('items.units.update');
            Route::delete('/items/{item}/units/{unit}', [ItemController::class, 'destroyUnit'])->name('items.units.destroy');
            Route::delete('/items/{item}', [ItemController::class, 'destroy'])->name('items.destroy');
            Route::post('/items/{item}/toggle', [ItemController::class, 'toggle'])->name('items.toggle');
            Route::post('/items/bulk-delete', [ItemController::class, 'bulkDelete'])->name('items.bulk-delete');
            Route::post('/items/bulk-toggle', [ItemController::class, 'bulkToggle'])->name('items.bulk-toggle');
            Route::resource('satuan', SatuanController::class)->names('satuan');
            Route::get('/coa', [CoaController::class, 'index'])->name('coa.index');
            Route::get('/coa/create', [CoaController::class, 'create'])->name('coa.create');
            Route::post('/coa', [CoaController::class, 'store'])->name('coa.store');
            Route::get('/coa/{coa}/edit', [CoaController::class, 'edit'])->name('coa.edit');
            Route::put('/coa/{coa}', [CoaController::class, 'update'])->name('coa.update');
            Route::delete('/coa/{coa}', [CoaController::class, 'destroy'])->name('coa.destroy');
        });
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
        Route::get('/items/racikan-search', \App\Http\Controllers\DokterUi\RacikanItemSearchController::class)->name('items.racikan-search');
        Route::get('/items/jasa', ItemJasaController::class)->name('items.jasa');
        Route::get('/items/materials', ItemMaterialController::class)->name('items.materials');

        Route::get('/eresep', [EresepIndexPageController::class, 'index'])->name('eresep.index');
        Route::get('/eresep/create', [EresepCreatePageController::class, 'create'])->name('eresep.create');
        Route::post('/eresep/bulk-delete', [EresepIndexPageController::class, 'bulkDelete'])->name('eresep.bulkDelete');
        Route::post('/eresep/from-rme', [EresepCreatePageController::class, 'storeFromRme'])->name('eresep.store-from-rme');
        Route::post('/eresep/from-pasien', [EresepCreatePageController::class, 'storeFromPasien'])->name('eresep.store-from-pasien');
        Route::get('/eresep/{eresep}/cetak', \App\Http\Controllers\DokterUi\PrescriptionPrintController::class)->name('eresep.print');
        Route::get('/eresep/{eresep}', [EResepPageController::class, 'show'])->name('eresep.show');
        Route::put('/eresep/{eresep}', [EResepPageController::class, 'update'])->name('eresep.update');
        Route::post('/eresep/{eresep}/finalize', [EResepPageController::class, 'finalize'])->name('eresep.finalize');
        Route::post('/eresep/{id_eresep}/cancel', [EResepPageController::class, 'cancel'])->name('eresep.cancel');
        Route::post('/eresep/{eresep}/racikan', [EResepPageController::class, 'createRacikan'])->name('eresep.racikan.store');
        Route::put('/eresep/{eresep}/racikan/{racikan}', [EResepPageController::class, 'updateRacikan'])->name('eresep.racikan.update');
        Route::delete('/eresep/{eresep}/racikan/{racikan}', [EResepPageController::class, 'deleteRacikan'])->name('eresep.racikan.destroy');

        Route::get('/rme', [RmeIndexPageController::class, 'index'])->name('rme.index');
        Route::get('/rme/{rme}', [RmePageController::class, 'show'])->name('rme.show');
        Route::post('/rme/{rme}/claim', [RmePageController::class, 'claim'])->name('rme.claim');
        Route::put('/rme/{rme}/alergi', \App\Http\Controllers\DokterUi\PatientAllergyController::class)->name('rme.alergi.update');
        Route::put('/rme/{rme}', [RmePageController::class, 'update'])->name('rme.update');
        Route::put('/rme/{rme}/layanan/{layanan}/materials', [RmePageController::class, 'updateMaterials'])->name('rme.layanan.materials.update');
        Route::post('/rme/{rme}/finalize', [RmePageController::class, 'finalize'])->name('rme.finalize');
        Route::post('/rme/{rme}/cancel', [RmePageController::class, 'cancel'])->name('rme.cancel');
    });

Route::middleware(['auth', 'verified', 'role:apoteker'])
    ->prefix('apoteker')
    ->name('apoteker.')
    ->group(function () {
        Route::get('/', fn () => redirect()->route('apoteker.queue.index'))->name('dashboard');
        Route::get('/antrian', [\App\Http\Controllers\Apoteker\PharmacyQueueController::class, 'index'])->name('queue.index');
        Route::get('/antrian/{queue}', [\App\Http\Controllers\Apoteker\PharmacyQueueController::class, 'show'])->name('queue.show');
        Route::post('/antrian/{queue}/status', [\App\Http\Controllers\Apoteker\PharmacyQueueController::class, 'transition'])->name('queue.transition');
    });

// profile (all roles)
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
