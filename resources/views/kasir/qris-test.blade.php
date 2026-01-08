<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            QRIS Test (Kasir)
        </h2>
    </x-slot>

    <div class="py-6">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 space-y-4">
                @if (! config('midtrans.client_key'))
                    <div class="rounded bg-red-50 text-red-800 px-4 py-2">
                        MIDTRANS_CLIENT_KEY is not set
                    </div>
                @endif
                @if (session('status'))
                    <div class="rounded bg-green-50 text-green-800 px-4 py-2">
                        {{ session('status') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="rounded bg-red-50 text-red-800 px-4 py-2">
                        <ul class="list-disc pl-4">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ url('/kasir/qris-test') }}" class="space-y-3">
                    @csrf
                    <div>
                        <label for="id_transaksi" class="block text-sm font-medium text-gray-700">
                            ID Transaksi
                        </label>
                        <input
                            id="id_transaksi"
                            name="id_transaksi"
                            type="text"
                            value="{{ old('id_transaksi', 'TRX001') }}"
                            class="mt-1 block w-full rounded border-gray-300 shadow-sm"
                        />
                    </div>
                    <button
                        type="submit"
                        class="inline-flex items-center rounded bg-indigo-600 px-4 py-2 text-white shadow hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                    >
                        Create QRIS Request
                    </button>
                </form>

                @if (session('order_id') || session('snap_token'))
                    <div class="border-t pt-4 space-y-2">
                        @if (session('id_pembayaran'))
                            <div class="text-sm">
                                <span class="font-semibold">ID Pembayaran:</span>
                                <span>{{ session('id_pembayaran') }}</span>
                            </div>
                        @endif
                        @if (session('order_id'))
                            <div class="text-sm">
                                <span class="font-semibold">Order ID:</span>
                                <span>{{ session('order_id') }}</span>
                            </div>
                        @endif
                        @if (session('snap_token'))
                            <div class="text-sm break-all">
                                <span class="font-semibold">Snap Token:</span>
                                <span>{{ session('snap_token') }}</span>
                            </div>
                        @endif
                    </div>
                @endif

                @if (session('snap_token'))
                    <div class="pt-2">
                        <button
                            id="pay-with-snap"
                            type="button"
                            class="inline-flex items-center rounded bg-blue-600 px-4 py-2 text-white shadow hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2"
                        >
                            Pay With Snap
                        </button>
                    </div>
                    <script
                        src="https://app.sandbox.midtrans.com/snap/snap.js"
                        data-client-key="{{ config('midtrans.client_key') }}"
                    ></script>
                    <script>
                        document
                            .getElementById('pay-with-snap')
                            ?.addEventListener('click', function () {
                                window.snap.pay('{{ session('snap_token') }}');
                            });
                    </script>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
