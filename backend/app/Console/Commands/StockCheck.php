<?php

namespace App\Console\Commands;

use App\Support\StockLedger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tokoin:stock-check')]
#[Description('Periksa bahwa stok tiap barang sama dengan jumlah mutasinya. Gagal (kode 1) bila ada yang menyimpang.')]
class StockCheck extends Command
{
    public function handle(): int
    {
        $drift = StockLedger::drift();

        if ($drift === []) {
            $this->info('Stok konsisten: semua saldo sama dengan jumlah mutasi.');

            return self::SUCCESS;
        }

        foreach ($drift as $itemId => $d) {
            $this->error("Barang {$itemId}: tersimpan {$d['stored']}, menurut mutasi {$d['ledger']}");
        }

        return self::FAILURE;
    }
}
