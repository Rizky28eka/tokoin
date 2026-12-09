<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\CustomerGroup;
use App\Models\Unit;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Daftar rujukan sederhana: kategori, satuan, grup pelanggan. */
class LookupController extends Controller
{
    private const KINDS = [
        'categories' => [Category::class, 'categories'],
        'units' => [Unit::class, 'units'],
        'customer-groups' => [CustomerGroup::class, 'customer_groups'],
    ];

    public function index(string $kind): JsonResponse
    {
        [$model] = self::KINDS[$kind];

        return response()->json($model::orderBy('name')->get(['id', 'name']));
    }

    public function store(Request $request, string $kind): JsonResponse
    {
        [$model, $table] = self::KINDS[$kind];
        $data = $request->validate(['name' => ['required', 'string', 'max:64', Rule::unique($table, 'name')]]);

        $row = $model::create($data);
        Audit::record("{$table}.created", $request, $row);

        return response()->json($row->only(['id', 'name']), 201);
    }
}
