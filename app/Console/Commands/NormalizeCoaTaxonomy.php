<?php

namespace App\Console\Commands;

use App\Models\Coa;
use App\Models\CoaHeader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class NormalizeCoaTaxonomy extends Command
{
    protected $signature = 'coa:normalize-taxonomy {--apply : Terapkan rencana yang sudah diperiksa} {--expect= : Fingerprint dari pratinjau}';

    protected $aliases = ['coa:backfill-headers'];

    protected $description = 'Pratinjau/normalisasi metadata header COA kanonis, khusus lingkungan local';

    private const LEGACY = [
        '11' => ['code' => '1', 'name' => 'Aset'],
        '21' => ['code' => '2', 'name' => 'Liabilitas'],
        '31' => ['code' => '3', 'name' => 'Ekuitas'],
        '41' => ['code' => '4', 'name' => 'Pendapatan'],
        '51' => ['code' => '5', 'name' => 'Beban'],
    ];

    private const ACCOUNT_NAMES = [
        '111' => 'Kas / Bank', '112' => 'Bank', '113' => 'Dana QRIS dalam Settlement',
        '212' => 'Utang Jasa Dokter', '213' => 'PPN Keluaran',
        '411' => 'Penjualan Obat', '412' => 'Pendapatan Jasa Konsultasi',
        '413' => 'Pendapatan Jasa Laboratorium', '414' => 'Potongan Penjualan',
        '415' => 'Pendapatan Jasa Racik', '416' => 'Penjualan Bahan Kemasan',
        '417' => 'Penjualan Bahan/Alat Medis', '418' => 'Pendapatan Tindakan Medis',
        '511' => 'Beban Komisi Dokter', '521' => 'Beban MDR QRIS',
    ];

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Normalisasi ini hanya tersedia pada lingkungan local.');

            return self::FAILURE;
        }

        try {
            $plan = $this->plan();
            $fingerprint = $this->fingerprint($plan);
            $this->table(['Header ID', 'Kode lama', 'Kode baru', 'Header baru', 'Saldo normal'], array_map(
                fn ($header) => [$header['source']['id'] ?? 'baru', $header['source']['code'] ?? '—', $header['code'], $header['name'], $header['normal_balance']],
                $plan['headers']
            ));
            $this->table(['Akun', 'Nama akun (tetap)', 'Jenis', 'Header ID lama', 'Header tujuan', 'Saldo normal (tetap)'], array_map(
                fn ($account) => [$account['code'], $account['source']['nama_akun'], $account['source']['tipe'],
                    $account['source']['header_id'] ?? '—', $account['header_code'].' — '.$account['header_name'], $account['balance']],
                $plan['accounts']
            ));
            $this->line('Fingerprint: '.$fingerprint);
            if (! $this->option('apply')) {
                $this->info('Pratinjau saja. Tidak ada data yang diubah.');

                return self::SUCCESS;
            }
            if (! hash_equals($fingerprint, (string) $this->option('expect'))) {
                throw new RuntimeException('Fingerprint tidak cocok. Periksa pratinjau terbaru sebelum menerapkan.');
            }

            DB::transaction(function () use ($fingerprint) {
                $lockedPlan = $this->plan(true);
                if (! hash_equals($fingerprint, $this->fingerprint($lockedPlan))) {
                    throw new RuntimeException('Master berubah setelah pratinjau. Tidak ada perubahan yang diterapkan.');
                }
                $headerIds = [];
                foreach ($lockedPlan['headers'] as $header) {
                    if ($header['source']) {
                        $id = $header['source']['id'];
                        if ($header['source']['code'] !== $header['code'] || $header['source']['name'] !== $header['name']) {
                            DB::table('coa_headers')->where('id', $id)->update(['code' => $header['code'], 'name' => $header['name']]);
                        }
                    } else {
                        $id = DB::table('coa_headers')->insertGetId([
                            'code' => $header['code'], 'name' => $header['name'], 'normal_balance' => $header['normal_balance'],
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                    $headerIds[$header['code']] = $id;
                }
                foreach ($lockedPlan['accounts'] as $account) {
                    $headerId = $headerIds[$account['header_code']];
                    if ($account['source']['header_id'] !== $headerId || $account['source']['header_akun'] !== $account['header_name']) {
                        // Deliberately bypass timestamps/events: only relationship metadata may change.
                        DB::table('coas')->where('kode_akun', $account['code'])->update([
                            'header_id' => $headerId, 'header_akun' => $account['header_name'],
                        ]);
                    }
                    if (Coa::with('header')->findOrFail($account['code'])->normalBalance() !== $account['balance']) {
                        throw new RuntimeException('Saldo normal berubah; seluruh normalisasi dibatalkan.');
                    }
                }
            });
            $this->info('Normalisasi metadata header selesai. Tidak ada jurnal atau transaksi yang diubah.');

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function plan(bool $lock = false): array
    {
        $headers = CoaHeader::orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $accounts = Coa::with('header')->orderBy('kode_akun')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        $allowedCodes = array_merge(array_keys(CoaHeader::DEFINITIONS), array_column(self::LEGACY, 'code'));
        if ($headers->contains(fn ($header) => ! in_array($header->code, array_map('strval', $allowedCodes), true))) {
            throw new RuntimeException('Header tidak dikenal ditemukan. Periksa klasifikasi secara manual.');
        }
        if ($accounts->count() !== count(self::ACCOUNT_NAMES)) {
            throw new RuntimeException('Daftar akun berbeda dari master kanonis. Periksa klasifikasi secara manual.');
        }

        $plan = ['headers' => [], 'accounts' => []];
        foreach (CoaHeader::DEFINITIONS as $code => $definition) {
            $legacy = self::LEGACY[$code] ?? null;
            $current = $headers->firstWhere('code', (string) $code);
            $old = $legacy ? $headers->firstWhere('code', $legacy['code']) : null;
            if ($current && $old) {
                throw new RuntimeException('Header lama dan baru bertabrakan. Periksa master secara manual.');
            }
            $source = $current ?? $old;
            if ($source && ($source->normal_balance !== $definition['normal_balance']
                || $source->name !== ($current ? $definition['name'] : $legacy['name']))) {
                throw new RuntimeException('Nama atau saldo normal header berbeda dari rencana yang aman.');
            }
            $plan['headers'][] = ['code' => (string) $code, 'name' => $definition['name'],
                'normal_balance' => $definition['normal_balance'], 'source' => $source?->getAttributes()];
        }
        foreach ($accounts as $account) {
            $code = $account->kode_akun;
            $headerCode = CoaHeader::CANONICAL_HEADERS[$code] ?? null;
            $definition = CoaHeader::DEFINITIONS[$headerCode] ?? null;
            if (! $definition || $account->nama_akun !== (self::ACCOUNT_NAMES[$code] ?? null) || $account->tipe !== $definition['type']) {
                throw new RuntimeException('Identitas akun '.$code.' berbeda dari master kanonis. Tidak ada perubahan yang diterapkan.');
            }
            $expectedBalance = $account->normal_balance_override ?: $definition['normal_balance'];
            if ($account->normalBalance() !== $expectedBalance) {
                throw new RuntimeException('Klasifikasi baru akan mengubah saldo normal akun '.$code.'.');
            }
            $plan['accounts'][] = ['code' => $code, 'header_code' => $headerCode, 'header_name' => $definition['name'],
                'balance' => $account->normalBalance(), 'source' => $account->getAttributes()];
        }

        return $plan;
    }

    private function fingerprint(array $plan): string
    {
        return hash('sha256', serialize($plan));
    }
}
