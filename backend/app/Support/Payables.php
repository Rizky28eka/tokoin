<?php

namespace App\Support;

use App\Models\LedgerEntry;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Utang ke pemasok di buku besar yang sama dengan piutang pelanggan (App\Support\Ledger), tetapi arahnya terbalik: utang adalah
 * KREDIT akun `payable` pemasok; saldo positif = toko berutang. Faktur penerimaan menimbulkan utang; pembayaran (tunai dari laci shift
 * atau transfer) dialokasikan ke faktur tertua; retur ke pemasok mengurangi faktur ASALNYA. Alokasi dihitung dari buku besar,
 * tidak disimpan, supaya hanya ada satu sumber kebenaran.
 */
class Payables
{
    /** Faktur diterima: toko berutang sebesar total faktur, jatuh tempo pada `$dueDate`. */
    public static function invoice(int $supplierId, int $amount, string $ref, CarbonInterface $at, string $dueDate, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('purchase_invoice', $ref, $supplierId, $amount, Ledger::PURCHASES, true, $at, $userId, $note, $dueDate);
    }

    /** Pembayaran ke pemasok: `cash` keluar dari laci shift pembayar, `transfer` tidak. Bila melebihi utang, saldo menjadi negatif (bayar di muka). */
    public static function payment(int $supplierId, int $amount, string $ref, CarbonInterface $at, string $method, ?int $shiftId, ?int $userId = null, ?string $note = null): bool
    {
        if (! in_array($method, ['cash', 'transfer'], true)) {
            throw new InvalidArgumentException('Metode pembayaran harus cash atau transfer.');
        }
        if ($method === 'cash' && $shiftId === null) {
            throw new InvalidArgumentException('Pembayaran tunai harus keluar dari sebuah shift.');
        }

        return self::pair('supplier_payment', $ref, $supplierId, $amount, $method === 'cash' ? Ledger::CASH : Ledger::BANK, false, $at, $userId, $note, null, $shiftId, $method);
    }

    /** Retur ke pemasok atas satu faktur: utang faktur itu berkurang. `$key` membedakan retur dalam faktur yang sama. */
    public static function purchaseReturn(int $supplierId, int $invoiceId, int $amount, string $key, CarbonInterface $at, ?int $userId = null, ?string $note = null): bool
    {
        return self::pair('purchase_return', "pret:{$invoiceId}:{$key}", $supplierId, $amount, Ledger::PURCHASE_RETURNS, false, $at, $userId, $note);
    }

    /** Saldo menurut jumlah entri (sumber kebenaran): kredit - debit akun utang. */
    public static function balance(int $supplierId): int
    {
        $r = LedgerEntry::where('account', Ledger::PAYABLE)->where('supplier_id', $supplierId)->selectRaw('COALESCE(SUM(credit), 0) AS c, COALESCE(SUM(debit), 0) AS d')->first();

        return (int) $r->c - (int) $r->d;
    }

    /**
     * Faktur yang masih terbuka dan sisanya. Retur mengurangi fakturnya sendiri (kelebihan bila faktur sudah lunas menjadi kredit
     * pemasok); pembayaran dan kelebihan itu dialokasikan ke faktur tertua lebih dulu (menurut jatuh tempo, lalu urutan).
     *
     * @return list<array{ref: string, invoice_id: ?int, invoice_no: ?string, due_date: string, open: int}>
     */
    public static function openInvoices(int $supplierId): array
    {
        $rows = LedgerEntry::query()
            ->join('ledger_transactions as t', 't.id', '=', 'ledger_entries.ledger_transaction_id')
            ->where('ledger_entries.account', Ledger::PAYABLE)->where('ledger_entries.supplier_id', $supplierId)
            ->orderBy('ledger_entries.id')
            ->get(['t.id as tx', 't.type', 't.ref', 't.occurred_at', 't.due_date', 'ledger_entries.debit', 'ledger_entries.credit']);

        $invoices = [];
        $returns = [];
        $pool = 0;
        foreach ($rows as $r) {
            if ($r->type === 'purchase_invoice') {
                $due = $r->due_date ? substr((string) $r->getRawOriginal('due_date'), 0, 10) : Carbon::parse($r->occurred_at)->toDateString();
                $invoices[$r->ref] = ['tx' => (int) $r->tx, 'ref' => $r->ref, 'due_date' => $due, 'open' => (int) $r->credit];
            } elseif ($r->type === 'purchase_return') {
                $parts = explode(':', (string) $r->ref); // pret:{invoiceId}:{key}
                $returns['purchase:'.($parts[1] ?? '')] = ($returns['purchase:'.($parts[1] ?? '')] ?? 0) + (int) $r->debit;
            } else {
                $pool += (int) $r->debit; // pembayaran
            }
        }
        foreach ($returns as $ref => $amount) {
            if (! isset($invoices[$ref])) {
                $pool += $amount;

                continue;
            }
            $take = min($amount, $invoices[$ref]['open']);
            $invoices[$ref]['open'] -= $take;
            $pool += $amount - $take; // retur melebihi sisa faktur itu: menjadi kredit pemasok untuk faktur lain
        }

        $list = array_values($invoices);
        usort($list, fn ($a, $b) => [$a['due_date'], $a['tx']] <=> [$b['due_date'], $b['tx']]);
        foreach ($list as &$inv) {
            $pay = min($pool, $inv['open']);
            $inv['open'] -= $pay;
            $pool -= $pay;
        }
        unset($inv);

        $ids = array_filter(array_map(fn ($i) => ctype_digit(substr($i['ref'], 9)) ? (int) substr($i['ref'], 9) : null, $list));
        $numbers = $ids ? PurchaseInvoice::whereIn('id', $ids)->pluck('invoice_no', 'id') : collect();

        return array_values(array_map(function ($i) use ($numbers) {
            $id = ctype_digit(substr($i['ref'], 9)) ? (int) substr($i['ref'], 9) : null;

            return ['ref' => $i['ref'], 'invoice_id' => $id, 'invoice_no' => $id ? ($numbers[$id] ?? null) : null, 'due_date' => $i['due_date'], 'open' => $i['open']];
        }, array_filter($list, fn ($i) => $i['open'] > 0)));
    }

    /**
     * Umur utang ke pemasok pada tanggal `$asOf`, bucket sama dengan piutang (Receivables::bucket) dan dihitung dari jatuh tempo.
     *
     * @return array<string, mixed>
     */
    public static function report(CarbonImmutable $asOf): array
    {
        $day = $asOf->startOfDay();
        $totals = ['current' => 0, 'd1_7' => 0, 'd8_30' => 0, 'd31_plus' => 0];
        $rows = [];

        foreach (Supplier::where('balance', '>', 0)->get() as $s) {
            $buckets = ['current' => 0, 'd1_7' => 0, 'd8_30' => 0, 'd31_plus' => 0];
            $overdue = 0;
            $maxDays = 0;
            $next = null;
            foreach (self::openInvoices($s->id) as $inv) {
                $days = (int) CarbonImmutable::parse($inv['due_date'])->startOfDay()->diffInDays($day, false);
                $buckets[Receivables::bucket($days)] += $inv['open'];
                $overdue += $days > 0 ? $inv['open'] : 0;
                $maxDays = max($maxDays, $days);
                $next = $next === null || $inv['due_date'] < $next ? $inv['due_date'] : $next;
            }
            foreach ($buckets as $k => $v) {
                $totals[$k] += $v;
            }
            $rows[] = [
                'supplier_id' => $s->id, 'name' => $s->name, 'phone' => $s->phone, 'balance' => (int) $s->balance, 'buckets' => $buckets,
                'overdue' => $overdue, 'days_overdue' => max(0, $maxDays), 'oldest_due' => $next,
            ];
        }

        usort($rows, fn ($a, $b) => [$b['overdue'], $b['balance'], $a['name']] <=> [$a['overdue'], $a['balance'], $b['name']]);

        return [
            'as_of' => $day->toDateString(),
            'totals' => [
                'buckets' => $totals, 'payable' => array_sum($totals), 'overdue' => $totals['d1_7'] + $totals['d8_30'] + $totals['d31_plus'],
                'suppliers' => count($rows), 'prepaid' => (int) -Supplier::where('balance', '<', 0)->sum('balance'),
            ],
            'suppliers' => $rows,
        ];
    }

    /**
     * Rekening koran pemasok menurut waktu KEJADIAN, saldo berjalan (positif = toko berutang); `explained` bila hasil akhirnya sama dengan saldo tersimpan.
     *
     * @return array{rows: list<array<string, mixed>>, balance: int, explained: bool}
     */
    public static function statement(int $supplierId): array
    {
        $entries = LedgerEntry::query()
            ->join('ledger_transactions as t', 't.id', '=', 'ledger_entries.ledger_transaction_id')
            ->where('ledger_entries.account', Ledger::PAYABLE)->where('ledger_entries.supplier_id', $supplierId)
            ->orderBy('t.occurred_at')->orderBy('ledger_entries.id')
            ->get(['t.type', 't.ref', 't.occurred_at', 't.note', 't.user_id', 'ledger_entries.debit', 'ledger_entries.credit']);

        $running = 0;
        $rows = [];
        foreach ($entries as $e) {
            $running += (int) $e->credit - (int) $e->debit;
            $rows[] = [
                'type' => $e->type, 'ref' => $e->ref, 'occurred_at' => $e->occurred_at, 'note' => $e->note, 'user_id' => $e->user_id,
                'debit' => (int) $e->debit, 'credit' => (int) $e->credit, 'balance' => $running,
            ];
        }

        return ['rows' => $rows, 'balance' => $running, 'explained' => $running === (int) Supplier::whereKey($supplierId)->value('balance')];
    }

    private static function pair(string $type, string $ref, int $supplierId, int $amount, string $counter, bool $creditPayable, CarbonInterface $at, ?int $userId, ?string $note, ?string $dueDate = null, ?int $shiftId = null, ?string $method = null): bool
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Jumlah harus bilangan bulat positif.');
        }
        $payable = ['account' => Ledger::PAYABLE, 'supplier_id' => $supplierId] + ($creditPayable ? ['credit' => $amount] : ['debit' => $amount]);
        $other = ['account' => $counter] + ($creditPayable ? ['debit' => $amount] : ['credit' => $amount]);

        return Ledger::post($type, $ref, [$payable, $other], $at, $userId, $note, $dueDate, $shiftId, $method);
    }
}
