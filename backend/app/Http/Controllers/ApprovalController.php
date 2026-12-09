<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Approval;
use App\Models\Sale;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Persetujuan PIN Owner/Manager untuk tindakan sensitif. PIN diperiksa di server; yang kembali ke perangkat hanya token
 * sekali pakai (berlaku 5 menit, terikat ke tujuan, struk, dan perangkat). Semua jawaban gagal sengaja sama agar tidak
 * membocorkan nama pengguna atau status kunci; sebab sebenarnya ada di log audit.
 *
 * Percobaan persetujuan dibatasi TERPISAH dari kunci login. Bila memakai kunci akun yang sama, seorang kasir bisa sengaja
 * salah PIN lima kali untuk mengunci manajer dari login. Di sini: lima salah dari satu kasir terhadap satu penyetuju
 * menutup percobaan kasir itu 15 menit; dua puluh salah dari siapa pun terhadap satu penyetuju menutup persetujuan untuk
 * penyetuju itu satu jam (tanpa menyentuh login) dan memberi tanda peringatan di log audit.
 */
class ApprovalController extends Controller
{
    private const PAIR_LIMIT = 5;

    private const APPROVER_LIMIT = 20;

    private const FAIL = 'Persetujuan gagal. Periksa nama pengguna dan PIN penyetuju.';

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'pin' => ['required', 'string', 'regex:/^\d{4,8}$/'],
            'purpose' => ['required', 'in:void'],
            'sale_id' => ['required', 'string', 'max:64'],
        ]);

        $approver = User::where('username', $data['username'])->first();
        $eligible = $approver && $approver->is_active && $approver->hasRole(Role::Owner, Role::Manager);

        $pairKey = 'approval-pair:'.$request->user()->id.':'.mb_strtolower($data['username']);
        $approverKey = 'approval-approver:'.mb_strtolower($data['username']);
        $throttled = RateLimiter::tooManyAttempts($pairKey, self::PAIR_LIMIT) || RateLimiter::tooManyAttempts($approverKey, self::APPROVER_LIMIT);

        if ($throttled || ! $eligible || $approver->isLocked() || ! Hash::check($data['pin'], $approver->pin)) {
            $reason = $throttled ? 'throttled' : (! $approver ? 'unknown_user' : (! $eligible ? 'not_approver_role' : ($approver->isLocked() ? 'locked' : 'wrong_pin')));
            if (! $throttled) {
                RateLimiter::hit($pairKey, 900);
                RateLimiter::hit($approverKey, 3600);
                if (RateLimiter::attempts($approverKey) === self::APPROVER_LIMIT) {
                    Audit::record('approval.under_attack', $request, meta: ['approver' => $data['username'], 'attempts' => self::APPROVER_LIMIT]);
                }
            }
            Audit::record('approval.denied', $request, meta: ['purpose' => $data['purpose'], 'sale' => $data['sale_id'], 'reason' => $reason]);

            return response()->json(['message' => self::FAIL], 422);
        }

        if (! Sale::where('client_id', $data['sale_id'])->exists()) {
            return response()->json(['message' => 'Struk belum tersinkron ke server, jadi belum bisa disetujui.'], 409);
        }

        RateLimiter::clear($pairKey);
        $token = Str::random(40);
        $device = $request->user()->currentAccessToken()->device_id;

        Approval::create([
            'token_hash' => hash('sha256', $token), 'approver_id' => $approver->id, 'requested_by' => $request->user()->id,
            'device_id' => $device, 'purpose' => $data['purpose'], 'subject' => $data['sale_id'], 'issued_at' => now(),
        ]);
        Audit::record('approval.granted', $request, meta: ['purpose' => $data['purpose'], 'sale' => $data['sale_id'], 'approver_id' => $approver->id]);

        return response()->json([
            'token' => $token,
            'expires_in' => Approval::VALID_MINUTES * 60,
            'approver' => ['id' => $approver->id, 'name' => $approver->name],
        ]);
    }
}
