<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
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

    private const ACCOUNTS = [self::RECEIVABLE, self::SALES, self::CASH, self::WRITE_OFF, self::OPENING];

    /**
     * @param  list<array{account: string, customer_id?: int|null, debit?: int, credit?: int}>  $lines
     * @return bool true bila transaksi baru ditulis, false bila (jenis, rujukan) sudah pernah diposting
     *
     * @throws InvalidArgumentException transaksi tidak seimbang atau bentuknya salah (tidak ada yang ditulis)
     */
    public static function post(string $type, string $ref, array $lines, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        self::validate($lines);

        return DB::transaction(function () use ($type, $ref, $lines, $at, $userId, $note) {
            try {
                $tx = DB::transaction(fn () => LedgerTransaction::create([
                    'type' => $type, 'ref' => $ref, 'occurred_at' => $at, 'user_id' => $userId, 'note' => $note,
                ])); // savepoint: pelanggaran unik tidak boleh membatalkan transaksi pemanggil
            } catch (UniqueConstraintViolationException) {
                return false;
            }

            foreach ($lines as $l) {
                $debit = (int) ($l['debit'] ?? 0);
                $credit = (int) ($l['credit'] ?? 0);
                LedgerEntry::create([
                    'ledger_transaction_id' => $tx->id, 'account' => $l['account'], 'customer_id' => $l['customer_id'] ?? null,
                    'debit' => $debit, 'credit' => $credit,
                ]);
                if ($l['account'] === self::RECEIVABLE) {
                    Customer::whereKey($l['customer_id'])->update(['balance' => DB::raw('balance + ('.($debit - $credit).')')]);
                }
            }

            return true;
        });
    }

    /** Penjualan kasbon: pelanggan berutang. */
    public static function charge(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('charge', $ref, $customerId, $amount, self::SALES, true, $at, $userId, $note);
    }

    /** Pembayaran dari pelanggan: utang berkurang (bila melebihi utang, saldo menjadi negatif = toko berutang). */
    public static function payment(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('payment', $ref, $customerId, $amount, self::CASH, false, $at, $userId, $note);
    }

    /** Penghapusan piutang: utang berkurang tanpa uang masuk. */
    public static function writeOff(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('write_off', $ref, $customerId, $amount, self::WRITE_OFF, false, $at, $userId, $note);
    }

    /** Saldo awal dari catatan lama; satu kali per pelanggan lewat rujukan `open:{id}` yang dipakai pemanggil. */
    public static function opening(int $customerId, int $amount, string $ref, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('opening_balance', $ref, $customerId, $amount, self::OPENING, true, $at, $userId, $note);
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

    private static function pair(string $type, string $ref, int $customerId, int $amount, string $counter, bool $debitReceivable, CarbonInterface $at, ?int $userId, ?string $note): bool
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Jumlah harus bilangan bulat positif.');
        }
        $receivable = ['account' => self::RECEIVABLE, 'customer_id' => $customerId] + ($debitReceivable ? ['debit' => $amount] : ['credit' => $amount]);
        $other = ['account' => $counter] + ($debitReceivable ? ['credit' => $amount] : ['debit' => $amount]);

        return self::post($type, $ref, [$receivable, $other], $at, $userId, $note);
    }

    /** @param list<array<string, mixed>> $lines */
    private static function validate(array $lines): void
    {
        if (count($lines) < 2) {
            throw new InvalidArgumentException('Transaksi butuh minimal dua entri.');
        }
        $debit = $credit = 0;
        $customers = [];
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
            if (($l['account'] === self::RECEIVABLE) !== $hasCustomer) {
                throw new InvalidArgumentException('Hanya akun piutang yang memakai pelanggan, dan akun piutang wajib punya pelanggan.');
            }
            if ($hasCustomer) {
                $customers[] = (int) $l['customer_id'];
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
    }
}
