<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Approval;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Menilai kasbon pada penjualan. Server TIDAK menolak kasbon di atas batas atau untuk pelanggan menunggak (barangnya sudah keluar
 * dari toko; sama seperti stok negatif): ia menandainya untuk ditinjau Owner, kecuali ada persetujuan PIN Owner/Manager yang sah.
 * Batas dinilai terhadap saldo server saat penjualan TIBA; menunggak dinilai pada tanggal penjualan.
 */
class CreditPolicy
{
    public const OVER_LIMIT = 'credit_over_limit';

    public const OVERDUE = 'customer_overdue';

    /** Tanggal jatuh tempo kasbon yang terjadi pada `$soldAt`. */
    public static function dueDate(Customer $customer, CarbonInterface $soldAt): string
    {
        $days = $customer->due_days ?? (int) (Setting::current()['credit_default_due_days'] ?? 7);

        return $soldAt->copy()->timezone(config('app.timezone'))->startOfDay()->addDays($days)->toDateString();
    }

    /** Pelanggan sedang menunggak pada tanggal tersebut (dipakai juga daftar pelanggan dengan "sekarang"). */
    public static function isOverdue(Customer $customer, CarbonInterface $asOf): bool
    {
        return Ledger::overdue($customer->id, $asOf) > 0;
    }

    /**
     * @return array{flags: list<string>, approval: ?Approval} `approval` hanya terisi bila persetujuan sah dipakai untuk melewati masalah
     */
    public static function evaluate(Customer $customer, int $kasbon, CarbonInterface $soldAt, ?string $token, Device $device): array
    {
        $problems = [];
        if ((int) $customer->balance + $kasbon > (int) $customer->credit_limit) {
            $problems[] = self::OVER_LIMIT;
        }
        if (self::isOverdue($customer, $soldAt)) {
            $problems[] = self::OVERDUE;
        }
        if ($problems === []) {
            return ['flags' => [], 'approval' => null];
        }

        $approval = $token ? self::validApproval($token, $customer, $kasbon, $soldAt, $device) : null;

        return $approval ? ['flags' => [], 'approval' => $approval] : ['flags' => $problems, 'approval' => null];
    }

    /** Persetujuan sah: milik perangkat ini, untuk pelanggan ini, jumlahnya cukup, belum dipakai, berlaku pada waktu KEJADIAN, dan penyetujunya masih berhak. */
    private static function validApproval(string $token, Customer $customer, int $kasbon, CarbonInterface $soldAt, Device $device): ?Approval
    {
        $a = Approval::where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
        if (! $a || $a->used_at !== null || $a->purpose !== 'credit' || $a->device_id !== $device->id) {
            return null;
        }
        if (! preg_match('/^customer:(\d+):(\d+)$/', (string) $a->subject, $m) || (int) $m[1] !== $customer->id || $kasbon > (int) $m[2]) {
            return null;
        }
        $at = Time::utc($soldAt->toIso8601String());
        if ($at->lt($a->issued_at) || $at->gt($a->issued_at->copy()->addMinutes(Approval::VALID_MINUTES))) {
            return null;
        }
        $approver = User::find($a->approver_id);
        if (! $approver || ! $approver->is_active || ! $approver->hasRole(Role::Owner, Role::Manager)) {
            return null;
        }

        return $a;
    }
}
