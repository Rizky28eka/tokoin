<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Support\PurchaseSuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchaseSuggestionController extends Controller
{
    /** Biaya hanya untuk Owner/Manager; staf gudang melihat apa yang perlu dibeli tanpa harga beli. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(PurchaseSuggester::build($request->user()->hasRole(Role::Owner, Role::Manager)));
    }
}
