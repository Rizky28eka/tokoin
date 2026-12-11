<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Approval;
use App\Models\Device;
use App\Models\Order;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleVoid;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Void seluruh penjualan. Syarat: di shift penjualan itu dan sebelum shift ditutup, belum ada retur, belum pernah di-void,
 * dengan alasan dan token persetujuan PIN Owner/Manager yang sah. Struk tetap ada (status void); nomornya tidak dipakai ulang.
 */
class SaleVoidIngestor
{
    public function __construct(private ShiftIngestor $shifts) {}

    /** @return array{status: string, receipt_no?: string, errors?: list<string>} */
    public function ingest(string $id, array $p, User $user, Device $device): array
    {
        if ($existing = SaleVoid::where('client_id', $id)->first()) {
            return ['status' => 'duplicate', 'receipt_no' => Sale::find($existing->sale_id)?->receipt_no];
        }

        $v = Validator::make($p, [
            'sale_id' => ['required', 'string', 'max:64'],
            'shift_id' => ['required', 'string', 'max:64'],
            'created_at' => ['required', 'date'],
            'cashier_id' => ['required', 'integer'],
            'device_code' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:200'],
            'approval_token' => ['required', 'string', 'max:64'],
        ]);
        if ($v->fails()) {
            return $this->reject($v->errors()->all());
        }
        if (trim($p['reason']) === '') {
            return $this->reject(['Alasan void wajib diisi.']);
        }

        $shift = Shift::where('client_id', $p['shift_id'])->first();
        $sale = Sale::where('client_id', $p['sale_id'])->first();
        if (! $shift || ! $sale) {
            return ['status' => 'retry', 'errors' => ['Shift atau struk belum diterima server; akan dicoba lagi.']];
        }

        $errors = $this->shifts->ownership($shift, $p['cashier_id'], $user, $device, $p['created_at']);
        if ($p['device_code'] !== $device->code) {
            $errors[] = 'Void ini bukan milik perangkat ini.';
        }
        if ($sale->shift_id !== $shift->id) {
            $errors[] = 'Void hanya bisa dilakukan di shift penjualan itu. Setelah shift ditutup, gunakan retur.';
        }
        if ($errors) {
            return $this->reject($errors);
        }

        try {
            return DB::transaction(function () use ($id, $p, $user, $device, $shift, $sale) {
                $sale = Sale::whereKey($sale->id)->lockForUpdate()->first();
                if ($sale->status === 'void') {
                    return $this->reject(['Struk ini sudah di-void.']);
                }
                if (SaleReturn::where('sale_id', $sale->id)->exists()) {
                    return $this->reject(['Struk ini sudah punya retur; tidak bisa di-void.']);
                }

                $approval = Approval::where('token_hash', hash('sha256', $p['approval_token']))->lockForUpdate()->first();
                if ($errors = $this->approvalErrors($approval, $p, $device)) {
                    return $this->reject($errors);
                }

                $approval->forceFill(['used_at' => now()])->save();
                $void = SaleVoid::create([
                    'client_id' => $id, 'sale_id' => $sale->id, 'shift_id' => $shift->id, 'user_id' => $user->id,
                    'approver_id' => $approval->approver_id, 'device_id' => $device->id, 'reason' => trim($p['reason']),
                    'voided_at' => Time::utc($p['created_at']),
                ]);
                $sale->forceFill(['status' => 'void'])->save();
                // pesanan yang ditutup penjualan ini dibuka lagi (siap diserahkan) dan stoknya ditahan kembali selama masa tahan
                if ($sale->order_id && ($order = Order::whereKey($sale->order_id)->where('sale_id', $sale->id)->lockForUpdate()->first())) {
                    $order->forceFill(['status' => 'ready', 'sale_id' => null, 'expires_at' => now()->addHours((int) Setting::current()['order_hold_hours'])])->save();
                }

                // utang kasbon dari struk ini batal bersama strukunya
                $kasbon = (int) $sale->payments()->where('method', 'kasbon')->sum('amount');
                if ($kasbon > 0 && $sale->customer_id) {
                    Ledger::reverseCharge($sale->customer_id, $kasbon, "sale:{$sale->id}", $void->voided_at, $user->id, trim($p['reason']));
                }

                // barangnya tidak jadi keluar: kembalikan stok sebesar yang dikeluarkan penjualan
                foreach ($sale->lines()->get() as $line) {
                    StockLedger::post($line->item_id, $line->base_qty, 'sale_void', "void:{$void->id}:{$line->id}", $void->voided_at, $user->id, $device->id, trim($p['reason']));
                    BatchLedger::restore("sale_line:{$line->id}", $line->base_qty, 'sale_void', "void:{$void->id}:{$line->id}", $void->voided_at);
                }

                return [
                    'status' => 'acknowledged', 'receipt_no' => $sale->receipt_no,
                    'void' => ['approver_id' => $approval->approver_id, 'reason' => trim($p['reason']), 'total' => $sale->total],
                ];
            });
        } catch (UniqueConstraintViolationException) {
            return $this->reject(['Struk ini sudah di-void.']);
        }
    }

    /** @return list<string> */
    private function approvalErrors(?Approval $a, array $p, Device $device): array
    {
        if (! $a) {
            return ['Persetujuan tidak dikenal.'];
        }
        $errors = [];
        if ($a->used_at !== null) {
            $errors[] = 'Persetujuan sudah dipakai.';
        }
        if ($a->purpose !== 'void' || $a->subject !== $p['sale_id']) {
            $errors[] = 'Persetujuan ini bukan untuk void struk tersebut.';
        }
        if ($a->device_id !== $device->id) {
            $errors[] = 'Persetujuan ini diberikan untuk perangkat lain.';
        }
        $at = Time::utc($p['created_at']);
        if ($at->lt($a->issued_at) || $at->gt($a->issued_at->copy()->addMinutes(Approval::VALID_MINUTES))) {
            $errors[] = 'Persetujuan sudah kedaluwarsa (berlaku '.Approval::VALID_MINUTES.' menit).';
        }
        $approver = User::find($a->approver_id);
        if (! $approver || ! $approver->is_active || ! $approver->hasRole(Role::Owner, Role::Manager)) {
            $errors[] = 'Penyetuju tidak lagi berhak menyetujui.';
        }

        return $errors;
    }

    /** @param list<string> $errors */
    private function reject(array $errors): array
    {
        return ['status' => 'rejected', 'errors' => $errors];
    }
}
