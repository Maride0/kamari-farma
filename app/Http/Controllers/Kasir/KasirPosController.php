<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\EResep;
use App\Models\EResepItem;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\Pembayaran;
use App\Models\Rme;
use App\Models\TransaksiPenjualan;
use App\Services\Kasir\PosCartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class KasirPosController extends Controller
{
    public function index(Request $request): View
    {
        $kasir = $this->requireKasir();

        $rmeVisits = Rme::with(['pasien', 'dokter'])
            ->where('status_rme', 'final')
            ->whereDoesntHave('transaksiPenjualans', function ($query) {
                $query->where('status_pembayaran', 'paid');
            })
            ->orderByDesc('tgl_kunjungan')
            ->limit(50)
            ->get();

        $transactions = TransaksiPenjualan::with(['kasir.user'])
            ->withCount('detailTransaksis')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $selectedId = $request->get('trx') ?: $kasir->active_transaksi_id;
        $selected = null;
        $cartItems = collect();
        $summary = [
            'subtotal' => 0,
            'diskon' => 0,
            'total' => 0,
        ];
        $qrisPayment = null;
        $paymentDisabled = true;
        $settledStatuses = ['settlement', 'paid', 'capture', 'paid_by_customer', 'settled_to_bank'];

        if ($selectedId) {
            $selected = TransaksiPenjualan::with(['detailTransaksis.item', 'kasir.user'])
                ->whereKey($selectedId)
                ->first();
        }

        if ($selected) {
            $cartItems = $selected->detailTransaksis;
            $subtotal = $cartItems->sum('subtotal');
            $diskon = (int) ($selected->diskon ?? 0);
            $summary = [
                'subtotal' => (int) $subtotal,
                'diskon' => $diskon,
                'total' => (int) max($subtotal - $diskon, 0),
            ];

            $latestQris = Pembayaran::where('id_transaksi', $selected->id_transaksi)
                ->where('metode_pembayaran', 'qris')
                ->whereIn('status_pembayaran', $settledStatuses)
                ->latest('created_at')
                ->first();

            if (! $latestQris) {
                $latestQris = Pembayaran::where('id_transaksi', $selected->id_transaksi)
                    ->where('metode_pembayaran', 'qris')
                    ->latest('created_at')
                    ->first();
            }

            if ($latestQris) {
                $qrisPayment = [
                    'id_pembayaran' => $latestQris->id_pembayaran,
                    'order_id' => $latestQris->order_id,
                    'snap_token' => $latestQris->snap_token,
                    'status_pembayaran' => $latestQris->status_pembayaran,
                    'created_at' => optional($latestQris->created_at)->format('d-m-Y H:i'),
                ];
            }

            $paymentDisabled = $selected->status_pembayaran !== 'unpaid'
                || ($qrisPayment && in_array($qrisPayment['status_pembayaran'], $settledStatuses, true));
        }

        $cartService = app(PosCartService::class);
        $isLocked = $selected ? $cartService->isLocked($selected) : false;
        $lockMessage = null;

        if ($selected && $isLocked) {
            $lockMessage = $selected->status_pembayaran !== 'unpaid'
                ? 'Transaksi terkunci ('.strtoupper((string) $selected->status_pembayaran).'). Tidak bisa diedit.'
                : 'Pembayaran sudah dibuat. Batalkan/reset pembayaran dulu untuk mengubah keranjang.';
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
            'paymentDisabled' => $paymentDisabled,
        ]);
    }

    public function createTransaction(Request $request): RedirectResponse
    {
        $kasir = $this->requireKasir();

        $payload = $request->validate([
            'id_rme' => ['nullable', 'string', 'exists:rmes,id_rme'],
        ]);

        if (! ($payload['id_rme'] ?? null)) {
            $trx = new TransaksiPenjualan([
                'id_transaksi' => $this->generateId('TRX'),
                'no_transaksi' => $this->generateId('TRX'),
                'id_kasir' => $kasir->id_kasir,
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

        try {
            $trx = DB::transaction(function () use ($kasir, $rme) {
                $trx = TransaksiPenjualan::where('id_rme', $rme->id_rme)->first();
                if (! $trx) {
                    $trx = new TransaksiPenjualan([
                        'id_transaksi' => $this->generateId('TRX'),
                        'no_transaksi' => $this->generateId('TRX'),
                        'id_kasir' => $kasir->id_kasir,
                        'id_pasien' => $rme->id_pasien,
                        'id_dokter' => $rme->id_dokter,
                        'id_rme' => $rme->id_rme,
                        'tgl_transaksi' => now()->toDateString(),
                        'subtotal' => 0,
                        'diskon' => 0,
                        'total' => 0,
                        'status_pembayaran' => 'unpaid',
                    ]);
                    $trx->save();
                }

                if ($trx->status_pembayaran !== 'unpaid') {
                    throw new \RuntimeException('Transaksi sudah lunas, tidak bisa dipilih.');
                }

                $kasir->active_transaksi_id = $trx->id_transaksi;
                $kasir->save();

                $this->syncRmeCart($trx, $rme);

                return $trx;
            });
        } catch (\Throwable $exception) {
            return back()->withErrors(['transaksi' => $exception->getMessage()]);
        }

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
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

    public function addItem(Request $request, string $id_transaksi): RedirectResponse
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
            return back()->withErrors([
                'transaksi' => 'Pembayaran sudah dibuat. Batalkan/reset pembayaran dulu untuk mengubah keranjang.',
            ]);
        }

        DB::transaction(function () use ($trx, $payload) {
            $item = Item::whereKey($payload['id_item'])->firstOrFail();

            $detail = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                ->where('id_item', $item->id_item)
                ->first();

            if (! $detail) {
                $detail = new DetailTransaksi([
                    'id_transaksi' => $trx->id_transaksi,
                    'id_item' => $item->id_item,
                    'nama_item_snapshot' => $item->nama_item,
                    'satuan_snapshot' => $item->satuan,
                    'qty' => 1,
                    'harga_satuan' => (int) $item->harga_default,
                    'subtotal' => (int) $item->harga_default,
                    'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                    'source' => 'pos',
                ]);
                $detail->save();
            } else {
                $detail->qty += 1;
                $detail->subtotal = $detail->qty * (int) $detail->harga_satuan;
                $detail->save();
            }

            $this->refreshTotals($trx->refresh());
        });

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function updateQty(Request $request, string $id_transaksi, int $id_detail): RedirectResponse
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
            return back()->withErrors([
                'transaksi' => 'Pembayaran sudah dibuat. Batalkan/reset pembayaran dulu untuk mengubah keranjang.',
            ]);
        }

        DB::transaction(function () use ($trx, $id_detail, $payload) {
            $detail = DetailTransaksi::whereKey($id_detail)
                ->where('id_transaksi', $trx->id_transaksi)
                ->first();

            if ($detail) {
                $detail->qty = $payload['qty'];
                $detail->subtotal = $detail->qty * (int) $detail->harga_satuan;
                $detail->save();
            }

            $this->refreshTotals($trx->refresh());
        });

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function removeItem(string $id_transaksi, int $id_detail): RedirectResponse
    {
        $kasir = $this->requireKasir();

        $trx = TransaksiPenjualan::whereKey($id_transaksi)->first();
        if (! $trx) {
            return back()->withErrors(['transaksi' => 'Transaksi tidak ditemukan.']);
        }

        $cartService = app(PosCartService::class);
        if ($cartService->isLocked($trx)) {
            return back()->withErrors([
                'transaksi' => 'Pembayaran sudah dibuat. Batalkan/reset pembayaran dulu untuk mengubah keranjang.',
            ]);
        }

        DB::transaction(function () use ($trx, $id_detail) {
            DetailTransaksi::whereKey($id_detail)
                ->where('id_transaksi', $trx->id_transaksi)
                ->delete();

            $this->refreshTotals($trx->refresh());
        });

        return redirect()->route('kasir.pos.index', ['trx' => $trx->id_transaksi]);
    }

    public function searchItems(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        if ($query === '') {
            return response()->json([]);
        }

        $items = Item::query()
            ->where('nama_item', 'like', '%'.$query.'%')
            ->orderBy('nama_item')
            ->limit(15)
            ->get(['id_item', 'nama_item', 'harga_default', 'satuan', 'is_active']);

        return response()->json($items);
    }

    public function searchEresep(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        if ($query === '') {
            return response()->json([]);
        }

        $erep = EResep::query()
            ->where('status_eresep', 'final')
            ->where(function ($builder) use ($query) {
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
            })
            ->with(['rme.pasien', 'pasien'])
            ->orderByDesc('created_at')
            ->limit(15)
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
                    'satuan' => $master?->satuan,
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
            $service->assertEditable($trx);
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
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'added' => $added,
        ]);
    }

    private function refreshTotals(TransaksiPenjualan $trx): void
    {
        $subtotal = (int) $trx->detailTransaksis()->sum('subtotal');
        $diskon = (int) ($trx->diskon ?? 0);
        $total = max($subtotal - $diskon, 0);

        $trx->subtotal = $subtotal;
        $trx->total = $total;
        $trx->save();
    }

    private function generateId(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').Str::upper(Str::random(6));
    }

    private function syncRmeCart(TransaksiPenjualan $trx, Rme $rme): void
    {
        $jasaItem = $this->resolveJasaItem();

        $existingJasa = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
            ->where('id_item', $jasaItem->id_item)
            ->first();

        if (! $existingJasa) {
            DetailTransaksi::create([
                'id_transaksi' => $trx->id_transaksi,
                'id_item' => $jasaItem->id_item,
                'nama_item_snapshot' => $jasaItem->nama_item,
                'satuan_snapshot' => $jasaItem->satuan,
                'qty' => 1,
                'harga_satuan' => (int) $jasaItem->harga_default,
                'subtotal' => (int) $jasaItem->harga_default,
                'kode_akun_pendapatan' => $jasaItem->kode_akun_pendapatan,
                'source' => 'rme',
            ]);
        }

        $eResep = EResep::where('id_rme', $rme->id_rme)
            ->orderByDesc('id_eresep')
            ->first();

        if ($eResep) {
            if ($trx->id_eresep !== $eResep->id_eresep) {
                $trx->id_eresep = $eResep->id_eresep;
                $trx->save();
            }

            $eResepItems = EResepItem::where('id_eresep', $eResep->id_eresep)->get();
            foreach ($eResepItems as $eItem) {
                $item = Item::whereKey($eItem->id_item)->first();
                if (! $item) {
                    throw new \RuntimeException("Item resep {$eItem->id_item} tidak ditemukan.");
                }

                $detail = DetailTransaksi::where('id_transaksi', $trx->id_transaksi)
                    ->where('eresep_item_id', $eItem->id)
                    ->first();

                $namaSnapshot = $eItem->nama_item_snapshot ?: $item->nama_item;
                $qty = (int) ($eItem->qty ?? 1);

                if (! $detail) {
                    DetailTransaksi::create([
                        'id_transaksi' => $trx->id_transaksi,
                        'id_item' => $item->id_item,
                        'eresep_item_id' => $eItem->id,
                        'nama_item_snapshot' => $namaSnapshot,
                        'satuan_snapshot' => $item->satuan,
                        'qty' => $qty,
                        'harga_satuan' => (int) $item->harga_default,
                        'subtotal' => $qty * (int) $item->harga_default,
                        'kode_akun_pendapatan' => $item->kode_akun_pendapatan,
                        'source' => 'eresep',
                    ]);
                } else {
                    $detail->id_item = $item->id_item;
                    $detail->nama_item_snapshot = $namaSnapshot;
                    $detail->satuan_snapshot = $item->satuan;
                    $detail->qty = $qty;
                    $detail->harga_satuan = (int) $item->harga_default;
                    $detail->subtotal = $qty * (int) $item->harga_default;
                    $detail->kode_akun_pendapatan = $item->kode_akun_pendapatan;
                    $detail->save();
                }
            }
        }

        $this->refreshTotals($trx->refresh());
    }

    private function resolveJasaItem(): Item
    {
        $item = Item::where('id_item', 'JSA001')
            ->where('tipe_item', 'jasa')
            ->where('is_active', true)
            ->first();

        if (! $item) {
            $item = Item::where('tipe_item', 'jasa')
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
}
