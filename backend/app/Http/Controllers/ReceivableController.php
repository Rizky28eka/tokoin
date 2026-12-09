<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Support\Audit;
use App\Support\Ledger;
use App\Support\Receivables;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReceivableController extends Controller
{
    /** Umur piutang per pelanggan beserta pesan pengingat WhatsApp yang siap dikirim (Owner/Manager mengirimnya sendiri). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['as_of' => ['sometimes', 'date_format:Y-m-d']]);
        $asOf = isset($data['as_of']) ? CarbonImmutable::parse($data['as_of'], config('app.timezone')) : CarbonImmutable::now(config('app.timezone'));

        return response()->json(Receivables::report($asOf));
    }

    /** Tandai pengingat sudah dikirim. Server tidak bisa melihat WhatsApp; catatan ini hanya mencegah menagih dua kali tanpa sengaja. */
    public function remind(Request $request, Customer $customer): JsonResponse
    {
        $overdue = Ledger::overdue($customer->id, now());
        if ($overdue <= 0) {
            return response()->json(['message' => 'Pelanggan ini tidak punya utang yang lewat jatuh tempo.'], 422);
        }

        $customer->forceFill(['last_reminded_at' => now()])->save();
        Audit::record('customer.reminded', $request, $customer, meta: ['overdue' => $overdue]);

        return response()->json(['customer_id' => $customer->id, 'last_reminded_at' => $customer->last_reminded_at]);
    }
}
