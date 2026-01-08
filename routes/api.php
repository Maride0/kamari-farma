<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Kasir\TransaksiPostingController;
use App\Http\Controllers\Kasir\TransaksiPaymentController;

Route::post('kasir/transaksi/{id_transaksi}/finalize', [TransaksiPostingController::class, 'finalize']);
Route::post('kasir/transaksi/{id_transaksi}/pay-cash', [TransaksiPaymentController::class, 'payCash']);
