<?php

namespace App\Console\Commands;

use App\Support\Ledger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tokoin:ledger-check')]
#[Description('Periksa buku besar piutang: tiap transaksi seimbang dan tiap saldo pelanggan dan pemasok sama dengan jumlah entrinya. Gagal (kode 1) bila ada yang menyimpang.')]
class LedgerCheck extends Command
{
    public function handle(): int
    {
        $bad = false;

        foreach (Ledger::unbalanced() as $id => $s) {
            $this->error("Transaksi {$id} tidak seimbang: debit {$s['debit']}, kredit {$s['credit']}");
            $bad = true;
        }
        foreach (Ledger::drift() as $id => $d) {
            $this->error("Pelanggan {$id}: tersimpan {$d['stored']}, menurut entri {$d['ledger']}");
            $bad = true;
        }
        foreach (Ledger::supplierDrift() as $id => $d) {
            $this->error("Pemasok {$id}: tersimpan {$d['stored']}, menurut entri {$d['ledger']}");
            $bad = true;
        }
        if ($bad) {
            return self::FAILURE;
        }

        $this->info('Buku besar konsisten: semua transaksi seimbang dan semua saldo sama dengan jumlah entri.');

        return self::SUCCESS;
    }
}
