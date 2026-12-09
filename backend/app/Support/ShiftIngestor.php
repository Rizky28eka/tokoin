<?php

namespace App\Support;

use App\Models\CashMovement;
use App\Models\Device;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * Operasi shift dari perangkat. Waktu kejadian dari perangkat menentukan jendela shift,
 * jadi operasi yang tiba terlambat tetap sah selama kejadiannya terjadi di dalam shift.
 * Operasi yang bergantung pada shift yang belum tiba dijawab `retry`, bukan `rejected`.
 */
class ShiftIngestor
{
    /** @return array{status: string, errors?: list<string>} */
    public function open(string $id, array $p, User $user, Device $device): array
    {
        if (Shift::where('client_id', $id)->exists()) {
            return ['status' => 'duplicate'];
        }

        $v = Validator::make($p, [
            'opened_at' => ['required', 'date'],
            'opening_float' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'cashier_id' => ['required', 'integer'],
            'device_code' => ['required', 'string'],
        ]);
        if ($v->fails()) {
            return $this->reject($v->errors()->all());
        }
        if ((int) $p['cashier_id'] !== $user->id) {
            return $this->reject(['Kasir pada shift tidak sama dengan pengguna yang masuk.']);
        }
        if ($p['device_code'] !== $device->code) {
            return $this->reject(['Shift ini bukan milik perangkat ini.']);
        }

        $other = Shift::where('user_id', $user->id)->whereNull('closed_at')->first();
        if ($other) {
            return $this->reject(['Kasir ini sudah punya shift yang terbuka.']);
        }

        try {
            Shift::create([
                'client_id' => $id, 'user_id' => $user->id, 'device_id' => $device->id,
                'opened_at' => Time::utc($p['opened_at']), 'opening_float' => $p['opening_float'],
            ]);
        } catch (UniqueConstraintViolationException) {
            return ['status' => 'duplicate'];
        }

        return ['status' => 'acknowledged'];
    }

    /** @return array{status: string, errors?: list<string>} */
    public function movement(string $id, array $p, User $user, Device $device): array
    {
        if (CashMovement::where('client_id', $id)->exists()) {
            return ['status' => 'duplicate'];
        }

        $v = Validator::make($p, [
            'shift_id' => ['required', 'string', 'max:64'],
            'type' => ['required', 'in:in,out'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'reason' => ['required', 'string', 'max:200'],
            'created_at' => ['required', 'date'],
            'cashier_id' => ['required', 'integer'],
        ]);
        if ($v->fails()) {
            return $this->reject($v->errors()->all());
        }
        if (trim($p['reason']) === '') {
            return $this->reject(['Alasan wajib diisi.']);
        }

        $shift = Shift::where('client_id', $p['shift_id'])->first();
        if (! $shift) {
            return $this->retry();
        }
        if ($errors = $this->ownership($shift, $p['cashier_id'], $user, $device, $p['created_at'])) {
            return $this->reject($errors);
        }

        try {
            CashMovement::create([
                'client_id' => $id, 'shift_id' => $shift->id, 'user_id' => $user->id,
                'type' => $p['type'], 'amount' => $p['amount'], 'reason' => trim($p['reason']), 'created_at' => Time::utc($p['created_at']),
            ]);
        } catch (UniqueConstraintViolationException) {
            return ['status' => 'duplicate'];
        }

        return ['status' => 'acknowledged'];
    }

    /** @return array{status: string, errors?: list<string>} */
    public function close(string $id, array $p, User $user, Device $device): array
    {
        if (Shift::where('close_client_id', $id)->exists()) {
            return ['status' => 'duplicate'];
        }

        $v = Validator::make($p, [
            'shift_id' => ['required', 'string', 'max:64'],
            'closed_at' => ['required', 'date'],
            'counted_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'sales_count' => ['required', 'integer', 'min:0'],
            'movements_count' => ['required', 'integer', 'min:0'],
            'returns_count' => ['required', 'integer', 'min:0'],
            'voids_count' => ['required', 'integer', 'min:0'],
            'cashier_id' => ['required', 'integer'],
        ]);
        if ($v->fails()) {
            return $this->reject($v->errors()->all());
        }

        $shift = Shift::where('client_id', $p['shift_id'])->first();
        if (! $shift) {
            return $this->retry();
        }
        if ($shift->isClosed()) {
            return $this->reject(['Shift ini sudah ditutup dan terkunci.']);
        }
        if ($errors = $this->ownership($shift, $p['cashier_id'], $user, $device, $p['closed_at'])) {
            return $this->reject($errors);
        }

        // Kejadian yang sudah tiba tetapi bertanggal setelah penutupan: tidak mungkin di perangkat yang sehat.
        $closedAt = Time::utc($p['closed_at']);
        $late = $shift->sales()->where('sold_at', '>', $closedAt)->exists()
            || $shift->movements()->where('created_at', '>', $closedAt)->exists();

        $shift->forceFill([
            'close_client_id' => $id,
            'closed_at' => $closedAt,
            'counted_cash' => $p['counted_cash'],
            'claimed_sales' => $p['sales_count'],
            'claimed_movements' => $p['movements_count'],
            'claimed_returns' => $p['returns_count'],
            'claimed_voids' => $p['voids_count'],
            'flags' => $late ? ['activity_after_close'] : null,
        ])->save();

        return ['status' => 'acknowledged'];
    }

    /** @return list<string> */
    public function ownership(Shift $shift, mixed $cashierId, User $user, Device $device, string $at): array
    {
        $errors = [];
        if ((int) $cashierId !== $user->id || $shift->user_id !== $user->id) {
            $errors[] = 'Shift ini bukan milik kasir yang masuk.';
        }
        if ($shift->device_id !== $device->id) {
            $errors[] = 'Shift ini bukan milik perangkat ini.';
        }
        $time = Carbon::parse($at);
        if ($time->lt($shift->opened_at)) {
            $errors[] = 'Kejadian bertanggal sebelum shift dibuka.';
        }
        if ($shift->isClosed() && $time->gt($shift->closed_at)) {
            $errors[] = 'Shift sudah ditutup pada waktu kejadian ini.';
        }

        return $errors;
    }

    /** @param list<string> $errors */
    private function reject(array $errors): array
    {
        return ['status' => 'rejected', 'errors' => $errors];
    }

    private function retry(): array
    {
        return ['status' => 'retry', 'errors' => ['Shift belum diterima server; akan dicoba lagi.']];
    }
}
