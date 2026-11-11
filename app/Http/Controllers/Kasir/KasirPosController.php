<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\Pembayaran;
use App\Models\PosBillingExclusion;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Services\ClinicalSaleClaimService;
use App\Services\Kasir\PosCartService;
use App\Services\Kasir\RacikanIngredientImportService;
use App\Services\Kasir\RacikanPosComponentService;
use App\Services\Kasir\RmeMaterialImportService;
use App\Services\PaymentService;
use App\Services\TransactionIdentityService;
use App\View\CashierError;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class KasirPosController extends Controller
{
    public function index(Request $request)
    {
        $kasir = $this->requireKasir();

        $settledStatuses = Pembayaran::SUCCESSFUL_STATUSES;
        $inProgressStatuses = Pembayaran::QRIS_IN_PROGRESS;
        $failedStatuses = ['expire', 'expired', 'cancel', 'deny', 'failure', 'failed'];

        $paidParam = $request->query('paid');
        $paidTrx = null;
        if ($paidParam) {
            $paidTrx = TransaksiPenjualan::whereKey($paidParam)->orWhere('no_transaksi', $paidParam)->first();
        }

        $rmeVisits = Rme::with(['pasien', 'dokter.user', 'eResep.items.item'])
            ->where('status_rme', 'final')
            ->where(function ($query) {
                $query->whereDoesntHave('eResep')
                    ->orWhereHas('eResep', function ($subQuery) {
                        $subQuery->where('status_eresep', 'final');
                    });
            })
            ->tap(fn ($query) => app(ClinicalSaleClaimService::class)->availableVisits($query))
            ->orderByDesc('tgl_kunjungan')
            ->limit(50)
            ->get();

        $transactions = TransaksiPenjualan::with(['kasir.user'])
            ->withCount('detailTransaksis')
            ->where('status_pembayaran', 'unpaid')
            ->whereDoesntHave('pembayarans', fn ($query) => $query->successful())
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $transactions->each(function ($trx) {
            $trx->display_ref = $this->formatDisplayRef($trx);
        });

        $selectedId = $request->get('trx') ?: $kasir->active_transaksi_id;
        $selected = null;
        $paidTransaksi = null;
        $isPaidScreen = false;
        if ($paidTrx) {
            $selectedId = $paidTrx->id_transaksi;
        }
        $cartItems = collect();
        $summary = [
            'subtotal' => 0,
            'diskon' => 0,
            'total' => 0,
        ];
        $qrisPayment = null;
        $paymentDisabled = true;
        $hasSuccessfulPayment = false;

        if ($selectedId) {
            $selected = TransaksiPenjualan::with(['detailTransaksis.item.itemUnits.satuan', 'kasir.user', 'pasien', 'dokter.user', 'eResep'])
                ->whereKey($selectedId)
                ->first();

        }

        if ($paidParam && ! $paidTransaksi) {
            $paidTransaksi = null;
            $isPaidScreen = false;
        }

        $qrisFlags = [
            'is_in_progress' => false,
            'is_failed' => false,
            'is_settled' => false,
        ];

        $materialLoadError = null;
        $racikanLoadError = null;
        if ($selected) {
            try {
                DB::transaction(function () use ($selected) {
                    $locked = app(ClinicalSaleClaimService::class)->lockTransaction($selected->id_transaksi);
                    if (app(PosCartService::class)->isLocked($locked)) {
                        return;
                    }
                    $rme = $locked->id_rme ? Rme::find($locked->id_rme) : null;
                    if ($rme?->status_rme === Rme::STATUS_FINAL) {
                        $this->syncRmeCart($locked, $rme);
                    } else {
                        app(RmeMaterialImportService::class)->reconcile($locked);
                        app(RacikanIngredientImportService::class)->reconcile($locked);
                    }
                });
            } catch (\Illuminate\Database\QueryException $exception) {
                report($exception);
                $materialLoadError = 'Transaksi sedang berubah atau penyimpanan gagal. Muat ulang dan coba kembali.';
            } catch (RuntimeException $exception) {
                $materialLoadError = $this->cashierMessage($exception);
            }
            $selected->refresh()->load('detailTransaksis.item.itemUnits.satuan');
            $cartItems = $selected->detailTransaksis;
            $totals = app(PaymentService::class)->calculateTotals($selected);
            $summary = [
                'subtotal' => $totals['subtotal'],
                'diskon' => $totals['diskon'],
                'discount_percent' => $totals['discount_percent'],
                'total' => $totals['total'],
            ];

            $latestQris = Pembayaran::where('id_transaksi', $selected->id_transaksi)
                ->where('metode_pembayaran', 'qris')
                ->latestAttempt()
                ->first();

            if ($latestQris) {
                $qrisPayment = [
                    'id_pembayaran' => $latestQris->id_pembayaran,
                    'order_id' => $latestQris->order_id,
                    'snap_token' => $latestQris->snap_token,
                    'status_pembayaran' => Pembayaran::normalizeQrisStatus($latestQris->status_pembayaran),
                    'created_at' => optional($latestQris->created_at)->format('d-m-Y H:i'),
                ];
                $qrisFlags = [
                    'is_in_progress' => in_array(Pembayaran::normalizeQrisStatus($latestQris->status_pembayaran), Pembayaran::QRIS_IN_PROGRESS, true),
                    'is_failed' => in_array(Pembayaran::normalizeQrisStatus($latestQris->status_pembayaran), Pembayaran::QRIS_TERMINAL, true),
                    'is_settled' => in_array(Pembayaran::normalizeQrisStatus($latestQris->status_pembayaran), Pembayaran::QRIS_PAID, true),
                ];
            }

            $hasSuccessfulPayment = $selected->pembayarans()->successful()->exists();
            $paymentDisabled = $selected->status_pembayaran !== 'unpaid' || $hasSuccessfulPayment;
            // A redirect or Snap callback is not authoritative payment evidence.
            if ($paidParam && $hasSuccessfulPayment) {
                $paidTransaksi = $selected;
                $paidTransaksi->display_ref = $this->formatDisplayRef($selected);
                $isPaidScreen = true;
            }
        }

        $cartService = app(PosCartService::class);
        $isLocked = $selected ? $cartService->isLocked($selected) : false;
        $lockMessage = null;

        if ($selected && $isLocked) {
            $lockMessage = $hasSuccessfulPayment
                ? 'Pembayaran sudah berhasil. Transaksi hanya dapat dilihat.'
                : ($qrisFlags['is_in_progress']
                ? 'Pembayaran QRIS menunggu konfirmasi. Keranjang terkunci; gunakan Lanjutkan QRIS atau Cek Status QRIS.'
                : ($selected->finalized_at !== null
                ? 'Transaksi sudah difinalisasi. Keranjang tidak dapat diedit; pembayaran tetap dapat dilanjutkan.'
                : ($cartService->hasRevenuePosting($selected)
                ? 'Transaksi sudah diposting. Keranjang tidak dapat diedit.'
                : ($selected->status_pembayaran !== 'unpaid'
                ? 'Transaksi terkunci ('.strtoupper((string) $selected->status_pembayaran).'). Tidak bisa diedit.'
                : 'Pembayaran sudah dibuat. Gunakan Cek Status QRIS untuk memeriksa pembayaran.'))));
        }

        return view('kasir.pos', [
            'kasir' => $kasir,
            'rmeVisits' => $rmeVisits,
            'transactions' => $transactions,
            'selected' => $selected,
            'cartItems' => $cartItems,
            'summary' => $summary,
            'isLocked' => $isLocked,
            'lockMessage' => $lockMessage,
            'qrisPayment' => $qrisPayment,
            'qrisFlags' => $qrisFlags,
            'paymentDisabled' => $paymentDisabled,
            'hasSuccessfulPayment' => $hasSuccessfulPayment,
            'settledStatuses' => $settledStatuses,
            'failedStatuses' => $failedStatuses,
            'inProgressStatuses' => $inProgressStatuses,
            'paidTransaksi' => $paidTransaksi,
            'isPaidScreen' => $isPaidScreen,
            'materialLoadError' => $materialLoadError,
            'racikanLoadError' => $racikanLoadError,
            'rmeMaterials' => $selected ? app(RmeMaterialImportService::class)->describe($selected) : collect(),
            'racikanIngredients' => $selected ? app(RacikanIngredientImportService::class)->describe($selected) : collect(),
            'racikanGroupStates' => $selected ? $selected->racikanPosGroups()->with('racikan')->get()->keyBy('e_resep_racikan_id') : collect(),
            'racikanGroupTotals' => $selected ? app(RacikanPosComponentService::class)->groupTotals($selected) : collect(),
            'racikanPrescriptions' => $selected && ! $selected->id_eresep && ! $isLocked
                ? EResep::with('pasien')->where('status_eresep', 'final')->whereHas('racikans')
                    ->tap(fn ($q) => app(ClinicalSaleClaimService::class)->availablePrescriptions($q))
                    ->whereDoesntHave('items')->latest()->limit(30)->get()
                : collect(),
        ]);
    }

    public function createTransaction(Request $request): RedirectResponse
    {
        $kasir = $this->requireKasir();

        $payload = $request->validate([
            'id_rme' => ['nullable', 'string', 'exists:rmes,id_rme'],
            'selected_transaksi_id' => ['nullable', 'string', 'exists:transaksi_penjualans,id_transaksi'],
            'prescription_quantities' => ['sometimes', 'array'],
            'prescription_quantities.*' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);

        if (! ($payload['id_rme'] ?? null)) {
            $trx = new TransaksiPenjualan([
                'id_transaksi' => $this->generateId('TRX'),
                'no_transaksi' => $this->generateId('TRX'),
                'id_kasir' => $kasir->id_kasir,
                'id_pasien' => null,
                'id_dokter' => null,
                'id_rme' => null,
                'tgl_transaksi' => now()->toDateString(),
                'subtotal' => 0,
                'diskon' => 0,
                'total' => 0,
                'status_pembayaran' => 'unpaid',
            ]);
            $trx->save();

            $kasir->active_transaksi_id = $trx->id_transaksi;
            $kasir->save();

            return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
        }

        $rme = Rme::whereKey($payload['id_rme'])->first();
        if (! $rme || $rme->status_rme !== 'final') {
            return back()->withErrors(['transaksi' => 'RME belum final atau tidak ditemukan.']);
        }

        $selectedTransaksiId = $payload['selected_transaksi_id'] ?? null;
        try {
            [$trx, $warning] = DB::transaction(function () use ($kasir, $rme, $selectedTransaksiId, $payload) {
                $claims = app(ClinicalSaleClaimService::class);
                $cart = app(PosCartService::class);
                if ($selectedTransaksiId) {
                    $trx = $claims->lockTransaction($selectedTransaksiId, $rme->id_rme);
                    $cart->assertEditable($trx);
                } else {
                    $trx = $claims->owner($rme->id_rme);
                    if ($trx && ($trx->finalized_at !== null || $cart->hasRevenuePosting($trx))) {
                        // Existing processed transaction may be opened, never reconstructed.
                        $kasir->active_transaksi_id = $trx->id_transaksi;
                        $kasir->save();

                        return [$trx, 'Transaksi kunjungan ini sudah difinalisasi dan dibuka dalam mode hanya-baca.'];
                    }
                    if (! $trx) {
                        $trx = TransaksiPenjualan::create([
                            'id_transaksi' => $this->generateId('TRX'), 'no_transaksi' => $this->generateId('TRX'),
                            'id_kasir' => $kasir->id_kasir, 'tgl_transaksi' => now()->toDateString(),
                            'subtotal' => 0, 'diskon' => 0, 'total' => 0, 'status_pembayaran' => 'unpaid',
                        ]);
                    }
                }
                if (! empty($payload['prescription_quantities'])) {
                    $billing = app(\App\Services\Kasir\PrescriptionBillingQuantityService::class);
                    $billing->assertCashier($trx, $kasir);
                    app(TransactionIdentityService::class)->inherit($trx, $rme);
                    $trx->save();
                    foreach ($payload['prescription_quantities'] as $sourceId => $qty) {
                        $billing->setQuantity($trx, (int) $sourceId, (int) $qty, $kasir, true);
                    }
                }
                // Binding, clinical content, totals and active selection commit together.
                $missing = $this->syncRmeCart($trx, $rme);
                $kasir->active_transaksi_id = $trx->id_transaksi;
                $kasir->save();
                $warning = $missing ? 'Sebagian item resep tidak ditemukan: '.implode(', ', $missing).'.' : null;
                if ($rme->eResep && $rme->eResep->status_eresep !== 'final') {
                    $warning = trim(($warning ? $warning.' ' : '').'e-Resep belum final (menunggu dokter).');
                }

                return [$trx, $warning];
            }, 3);
        } catch (\Throwable $exception) {
            if (! $exception instanceof RuntimeException) {
                report($exception);
            }

            return back()->withErrors(['transaksi' => $exception instanceof RuntimeException && ! $exception instanceof \Illuminate\Database\QueryException
                ? $this->cashierMessage($exception)
                : 'Kunjungan belum dapat diimpor. Muat ulang dan coba kembali atau hubungi admin.']);
        }
        $redirect = redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);

        return $warning ? $redirect->with('pos_warning', $warning) : $redirect;
    }

    public function createExternalTransaction(Request $request): RedirectResponse
    {
        $kasir = $this->requireKasir();

        $payload = $request->validate([
            'id_pasien' => ['required', 'string', 'exists:pasiens,id_pasien'],
            'id_dokter' => ['required', 'string', 'exists:dokters,id_dokter'],
        ]);

        $trx = new TransaksiPenjualan([
            'id_transaksi' => $this->generateId('TRX'),
            'no_transaksi' => $this->generateId('TRX'),
            'id_kasir' => $kasir->id_kasir,
            'id_pasien' => $payload['id_pasien'],
            'id_dokter' => $payload['id_dokter'],
            'id_rme' => null,
            'tgl_transaksi' => now()->toDateString(),
            'subtotal' => 0,
            'diskon' => 0,
            'total' => 0,
            'status_pembayaran' => 'unpaid',
        ]);
        $trx->save();

        $kasir->active_transaksi_id = $trx->id_transaksi;
        $kasir->save();

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function updateIdentity(Request $request, string $id_transaksi): RedirectResponse
    {
        $kasir = $this->requireKasir();

        $payload = $request->validate([
            'id_pasien' => ['required', 'string', 'exists:pasiens,id_pasien'],
            'id_dokter' => ['required', 'string', 'exists:dokters,id_dokter'],
        ]);

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        if ($trx->id_rme) {
            abort(409, 'Transaksi dari RME tidak bisa diubah identitasnya.');
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Tidak bisa mengubah identitas.');
        }

        try {
            DB::transaction(function () use ($id_transaksi, $payload, $kasir, $cartService) {
                $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
                $cartService->assertEditable($trx);

                foreach (['id_pasien', 'id_dokter'] as $field) {
                    if ($trx->{$field} !== null && $trx->{$field} !== $payload[$field]) {
                        throw new RuntimeException('Identitas pasien dan dokter transaksi tidak dapat diganti.');
                    }
                }
                $trx->id_pasien = $payload['id_pasien'];
                $trx->id_dokter = $payload['id_dokter'];
                app(TransactionIdentityService::class)->inherit($trx);
                $trx->id_kasir = $trx->id_kasir ?: $kasir->id_kasir;
                $trx->save();
            });
        } catch (RuntimeException $exception) {
            return back()->withErrors(['transaksi' => $this->cashierMessage($exception)]);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function attachRme(Request $request, string $id_transaksi, PosCartService $service): JsonResponse
    {
        $payload = $request->validate([
            'id_rme' => ['required', 'string', 'exists:rmes,id_rme'],
        ]);

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        if ($service->isLocked($trx)) {
            return response()->json(['message' => 'Transaksi terkunci. Tidak bisa mengubah kunjungan.'], 409);
        }

        $rme = Rme::with(['pasien', 'dokter'])->whereKey($payload['id_rme'])->first();
        if (! $rme || $rme->status_rme !== 'final') {
            return response()->json(['message' => 'RME belum final atau tidak ditemukan.'], 422);
        }

        try {
            DB::transaction(function () use ($trx, $rme, $service) {
                $trx = app(ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi, $rme->id_rme);
                $service->assertEditable($trx);
                $this->syncRmeCart($trx, $rme);
            });
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $this->cashierMessage($exception)], 409);
        }

        $eResep = EResep::where('id_rme', $rme->id_rme)
            ->orderByDesc('id_eresep')
            ->first();

        return response()->json([
            'success' => true,
            'has_items' => $eResep
                ? EResepItem::where('id_eresep', $eResep->id_eresep)->exists()
                : false,
        ]);
    }

    public function copyEresepToTransaksi(string $id_transaksi): JsonResponse
    {
        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx)) {
            return response()->json(['message' => 'Transaksi terkunci. Tidak bisa menambah e-Resep.'], 409);
        }

        if (! $trx->id_rme) {
            return response()->json(['message' => 'Transaksi belum terhubung dengan RME.'], 422);
        }

        $rme = Rme::whereKey($trx->id_rme)->first();
        if (! $rme) {
            return response()->json(['message' => 'RME tidak ditemukan.'], 404);
        }

        $warning = null;
        $missingItems = [];
        try {
            $missingItems = DB::transaction(function () use ($trx, $rme, $cartService) {
                $locked = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi);
                $cartService->assertEditable($locked);

                return $this->syncRmeCart($locked, $rme);
            });
        } catch (\Throwable $exception) {
            Log::warning('kasir.pos.copy_eresep_failed', [
                'id_transaksi' => $trx->id_transaksi,
                'id_rme' => $rme->id_rme,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['success' => false, 'message' => $this->cashierMessage($exception)], 409);
        }

        if ($warning === null && $missingItems !== []) {
            $warning = 'Sebagian item resep tidak ditemukan: '.implode(', ', $missingItems).'.';
            session()->flash('pos_warning', $warning);
        }

        return response()->json([
            'success' => true,
            'warning' => $warning,
        ]);
    }

    public function selectTransaction(string $id_transaksi): RedirectResponse
    {
        $kasir = $this->requireKasir();

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        $kasir->active_transaksi_id = $trx->id_transaksi;
        $kasir->save();

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function destroyTransaction(string $id_transaksi): JsonResponse
    {
        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx) || $trx->status_pembayaran !== 'unpaid') {
            return response()->json(['message' => 'Transaksi terkunci atau sudah dibayar.'], 409);
        }

        try {
            DB::transaction(function () use ($id_transaksi, $cartService) {
                $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
                $cartService->assertEditable($trx);
                app(ClinicalSaleClaimService::class)->assertCancellable($trx);
                DetailTransaksi::where('id_transaksi', $trx->id_transaksi)->delete();
                $trx->delete();
            });
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $this->cashierMessage($exception)], 409);
        }

        return response()->json(['success' => true]);
    }

    public function applyDiscount(Request $request, string $id_transaksi): RedirectResponse
    {
        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx) || $trx->status_pembayaran !== 'unpaid') {
            return back()->withErrors(['transaksi' => 'Transaksi terkunci atau sudah dibayar.']);
        }

        $payload = $request->validate([
            'discount_percent' => ['required', 'integer', 'min:0', 'max:100'],
        ], [
            'discount_percent.integer' => 'Diskon harus berupa bilangan bulat antara 0 dan 100.',
        ]);

        try {
            DB::transaction(function () use ($id_transaksi, $payload, $cartService) {
                $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
                $cartService->assertEditable($trx);
                $trx->diskon = (int) $payload['discount_percent'];
                $trx->save();
                $this->refreshTotals($trx);
            });
        } catch (RuntimeException $exception) {
            return back()->withErrors(['transaksi' => $this->cashierMessage($exception)]);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function resetPayment(string $id_transaksi): JsonResponse
    {
        try {
            app(PaymentService::class)->resetPayment($id_transaksi);
        } catch (ModelNotFoundException $exception) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $this->cashierMessage($exception)], 409);
        }

        return response()->json(['success' => true]);
    }

    public function syncQrisStatus(string $id_transaksi): JsonResponse
    {
        $this->requireKasir();

        try {
            $pembayaran = app(PaymentService::class)->syncQrisStatus($id_transaksi);
        } catch (ModelNotFoundException $exception) {
            return response()->json(['message' => 'Pembayaran QRIS tidak ditemukan.'], 404);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $this->cashierMessage($exception)], 422);
        }

        return response()->json([
            'success' => true,
            'status_pembayaran' => $pembayaran->status_pembayaran,
            'transaksi_status' => $pembayaran->transaksiPenjualan?->status_pembayaran,
        ]);
    }

    public function addItem(Request $request, string $id_transaksi): JsonResponse|RedirectResponse
    {
        $kasir = $this->requireKasir();

        $payload = $request->validate([
            'id_item' => ['required', 'string', 'exists:items,id_item'],
        ]);

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Tidak bisa mengubah keranjang.');
        }

        try {
            DB::transaction(function () use ($id_transaksi, $payload, $cartService) {
                $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
                $cartService->assertEditable($trx);
                $item = Item::whereKey($payload['id_item'])->firstOrFail();
                if ($item->id_item === RacikanPosComponentService::FEE_ITEM_ID) {
                    throw new RuntimeException('Jasa Racik hanya dapat ditambahkan oleh resolusi racikan.');
                }
                $cartService->assertManualItemEligible($item);

                $defaultInfo = $cartService->defaultUnitInfo($item);
                $detail = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                    ->where('id_item', $item->id_item)
                    ->where('source', 'manual')
                    ->whereNull('eresep_item_id')
                    ->whereNull('e_resep_racikan_id')
                    ->where('satuan_snapshot', $defaultInfo['unit'])
                    ->whereNull('rme_layanan_material_id')
                    ->whereNull('rme_layanan_id')
                    ->whereNull('e_resep_racikan_ingredient_id')
                    ->whereNull('racikan_component_type')
                    ->first();

                $nextQty = $detail ? $detail->qty + 1 : 1;
                $unitInfo = $detail?->source === 'eresep'
                    ? $cartService->prescriptionUnitInfo($item, $detail->satuan_snapshot)
                    : $cartService->defaultUnitInfo($item);
                if ($detail && $detail->stock_factor_snapshot !== null && ! $cartService->manualUnitOptions($item)) {
                    throw new RuntimeException('Konfigurasi satuan item berubah. Periksa master item terlebih dahulu.');
                }
                if (! $cartService->isServiceItem($item)) {
                    $available = (int) ($item->stok ?? 0);
                    $otherQty = $trx->detailTransaksis()->where('id_item', $item->id_item)
                        ->when($detail, fn ($query) => $query->where('id_detail', '!=', $detail->id_detail))
                        ->get()->sum(fn ($row) => $cartService->stockBaseQty($row, $item));
                    $baseQty = $otherQty + $cartService->toBaseQty($nextQty, $unitInfo['factor_to_base']);
                    if ($available < $baseQty) {
                        throw new RuntimeException("Stok tidak cukup untuk {$item->nama_item}.");
                    }
                }

                if (! $detail) {
                    $detail = new DetailTransaksi([
                        'id_transaksi' => $trx->id_transaksi,
                        'id_item' => $item->id_item,
                        'nama_item_snapshot' => $item->nama_item,
                        'satuan_snapshot' => $unitInfo['unit'],
                        'stock_factor_snapshot' => $cartService->manualUnitOptions($item) ? $unitInfo['factor_to_base'] : null,
                        'qty' => 1,
                        'harga_satuan' => $unitInfo['unit_price'],
                        'subtotal' => (int) $unitInfo['unit_price'],
                        'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                        'source' => 'manual',
                    ]);
                    $detail->save();
                } else {
                    if ($cartService->manualUnitOptions($item)) {
                        $detail->stock_factor_snapshot = $unitInfo['factor_to_base'];
                    }
                    $detail->qty += 1;
                    $detail->harga_satuan = $unitInfo['unit_price'];
                    $detail->subtotal = $detail->qty * (int) $detail->harga_satuan;
                    $detail->save();
                }

                $this->refreshTotals($trx->refresh());
            });
        } catch (RuntimeException $exception) {
            $message = $this->cashierMessage($exception);

            return request()->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->withErrors(['items' => $message]);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function updateQty(Request $request, string $id_transaksi, int $id_detail): JsonResponse|RedirectResponse
    {
        $kasir = $this->requireKasir();

        $payload = $request->validate([
            'qty' => ['required', 'integer', 'min:1'],
        ]);

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Tidak bisa mengubah keranjang.');
        }

        try {
            DB::transaction(function () use ($id_transaksi, $id_detail, $payload, $cartService, $kasir) {
                $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
                $cartService->assertEditable($trx);
                $detail = DetailTransaksi::whereKey($id_detail)
                    ->where('id_transaksi', $trx->id_transaksi)
                    ->first();

                if (! $detail) {
                    throw new RuntimeException('Item transaksi tidak ditemukan.');
                }
                if ($detail) {
                    $billing = app(\App\Services\Kasir\PrescriptionBillingQuantityService::class);
                    if ($billing->ordinary($detail, $trx)) {
                        if (request()->hasAny(['id_item', 'source', 'eresep_item_id', 'rme_layanan_id', 'rme_layanan_material_id',
                            'e_resep_racikan_id', 'e_resep_racikan_ingredient_id', 'satuan', 'stock_factor_snapshot', 'harga_satuan'])) {
                            throw new RuntimeException(PosCartService::CLINICAL_READ_ONLY);
                        }
                        $billing->setQuantity($trx, (int) $detail->eresep_item_id, (int) $payload['qty'], $kasir);
                        $this->refreshTotals($trx->refresh());

                        return;
                    }
                    $cartService->assertGenericDetailEditable($detail);
                    $item = Item::whereKey($detail->id_item)->first();
                    if ($item) {
                        if ($cartService->isManualOrdinary($detail) && $detail->stock_factor_snapshot !== null
                            && ! $cartService->manualUnitOptions($item)) {
                            throw new RuntimeException('Konfigurasi satuan item berubah. Periksa master item terlebih dahulu.');
                        }
                        $unitInfo = $detail->source === 'eresep'
                            ? $cartService->prescriptionUnitInfo($item, $detail->satuan_snapshot)
                            : ($cartService->isManualOrdinary($detail) && $cartService->manualUnitOptions($item)
                                ? $cartService->manualUnitInfo($detail, $item, $detail->satuan_snapshot ?: $cartService->defaultUnitInfo($item)['unit'])
                                : $cartService->defaultUnitInfo($item));
                        $qty = (int) $payload['qty'];

                        $cartService->assertAggregateStock($trx, $item, $qty, $unitInfo['factor_to_base'], $detail->id_detail);
                        if ($cartService->isManualOrdinary($detail) && $cartService->manualUnitOptions($item)) {
                            $detail->stock_factor_snapshot = $unitInfo['factor_to_base'];
                        }

                        $detail->satuan_snapshot = $unitInfo['unit'];
                        $detail->harga_satuan = $unitInfo['unit_price'];
                        $detail->qty = $qty;
                        $detail->subtotal = $detail->qty * (int) $detail->harga_satuan;
                        $detail->save();
                    }
                }

                $this->refreshTotals($trx->refresh());
            });
        } catch (RuntimeException $exception) {
            $message = $this->cashierMessage($exception);

            return request()->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->withErrors(['items' => $message]);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function updateUnit(Request $request, string $id_transaksi, int $id_detail): JsonResponse|RedirectResponse
    {
        $kasir = $this->requireKasir();

        $payload = $request->validate([
            'satuan' => ['required', 'string'],
        ]);

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Tidak bisa mengubah keranjang.');
        }

        try {
            DB::transaction(function () use ($id_transaksi, $id_detail, $payload, $cartService) {
                $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
                $cartService->assertEditable($trx);
                $detail = DetailTransaksi::whereKey($id_detail)
                    ->where('id_transaksi', $trx->id_transaksi)
                    ->first();

                if ($detail) {
                    $cartService->assertGenericDetailEditable($detail);
                    $item = Item::whereKey($detail->id_item)->first();
                    if ($item) {
                        $unitInfo = $cartService->manualUnitInfo($detail, $item, $payload['satuan']);
                        $qty = (int) $detail->qty;
                        $cartService->assertAggregateStock($trx, $item, $qty, $unitInfo['factor_to_base'], $detail->id_detail);
                        $detail->stock_factor_snapshot = $unitInfo['factor_to_base'];

                        $detail->satuan_snapshot = $unitInfo['unit'];
                        $detail->harga_satuan = $unitInfo['unit_price'];
                        $detail->qty = $qty;
                        $detail->subtotal = $detail->qty * (int) $detail->harga_satuan;
                        $detail->save();
                    }
                }

                $this->refreshTotals($trx->refresh());
            });
        } catch (RuntimeException $exception) {
            $message = $this->cashierMessage($exception);

            return request()->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->withErrors(['items' => $message]);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function removeItem(string $id_transaksi, int $id_detail): JsonResponse|RedirectResponse
    {
        $kasir = $this->requireKasir();

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Tidak bisa mengubah keranjang.');
        }

        try {
            DB::transaction(function () use ($id_transaksi, $id_detail, $cartService, $kasir) {
                $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($id_transaksi);
                $cartService->assertEditable($trx);
                $detail = DetailTransaksi::whereKey($id_detail)
                    ->where('id_transaksi', $trx->id_transaksi)
                    ->first();
                if ($detail) {
                    $billing = app(\App\Services\Kasir\PrescriptionBillingQuantityService::class);
                    if ($billing->ordinary($detail, $trx)) {
                        $billing->assertCashier($trx, $kasir);
                    }
                    $cartService->removeBillingDetail($trx, $detail);
                }

                $this->refreshTotals($trx->refresh());
            });
        } catch (RuntimeException $exception) {
            $message = $this->cashierMessage($exception);

            return request()->expectsJson()
                ? response()->json(['message' => $message], 422)
                : back()->withErrors(['items' => $message]);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function searchItems(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $page = max((int) $request->query('page', 1), 1);
        $perPage = $query === '' ? 50 : 20;

        $baseQuery = app(PosCartService::class)->manualItemsQuery()
            ->when($query !== '', function ($builder) use ($query) {
                $builder->where('nama_item', 'like', '%'.$query.'%');
            });

        $items = (clone $baseQuery)
            ->orderBy('nama_item')
            ->forPage($page, $perPage)
            ->get(['id_item', 'nama_item', 'harga_default', 'satuan', 'is_active']);

        $hasMore = (clone $baseQuery)
            ->skip($page * $perPage)
            ->take(1)
            ->exists();

        return response()->json([
            'items' => $items,
            'next_page' => $hasMore ? $page + 1 : null,
        ]);
    }

    public function searchEresep(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $erep = EResep::query()
            ->tap(fn ($q) => app(ClinicalSaleClaimService::class)->availablePrescriptions($q))
            ->where('status_eresep', 'final')
            ->when($query !== '', function ($builder) use ($query) {
                $builder->where(function ($builder) use ($query) {
                    $builder->where('id_eresep', 'like', '%'.$query.'%')
                        ->orWhereHas('rme', function ($rmeQuery) use ($query) {
                            $rmeQuery->where('id_rme', 'like', '%'.$query.'%')
                                ->orWhereHas('pasien', function ($pasienQuery) use ($query) {
                                    $pasienQuery->where('no_rm', 'like', '%'.$query.'%')
                                        ->orWhere('nama_pasien', 'like', '%'.$query.'%');
                                });
                        })
                        ->orWhereHas('pasien', function ($pasienQuery) use ($query) {
                            $pasienQuery->where('no_rm', 'like', '%'.$query.'%')
                                ->orWhere('nama_pasien', 'like', '%'.$query.'%');
                        })
                        ->orWhere('id_pasien', 'like', '%'.$query.'%');
                });
            })
            ->with(['rme.pasien', 'pasien'])
            ->orderByDesc('created_at')
            ->limit($query === '' ? 20 : 15)
            ->get();

        $payload = $erep->map(function (EResep $eresep) {
            $pasien = $eresep->pasien ?? $eresep->rme?->pasien;
            $noRm = $pasien?->no_rm ?? $eresep->id_pasien ?? '-';
            $nama = $pasien?->nama_pasien ?? $eresep->id_pasien ?? '-';
            $label = trim($nama.' ('.$noRm.')');

            return [
                'id_eresep' => $eresep->id_eresep,
                'id_rme' => $eresep->id_rme,
                'id_pasien' => $eresep->id_pasien ?? $pasien?->id_pasien,
                'no_rm' => $noRm,
                'nama_pasien' => $nama,
                'label' => $label === '(-)' ? $eresep->id_eresep : $label,
            ];
        })->values();

        return response()->json($payload);
    }

    public function getEresepItems(string $id_eresep): JsonResponse
    {
        $eresep = EResep::where('id_eresep', $id_eresep)
            ->where('status_eresep', 'final')
            ->first();

        if (! $eresep) {
            return response()->json(['message' => 'e-Resep tidak ditemukan.'], 404);
        }

        $items = EResepItem::with('item')
            ->where('id_eresep', $id_eresep)
            ->get()
            ->map(function (EResepItem $item) {
                $master = $item->item;

                return [
                    'id' => $item->id,
                    'id_item' => $item->id_item,
                    'nama_item' => $item->nama_item_snapshot ?: $master?->nama_item,
                    'qty' => (int) $item->qty,
                    'satuan' => $item->satuan_snapshot ?? $master?->satuan,
                ];
            })
            ->values();

        return response()->json($items);
    }

    public function attachEresep(Request $request, string $id_transaksi, PosCartService $service): JsonResponse
    {
        $payload = $request->validate([
            'id_eresep' => ['required', 'string'],
            'selected_item_ids' => ['required', 'array', 'min:1'],
            'selected_item_ids.*' => ['integer'],
        ]);

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        try {
            if ($service->isLocked($trx)) {
                return response()->json(['message' => 'Transaksi terkunci. Tidak bisa mengubah keranjang.'], 409);
            }
            $added = $service->attachEresep($trx, $payload['id_eresep'], $payload['selected_item_ids']);
            if ($added === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Semua item e-Resep sudah ada di keranjang.',
                    'added' => 0,
                ]);
            }

            $this->refreshTotals($trx->refresh());
        } catch (\Throwable $exception) {
            return response()->json(['message' => $this->cashierMessage($exception)], 422);
        }

        return response()->json([
            'success' => true,
            'added' => $added,
        ]);
    }

    public function importMaterials(Request $request, string $id_transaksi, RmeMaterialImportService $service): JsonResponse|RedirectResponse
    {
        $this->requireKasir();
        $payload = $request->validate([
            'id_rme' => ['required', 'string', 'exists:rmes,id_rme'],
            'manual' => ['sometimes', 'array'],
            'manual.*' => ['array:item_unit_id,qty'],
            'manual.*.item_unit_id' => ['required', 'integer', 'min:1'],
            'manual.*.qty' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);
        $trx = TransaksiPenjualan::findOrFail($id_transaksi);
        try {
            $result = $service->import($trx, $payload['id_rme'], $payload['manual'] ?? []);
        } catch (\Illuminate\Database\QueryException $exception) {
            report($exception);
            $message = 'Transaksi sedang berubah atau penyimpanan gagal. Muat ulang dan coba kembali.';

            return $request->expectsJson() ? response()->json(['message' => $message], 409) : back()->withErrors(['materials' => $message]);
        } catch (RuntimeException $exception) {
            return $request->expectsJson()
                ? response()->json(['message' => $this->cashierMessage($exception)], app(PosCartService::class)->isLocked($trx->refresh()) ? 409 : 422)
                : back()->withErrors(['materials' => $this->cashierMessage($exception)]);
        }

        return $request->expectsJson() ? response()->json($result)
            : redirect()->route('kasir.pos.index', ['trx' => $id_transaksi]);
    }

    public function importRacikan(Request $request, string $id_transaksi, RacikanIngredientImportService $service): JsonResponse|RedirectResponse
    {
        $this->requireKasir();
        $payload = $request->validate([
            'id_eresep' => ['required', 'string'],
            'manual' => ['sometimes', 'array'],
            'manual.*' => ['array:item_unit_id,qty'],
            'manual.*.item_unit_id' => ['required', 'integer', 'min:1'],
            'manual.*.qty' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);
        $trx = TransaksiPenjualan::findOrFail($id_transaksi);
        $cart = app(PosCartService::class);
        if ($cart->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Tidak bisa mengimpor bahan racikan.');
        }
        try {
            $result = $service->import($trx, $payload['id_eresep'], $payload['manual'] ?? []);
        } catch (\Illuminate\Database\QueryException $exception) {
            report($exception);
            $message = 'Transaksi sedang berubah atau penyimpanan gagal. Muat ulang transaksi dan coba kembali.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : back()->withErrors(['racikan' => $message]);
        } catch (RuntimeException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $this->cashierMessage($exception)], $cart->isLocked($trx->refresh()) ? 409 : 422);
            }

            return back()->withErrors(['racikan' => $this->cashierMessage($exception)]);
        }
        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $id_transaksi]);
    }

    public function resolveRacikanPackaging(Request $request, string $id_transaksi, string $racikan, RacikanPosComponentService $service): JsonResponse|RedirectResponse
    {
        $this->requireKasir();

        return $this->racikanAction($request, $id_transaksi, fn ($trx) => $service->resolvePackaging($trx, $racikan, []));
    }

    public function removeRacikanGroup(Request $request, string $id_transaksi, string $racikan, RacikanPosComponentService $service): JsonResponse|RedirectResponse
    {
        $this->requireKasir();

        return $this->racikanAction($request, $id_transaksi, fn ($trx) => $service->removeGroup($trx, $racikan));
    }

    private function racikanAction(Request $request, string $transactionId, callable $action): JsonResponse|RedirectResponse
    {
        $trx = TransaksiPenjualan::findOrFail($transactionId);
        $cart = app(PosCartService::class);
        if ($cart->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Resolusi racikan tidak dapat diubah.');
        }
        try {
            $action($trx);
        } catch (\Illuminate\Database\QueryException $exception) {
            report($exception);
            $message = 'Transaksi sedang berubah atau penyimpanan gagal. Muat ulang transaksi dan coba kembali.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : back()->withErrors(['racikan' => $message]);
        } catch (RuntimeException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $this->cashierMessage($exception)], $cart->isLocked($trx->refresh()) ? 409 : 422);
            }

            return back()->withErrors(['racikan' => $this->cashierMessage($exception)]);
        }

        return $request->expectsJson()
            ? response()->json(['success' => true, 'resolved' => $trx->refresh()->racikan_pos_resolved_at !== null])
            : redirect()->route('kasir.pos.index', ['trx' => $transactionId]);
    }

    private function refreshTotals(TransaksiPenjualan $trx): void
    {
        DB::transaction(function () use ($trx) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi);
            app(PosCartService::class)->assertEditable($trx);
            $totals = app(PaymentService::class)->calculateTotals($trx);

            $trx->subtotal = $totals['subtotal'];
            $trx->total = $totals['total'];
            $trx->save();
        });
    }

    private function isSettled(TransaksiPenjualan $trx, array $settledStatuses): bool
    {
        if ($trx->status_pembayaran === 'paid') {
            return true;
        }

        $latestPayment = Pembayaran::where('id_transaksi', $trx->id_transaksi)
            ->latest('created_at')
            ->first();

        return $latestPayment
            && in_array($latestPayment->status_pembayaran, $settledStatuses, true);
    }

    private function generateId(string $prefix): string
    {
        if ($prefix !== 'TRX') {
            return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
        }

        return DB::transaction(function () use ($prefix) {
            $max = DB::table('transaksi_penjualans')
                ->where('no_transaksi', 'like', 'TRX-%')
                ->selectRaw('MAX(CAST(SUBSTRING(no_transaksi, 5) AS UNSIGNED)) as max_no')
                ->lockForUpdate()
                ->value('max_no');

            $next = ((int) $max) + 1;

            for ($i = 0; $i < 5; $i++) {
                $candidate = $prefix.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
                $exists = TransaksiPenjualan::where('id_transaksi', $candidate)
                    ->orWhere('no_transaksi', $candidate)
                    ->exists();
                if (! $exists) {
                    return $candidate;
                }
                $next++;
            }

            throw new RuntimeException('Gagal membuat nomor transaksi unik.');
        });
    }

    private function formatDisplayRef(TransaksiPenjualan $trx): string
    {
        $invoiceNo = $trx->invoiceNumber();
        if ($invoiceNo) {
            return $this->formatShortCode('INV', $invoiceNo);
        }

        $trxNo = $trx->no_transaksi ?: $trx->id_transaksi;
        if ($trxNo) {
            return $this->formatShortCode('TRX', $trxNo);
        }

        return 'TRX-000000';
    }

    private function formatShortCode(string $prefix, string $value): string
    {
        $digits = preg_replace('/\\D+/', '', $value);
        if ($digits !== '') {
            $tail = substr($digits, -6);

            return $prefix.'-'.str_pad($tail, 6, '0', STR_PAD_LEFT);
        }

        return $prefix.'-000000';
    }

    public function addEresepItem(Request $request, string $id_transaksi, PosCartService $service): JsonResponse
    {
        $payload = $request->validate([
            'id_item' => ['required', 'string', 'exists:items,id_item'],
            'qty' => ['nullable', 'integer', 'min:1'],
        ]);

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return response()->json(['message' => 'Transaksi tidak ditemukan.'], 404);
        }

        if (! $trx->id_pasien || ! $trx->id_dokter) {
            return response()->json(['message' => 'Pilih pasien dan dokter terlebih dahulu.'], 422);
        }

        if ($service->isLocked($trx)) {
            return response()->json(['message' => 'Transaksi terkunci. Tidak bisa mengubah keranjang.'], 409);
        }

        try {
            $detail = $service->addEresepItem($trx, $payload['id_item'], (int) ($payload['qty'] ?? 1));
            $this->refreshTotals($trx->refresh());
        } catch (\Throwable $exception) {
            return response()->json(['message' => $this->cashierMessage($exception)], 422);
        }

        return response()->json([
            'success' => true,
            'detail_id' => $detail->id_detail ?? null,
        ]);
    }

    public function removeEresepItem(string $id_transaksi, int $id_detail, PosCartService $service): RedirectResponse
    {
        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        if ($service->isLocked($trx)) {
            abort(409, 'Transaksi terkunci. Tidak bisa mengubah keranjang.');
        }

        try {
            DB::transaction(function () use ($trx, $id_detail, $service) {
                $service->removeEresepDetail($trx, $id_detail);
                $this->refreshTotals($trx->refresh());
            });
        } catch (RuntimeException $exception) {
            abort(409, $this->cashierMessage($exception));
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    private function syncRmeCart(TransaksiPenjualan $trx, Rme $rme): array
    {
        $cart = app(PosCartService::class);
        $cart->assertEditable($trx);
        app(TransactionIdentityService::class)->inherit($trx, $rme, $rme->eResep()->first());
        app(\App\Services\Kasir\ClinicalVisitStockPreflight::class)->check($trx, $rme);
        $trx->save();
        $jasaItem = $this->resolveJasaItem();
        $rme->loadMissing('layanan.item');
        $missingItems = [];
        $excludedServiceIds = $trx->billingExclusions()
            ->where('source_type', PosBillingExclusion::RME_SERVICE)
            ->pluck('source_id')->map(fn ($id) => (int) $id);

        $hasConsultationService = $rme->layanan->contains(fn ($layanan) => $layanan->id_item === $jasaItem->id_item);
        $existingJasa = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
            ->where('id_item', $jasaItem->id_item)
            ->whereNull('rme_layanan_id')
            ->where('source', 'manual')
            ->first();

        if (! $hasConsultationService && ! $existingJasa) {
            $unitInfo = $cart->defaultUnitInfo($jasaItem);
            DetailTransaksi::create([
                'id_transaksi' => $trx->id_transaksi,
                'id_item' => $jasaItem->id_item,
                'nama_item_snapshot' => $jasaItem->nama_item,
                'satuan_snapshot' => $unitInfo['unit'],
                'qty' => 1,
                'harga_satuan' => (int) $jasaItem->harga_default,
                'subtotal' => (int) $jasaItem->harga_default,
                'kode_akun_pendapatan' => $jasaItem->kode_akun_pendapatan,
                'source' => 'manual',
            ]);
        }

        $serviceIds = [];
        foreach ($rme->layanan as $layanan) {
            $qty = (int) ($layanan->qty ?? 1);
            $tarif = (int) ($layanan->tarif ?? 0);
            if ($qty < 1 || $tarif < 1) {
                continue;
            }

            if (! $layanan->id_item) {
                if (strtoupper(trim((string) $layanan->nama_layanan)) === strtoupper((string) $jasaItem->nama_item)) {
                    continue;
                }
                $missingItems[] = 'Layanan '.$layanan->nama_layanan.' belum terhubung ke master jasa.';

                continue;
            }

            $item = $layanan->item ?: Item::whereKey($layanan->id_item)->first();
            if ($item?->id_item === RacikanPosComponentService::FEE_ITEM_ID) {
                throw new RuntimeException('Jasa Racik dikelola melalui resolusi racikan, bukan layanan RME.');
            }
            if (! $item) {
                $missingItems[] = 'Layanan '.$layanan->nama_layanan.' tidak dapat ditemukan pada master jasa.';

                continue;
            }

            $unitInfo = $cart->defaultUnitInfo($item);

            $serviceIds[] = $layanan->id;
            if ($excludedServiceIds->contains((int) $layanan->id)) {
                continue;
            }
            $detail = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                ->where('rme_layanan_id', $layanan->id)
                ->lockForUpdate()
                ->first();
            $payload = [
                'id_transaksi' => $trx->id_transaksi,
                'id_item' => $layanan->id_item,
                'rme_layanan_id' => $layanan->id,
                'nama_item_snapshot' => $layanan->nama_layanan,
                // Existing billing snapshots, including null/blank legacy values, remain frozen.
                'satuan_snapshot' => $detail ? $detail->satuan_snapshot : $unitInfo['unit'],
                'qty' => $qty,
                'harga_satuan' => $tarif,
                'subtotal' => $qty * $tarif,
                'kode_akun_pendapatan' => app(\App\Services\LaboratoryRevenueService::class)->accountForNewDetail(
                    $item,
                    app(\App\Services\MedicalTreatmentRevenueService::class)
                        ->accountForNewDetail($item, $layanan->kode_akun_pendapatan_snapshot),
                ),
                'source' => 'manual',
            ];

            if ($detail) {
                $detail->fill($payload)->save();
            } else {
                DetailTransaksi::create($payload);
            }
        }

        $staleGenerated = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
            ->whereNotNull('rme_layanan_id');
        if ($serviceIds !== []) {
            $staleGenerated->whereNotIn('rme_layanan_id', $serviceIds);
        }
        $staleGenerated->delete();

        $eResep = EResep::where('id_rme', $rme->id_rme)
            ->orderByDesc('id_eresep')
            ->first();

        if ($eResep && $eResep->status_eresep === 'final') {
            $this->importPrescriptionOnce($trx, $eResep);
            app(RacikanIngredientImportService::class)->reconcile($trx->fresh());
            if ($eResep->racikans()->exists() && $trx->fresh()->racikan_pos_resolved_at === null) {
                throw new RuntimeException('Tagihan racikan belum lengkap. Periksa bahan dan kemasan sebelum mencoba kembali.');
            }
        }

        if ($rme->layanan()->whereHas('materials')->exists()) {
            $materialResult = app(RmeMaterialImportService::class)->import($trx, $rme->id_rme);
            if (! $materialResult['resolved']) {
                throw new RuntimeException('Satuan material belum dapat ditentukan. Periksa pemetaan satuan sebelum mencoba kembali.');
            }
        }

        $this->refreshTotals($trx->refresh());

        return $missingItems;
    }

    private function importPrescriptionOnce(TransaksiPenjualan $trx, EResep $eResep): void
    {
        DB::transaction(function () use ($trx, $eResep) {
            $trx = app(\App\Services\ClinicalSaleClaimService::class)->lockTransaction($trx->id_transaksi);

            app(TransactionIdentityService::class)->inherit($trx, prescription: $eResep);

            $eResep = EResep::whereKey($eResep->id_eresep)
                ->where('status_eresep', 'final')
                ->lockForUpdate()
                ->firstOrFail();

            $eResepItems = EResepItem::with('item')
                ->where('id_eresep', $eResep->id_eresep)
                ->lockForUpdate()
                ->get();
            $excludedItemIds = $trx->billingExclusions()
                ->where('source_type', PosBillingExclusion::PRESCRIPTION_ITEM)
                ->pluck('source_id')->map(fn ($id) => (int) $id);
            $cartService = app(PosCartService::class);

            foreach ($eResepItems as $eItem) {
                $hasLegacyEquivalent = $eResepItems->where('id_item', $eItem->id_item)->count() === 1
                    && $trx->detailTransaksis()->where('source', 'eresep')
                        ->whereNull('eresep_item_id')->where('id_item', $eItem->id_item)->exists();
                if ($excludedItemIds->contains((int) $eItem->id)
                    || $trx->detailTransaksis()->where('eresep_item_id', $eItem->id)->exists()
                    || $hasLegacyEquivalent) {
                    continue;
                }
                $item = $eItem->item;
                if (! $item) {
                    throw new \RuntimeException("Item resep {$eItem->id_item} tidak ditemukan.");
                }

                $unitInfo = app(\App\Services\Kasir\PrescriptionBillingQuantityService::class)->resolve($trx, $eItem);
                $qty = $unitInfo['qty'];
                if (! $cartService->isServiceItem($item)) {
                    $available = (int) ($item->stok ?? 0);
                    $currentDetails = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                        ->where('id_item', $item->id_item)
                        ->get();
                    $currentQty = $currentDetails->sum(function ($detail) use ($item, $cartService) {
                        return $cartService->stockBaseQty($detail, $item);
                    });
                    $baseQty = $cartService->toBaseQty($qty, $unitInfo['factor_to_base']);
                    if ($currentQty + $baseQty > $available) {
                        throw new \RuntimeException("Stok tidak cukup untuk {$item->nama_item}.");
                    }
                }

                DetailTransaksi::create([
                    'id_transaksi' => $trx->id_transaksi,
                    'id_item' => $item->id_item,
                    'eresep_item_id' => $eItem->id,
                    'nama_item_snapshot' => $eItem->nama_item_snapshot ?: $item->nama_item,
                    'satuan_snapshot' => $unitInfo['unit'],
                    'qty' => $qty,
                    'harga_satuan' => $unitInfo['unit_price'],
                    'subtotal' => $qty * (int) $unitInfo['unit_price'],
                    'kode_akun_pendapatan' => $unitInfo['account'],
                    'stock_factor_snapshot' => $unitInfo['frozen'] ? $unitInfo['factor_to_base'] : null,
                    'source' => 'eresep',
                ]);
            }

            $trx->id_eresep = $eResep->id_eresep;
            $trx->save();
        });
    }

    private function resolveJasaItem(): Item
    {
        $item = Item::where('id_item', 'JSA001')
            ->where('tipe_item', 'jasa')
            ->where('is_active', true)
            ->first();

        if (! $item) {
            $item = Item::where('tipe_item', 'jasa')
                ->where('id_item', '!=', RacikanPosComponentService::FEE_ITEM_ID)
                ->where('is_active', true)
                ->orderBy('id_item')
                ->first();
        }

        if (! $item) {
            throw new \RuntimeException('Item jasa tidak ditemukan. Pastikan ada jasa aktif.');
        }

        return $item;
    }

    private function requireKasir(): Kasir
    {
        $user = auth()->user();
        if (! $user) {
            abort(403, 'Kasir tidak ditemukan.');
        }

        $kasir = Kasir::where('user_id', $user->id)->first();
        if ($kasir) {
            return $kasir;
        }

        if ($user->role === 'kasir' && app()->environment('local')) {
            $idKasir = 'KSRU'.str_pad((string) $user->id, 16, '0', STR_PAD_LEFT);

            $kasir = Kasir::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'id_kasir' => $idKasir,
                    'shift_jaga' => 1,
                ]
            );

            return $kasir;
        }

        abort(403, 'Kasir record tidak ditemukan untuk user_id='.$user->id.'. Buat data kasirs terlebih dahulu.');
    }

    /** Keep domain validation visible; storage/programming failures belong in the server log. */
    private function cashierMessage(\Throwable $exception): string
    {
        return CashierError::message($exception);
    }
}
