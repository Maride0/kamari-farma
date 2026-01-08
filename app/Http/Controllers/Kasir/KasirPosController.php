<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\Item;
use App\Models\Kasir;
use App\Models\TransaksiPenjualan;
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
        }

        $isLocked = $selected ? $selected->status_pembayaran !== 'unpaid' : false;

        return view('kasir.pos', [
            'kasir' => $kasir,
            'transactions' => $transactions,
            'selected' => $selected,
            'cartItems' => $cartItems,
            'summary' => $summary,
            'isLocked' => $isLocked,
        ]);
    }

    public function createTransaction(): RedirectResponse
    {
        $kasir = $this->requireKasir();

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

        if ($trx->status_pembayaran !== 'unpaid') {
            return back()->withErrors(['transaksi' => 'Transaksi terkunci, tidak bisa diubah.']);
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

        if ($trx->status_pembayaran !== 'unpaid') {
            return back()->withErrors(['transaksi' => 'Transaksi terkunci, tidak bisa diubah.']);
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

        if ($trx->status_pembayaran !== 'unpaid') {
            return back()->withErrors(['transaksi' => 'Transaksi terkunci, tidak bisa diubah.']);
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
