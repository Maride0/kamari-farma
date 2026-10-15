@extends('dokter.ui.layout')

@section('content')
    <h1 class="text-xl font-semibold text-slate-900">Resep belum dapat dicetak</h1>
    <p class="mt-4 text-sm text-slate-700">{{ $reason }}</p>
    <a class="mt-4 inline-block text-sm text-blue-700" href="{{ route('dokter.ui.eresep.show', $eresep) }}">Kembali ke e-Resep</a>
@endsection
