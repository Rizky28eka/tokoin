<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Supplier;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Buku besar berpasangan untuk piutang pelanggan (kasbon). SATU-SATUNYA jalan mengubah `customers.balance`.
 * Tiap transaksi punya entri yang jumlah debitnya sama dengan jumlah kreditnya; saldo pelanggan adalah jumlah (debit - kredit)
 * akun piutangnya (positif = pelanggan berutang). Transaksi yang (jenis, rujukan)-nya sudah ada tidak ditulis lagi,
 * sehingga operasi sinkron yang diulang tidak menggandakan utang atau pembayaran.
 */
class Ledger
{
    public const RECEIVABLE = 'receivable'; // piutang pelanggan (satu-satunya akun yang membawa customer_id)

    public const SALES = 'sales';           // lawan piutang saat penjualan kasbon

    public const CASH = 'cash';             // lawan piutang saat pembayaran diterima

    public const WRITE_OFF = 'write_off';   // lawan piutang saat dihapuskan

    public const OPENING = 'opening';       // lawan piutang untuk saldo awal dari catatan lama

    public const QRIS = 'qris';             // lawan piutang saat pembayaran diterima lewat QRIS (tidak masuk laci)

    public const PAYABLE = 'payable';       // utang ke pemasok (membawa supplier_id)

    public const PURCHASES = 'purchases';   // lawan utang saat barang diterima dengan faktur

    public const PURCHASE_RETURNS = 'purchase_returns'; // lawan utang saat barang diretur ke pemasok

    public const BANK = 'bank';             // lawan utang saat dibayar lewat transfer (tidak keluar dari laci)

    private const ACCOUNTS = [
        self::RECEIVABLE, self::SALES, self::CASH, self::WRITE_OFF, self::OPENING, self::QRIS,
        self::PAYABLE, self::PURCHASES, self::PURCHASE_RETURNS, self::BANK,
    ];

    /**
     * @param  list<array{account: string, customer_id?: int|null, debit?: int, credit?: int}>  $lines
     * @return bool true bila transaksi baru ditulis, false bila (jenis, rujukan) sudah pernah diposting
     *
     * @throws InvalidArgumentException transaksi tidak seimbang atau bentuknya salah (tidak ada yang ditulis)
     */
    public static function post(string $type, string $ref, array $lines, CarbonInterface $at, ?int $userId = null, ?string $note = null, ?string $dueDate = null, ?int $shiftId = null, ?string $method = null): bool
    {
        self::validate($lines);

        return DB::transaction(function () use ($type, $ref, $lines, $at, $userId, $note, $dueDate, $shiftId, $method) {
            try {
                $tx = DB::transaction(fn () => LedgerTransaction::create([
                    'type' => $type, 'ref' => $ref, 'occurred_at' => $at, 'due_date' => $dueDate, 'user_id' => $userId, 'shift_id' => $shiftId, 'method' => $method, 'note' => $note,
                ])); // savepoint: pelanggaran unik tidak boleh membatalkan transaksi pemanggil
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            foreach ($lines as $l) {
                $debit = (int) ($l['debit'] ?? 0);
                $credit = (int) ($l['credit'] ?? 0);
                LedgerEntry::create([
                    'ledger_transaction_id' => $tx->id, 'account' => $l['account'], 'customer_id' => $l['customer_id'] ?? null,
                    'supplier_id' => $l['supplier_id'] ?? null, 'debit' => $debit, 'credit' => $credit,
                ]);
                if ($l['account'] === self::PAYABLE) {
                    Supplier::whereKey($l['supplier_id'])->update(['balance' => DB::raw('balance + ('.($credit - $debit).')')]);
                }
                if ($l['account'] === self::RECEIVABLE) {
                    // updated_at ikut naik agar perangkat yang menarik pelanggan sejak kursor melihat saldo barunya
                    Customer::whereKey($l['customer_id'])->update(['balance' => DB::raw('balance + ('.($debit - $credit).')'), 'updated_at' => now()]);
                }
            }

            return true;
        });
    }

    /** Penjualan kasbon: pelanggan berutang. */
    public static function charge(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null, ?string $dueDate = null): bool
    {
        return self::pair('charge', $ref, $customerId, $amount, self::SALES, true, $at, $userId, $note, $dueDate);
    }

    /** Pembatalan penjualan kasbon (void): membalik `charge` yang rujukannya sama. Dikenali agar utang yang batal tidak ikut dihitung menunggak. */
    public static function reverseCharge(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('charge_void', $ref, $customerId, $amount, self::SALES, false, $at, $userId, $note);
    }

    /** Retur barang yang dibayar kasbon: utang berkurang tanpa uang keluar. */
    public static function returnCredit(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('return_credit', $ref, $customerId, $amount, self::SALES, false, $at, $userId, $note);
    }

    /** Pembayaran dari pelanggan: utang berkurang (bila melebihi utang, saldo menjadi negatif = toko berutang). */
    public static function payment(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('payment', $ref, $customerId, $amount, self::CASH, false, $at, $userId, $note);
    }

    /**
     * Pembayaran utang dari pelanggan lewat tunai (masuk laci shift penerima) atau QRIS. Bila melebihi utang, saldo menjadi negatif
     * (kredit toko); pemanggil yang memutuskan apakah itu boleh.
     */
    public static function receivePayment(int $customerId, int $amount, string $ref, CarbonInterface $at, string $method, ?int $shiftId, ?int $userId = null, ?string $note = null): bool
    {
        if (! in_array($method, ['cash', 'qris'], true)) {
            throw new InvalidArgumentException('Metode pembayaran harus cash atau qris.');
        }
        if ($method === 'cash' && $shiftId === null) {
            throw new InvalidArgumentException('Pembayaran tunai harus masuk ke sebuah shift.');
        }

        return self::pair('payment', $ref, $customerId, $amount, $method === 'cash' ? self::CASH : self::QRIS, false, $at, $userId, $note, null, $shiftId, $method);
    }

    /**
     * Mengembalikan kredit toko ke pelanggan secara tunai (uang keluar dari laci shift). Hanya sebesar kredit yang ada:
     * saldo pelanggan tidak boleh berbalik menjadi utang karena pengembalian.
     */
    public static function refundCredit(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $shiftId = null, ?int $userId = null, ?string $note = null): bool
    {
        return DB::transaction(function () use ($customerId, $amount, $ref, $at, $shiftId, $userId, $note) {
            $credit = max(0, -(int) Customer::whereKey($customerId)->lockForUpdate()->value('balance'));
            if (LedgerTransaction::where('type', 'credit_refund')->where('ref', $ref)->exists()) {
                return false;
            }
            if ($amount > $credit) {
                throw new InvalidArgumentException("Kredit toko hanya Rp {$credit}; tidak bisa dikembalikan Rp {$amount}.");
            }

            return self::pair('credit_refund', $ref, $customerId, $amount, self::CASH, true, $at, $userId, $note, null, $shiftId, 'cash');
        });
    }

    /** Penghapusan piutang: utang berkurang tanpa uang masuk. */
    public static function writeOff(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('write_off', $ref, $customerId, $amount, self::WRITE_OFF, false, $at, $userId, $note);
    }

    /** Saldo awal dari catatan lama; satu kali per pelanggan lewat rujukan `open:{id}` yang dipakai pemanggil. */
    public static function opening(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null, ?string $dueDate = null): bool
    {
        return self::pair('opening_balance', $ref, $customerId, $amount, self::OPENING, true, $at, $userId, $note, $dueDate);
    }

    /**
     * Utang yang masih terbuka, per transaksi penyebabnya, setelah SEMUA kredit (pembayaran, penghapusan, retur) dialokasikan ke utang
     * tertua lebih dulu (menurut jatuh tempo, lalu urutan). Utang yang dibatalkan (void) tidak dihitung dan kreditnya tidak ikut dialokasikan.
     * Dihitung dari buku besar, TIDAK disimpan: satu sumber kebenaran, sehingga utang bertanggal lebih awal yang tiba terlambat tidak membuat
     * alokasi tersimpan menyimpang. Kredit toko (pembayaran berlebih, retur) ikut menjadi kredit yang dialokasikan ke utang berikutnya.
     *
     * @return list<array{ref: string, type: string, due_date: string, open: int}>
     */
    public static function openItems(int $customerId): array
    {
        $rows = LedgerEntry::query()
            ->join('ledger_transactions as t', 't.id', '=', 'ledger_entries.ledger_transaction_id')
            ->where('ledger_entries.account', self::RECEIVABLE)->where('ledger_entries.customer_id', $customerId)
            ->orderBy('ledger_entries.id')
            ->get(['t.id as tx', 't.type', 't.ref', 't.occurred_at', 't.due_date', 'ledger_entries.debit', 'ledger_entries.credit']);

        $voided = $rows->where('type', 'charge_void')->pluck('ref')->flip();
        $debts = [];
        $credits = 0;
        foreach ($rows as $r) {
            if ($r->type === 'charge_void') {
                continue; // membatalkan utangnya sendiri; tidak mengurangi utang lain
            }
            if ($r->type === 'credit_refund') {
                $credits -= (int) $r->debit; // kredit toko yang dikembalikan tunai bukan utang baru: ia mengurangi kredit yang tersedia

                continue;
            }
            if ((int) $r->debit > 0) {
                if ($r->type === 'charge' && $voided->has($r->ref)) {
                    continue;
                }
                $due = $r->due_date ? substr((string) $r->getRawOriginal('due_date'), 0, 10) : Carbon::parse($r->occurred_at)->toDateString();
                $debts[] = ['tx' => (int) $r->tx, 'ref' => $r->ref, 'type' => $r->type, 'due_date' => $due, 'open' => (int) $r->debit];
            }
            $credits += (int) $r->credit;
        }
        usort($debts, fn ($a, $b) => [$a['due_date'], $a['tx']] <=> [$b['due_date'], $b['tx']]);

        foreach ($debts as &$d) {
            $pay = min($credits, $d['open']);
            $d['open'] -= $pay;
            $credits -= $pay;
        }
        unset($d);

        return array_values(array_map(fn ($d) => ['ref' => $d['ref'], 'type' => $d['type'], 'due_date' => $d['due_date'], 'open' => $d['open']], array_filter($debts, fn ($d) => $d['open'] > 0)));
    }

    /** Jatuh tempo utang terbuka yang paling awal (null bila tidak ada utang). Perangkat memakainya untuk menilai tunggakan dengan jamnya sendiri. */
    public static function oldestDue(int $customerId): ?string
    {
        $due = array_column(self::openItems($customerId), 'due_date');

        return $due === [] ? null : min($due);
    }

    /** Jumlah utang terbuka yang sudah lewat jatuh tempo pada tanggal `$asOf` (jatuh tempo hari itu sendiri belum menunggak). */
    public static function overdue(int $customerId, CarbonInterface $asOf): int
    {
        $day = $asOf->copy()->timezone(config('app.timezone'))->toDateString();

        return (int) array_sum(array_map(fn ($i) => $i['due_date'] < $day ? $i['open'] : 0, self::openItems($customerId)));
    }

    /** Saldo menurut jumlah entri (sumber kebenaran). */
    public static function balance(int $customerId): int
    {
        $r = LedgerEntry::where('account', self::RECEIVABLE)->where('customer_id', $customerId)->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')->first();

        return (int) $r->d - (int) $r->c;
    }

    /**
     * Rekening koran pelanggan: baris menurut waktu KEJADIAN, dengan saldo berjalan; `explained` bila hasil akhirnya sama dengan saldo tersimpan.
     *
     * @return array{rows: list<array<string, mixed>>, balance: int, explained: bool}
     */
    public static function statement(int $customerId): array
    {
        $entries = LedgerEntry::query()
            ->join('ledger_transactions as t', 't.id', '=', 'ledger_entries.ledger_transaction_id')
            ->where('ledger_entries.account', self::RECEIVABLE)->where('ledger_entries.customer_id', $customerId)
            ->orderBy('t.occurred_at')->orderBy('ledger_entries.id')
            ->get(['t.type', 't.ref', 't.occurred_at', 't.note', 't.user_id', 'ledger_entries.debit', 'ledger_entries.credit']);

        $running = 0;
        $rows = [];
        foreach ($entries as $e) {
            $running += (int) $e->debit - (int) $e->credit;
            $rows[] = [
                'type' => $e->type, 'ref' => $e->ref, 'occurred_at' => $e->occurred_at, 'note' => $e->note, 'user_id' => $e->user_id,
                'debit' => (int) $e->debit, 'credit' => (int) $e->credit, 'balance' => $running,
            ];
        }

        return ['rows' => $rows, 'balance' => $running, 'explained' => $running === (int) Customer::whereKey($customerId)->value('balance')];
    }

    /** Pelanggan yang saldo tersimpannya menyimpang dari jumlah entri. @return array<int, array{stored: int, ledger: int}> */
    public static function drift(): array
    {
        $ledger = LedgerEntry::where('account', self::RECEIVABLE)->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(debit) - SUM(credit) AS b')->pluck('b', 'customer_id');
        $out = [];
        foreach (Customer::query()->get(['id', 'balance']) as $c) {
            $l = (int) ($ledger[$c->id] ?? 0);
            if ($l !== (int) $c->balance) {
                $out[$c->id] = ['stored' => (int) $c->balance, 'ledger' => $l];
            }
        }

        return $out;
    }

    /** Pemasok yang saldo tersimpannya menyimpang dari jumlah entri utangnya. @return array<int, array{stored: int, ledger: int}> */
    public static function supplierDrift(): array
    {
        $ledger = LedgerEntry::where('account', self::PAYABLE)->groupBy('supplier_id')
            ->selectRaw('supplier_id, SUM(credit) - SUM(debit) AS b')->pluck('b', 'supplier_id');
        $out = [];
        foreach (Supplier::query()->get(['id', 'balance']) as $s) {
            $l = (int) ($ledger[$s->id] ?? 0);
            if ($l !== (int) $s->balance) {
                $out[$s->id] = ['stored' => (int) $s->balance, 'ledger' => $l];
            }
        }

        return $out;
    }

    /** Transaksi yang debit dan kreditnya tidak sama (tidak boleh ada). @return array<int, array{debit: int, credit: int}> */
    public static function unbalanced(): array
    {
        return LedgerEntry::query()->groupBy('ledger_transaction_id')->havingRaw('SUM(debit) <> SUM(credit)')
            ->selectRaw('ledger_transaction_id AS id, SUM(debit) AS d, SUM(credit) AS c')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->id => ['debit' => (int) $r->d, 'credit' => (int) $r->c]])->all();
    }

    /** @return array{debit: int, credit: int} jumlah seluruh buku besar; selalu sama */
    public static function trialBalance(): array
    {
        $r = LedgerEntry::query()->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')->first();

        return ['debit' => (int) $r->d, 'credit' => (int) $r->c];
    }

    private static function pair(string $type, string $ref, int $customerId, int $amount, string $counter, bool $debitReceivable, CarbonInterface $at, ?int $userId, ?string $note, ?string $dueDate = null, ?int $shiftId = null, ?string $method = null): bool
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Jumlah harus bilangan bulat positif.');
        }
        $receivable = ['account' => self::RECEIVABLE, 'customer_id' => $customerId] + ($debitReceivable ? ['debit' => $amount] : ['credit' => $amount]);
        $other = ['account' => $counter] + ($debitReceivable ? ['credit' => $amount] : ['debit' => $amount]);

        return self::post($type, $ref, [$receivable, $other], $at, $userId, $note, $dueDate, $shiftId, $method);
    }

    /** @param list<array<string, mixed>> $lines */
    private static function validate(array $lines): void
    {
        if (count($lines) < 2) {
            throw new InvalidArgumentException('Transaksi butuh minimal dua entri.');
        }
        $debit = $credit = 0;
        $customers = [];
        $suppliers = [];
        foreach ($lines as $l) {
            if (! in_array($l['account'] ?? null, self::ACCOUNTS, true)) {
                throw new InvalidArgumentException('Akun tidak dikenal.');
            }
            $d = $l['debit'] ?? 0;
            $c = $l['credit'] ?? 0;
            if (! is_int($d) || ! is_int($c) || $d < 0 || $c < 0 || ($d > 0) === ($c > 0)) {
                throw new InvalidArgumentException('Tiap entri harus berisi tepat satu sisi (debit atau kredit) berupa bilangan bulat positif.');
            }
            $hasCustomer = ($l['customer_id'] ?? null) !== null;
            $hasSupplier = ($l['supplier_id'] ?? null) !== null;
            if (($l['account'] === self::RECEIVABLE) !== $hasCustomer) {
                throw new InvalidArgumentException('Hanya akun piutang yang memakai pelanggan, dan akun piutang wajib punya pelanggan.');
            }
            if (($l['account'] === self::PAYABLE) !== $hasSupplier) {
                throw new InvalidArgumentException('Hanya akun utang pemasok yang memakai pemasok, dan akun itu wajib punya pemasok.');
            }
            if ($hasCustomer) {
                $customers[] = (int) $l['customer_id'];
            }
            if ($hasSupplier) {
                $suppliers[] = (int) $l['supplier_id'];
            }
            $debit += $d;
            $credit += $c;
        }
        if ($debit !== $credit) {
            throw new InvalidArgumentException("Transaksi tidak seimbang: debit $debit, kredit $credit.");
        }
        if ($customers && Customer::whereIn('id', array_unique($customers))->count() !== count(array_unique($customers))) {
            throw new InvalidArgumentException('Pelanggan tidak dikenal.');
        }
        if ($suppliers && Supplier::whereIn('id', array_unique($suppliers))->count() !== count(array_unique($suppliers))) {
            throw new InvalidArgumentException('Pemasok tidak dikenal.');
        }
    }
}
