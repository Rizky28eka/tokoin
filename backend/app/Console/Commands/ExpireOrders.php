<?php

namespace App\Console\Commands;

use App\Support\Orders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tokoin:expire-orders')]
#[Description('Tandai pesanan yang lewat batas waktu sebagai kedaluwarsa (stok yang ditahan otomatis lepas). Aman dijalankan berulang; dijadwalkan tiap 15 menit.')]
class ExpireOrders extends Command
{
    public function handle(): int
    {
        $n = Orders::expireDue();
        $this->info("Pesanan kedaluwarsa: {$n}");

        return self::SUCCESS;
    }
}
