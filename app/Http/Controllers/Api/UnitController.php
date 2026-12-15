<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UnitController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            Unit::query()->forCompany($this->companyId())->withCount('products')->orderBy('name')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireInventoryManager();

        $unit = Unit::query()->create([...$this->validated($request), 'company_id' => $this->companyId()]);

        return response()->json($unit, 201);
    }

    public function update(Request $request, Unit $unit): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($unit);

        $unit->update($this->validated($request, $unit));

        return response()->json($unit);
    }

    public function destroy(Unit $unit): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($unit);

        $unit->delete();

        return response()->json(['message' => 'Unit deleted.']);
    }

    private function ensureOwned(Unit $unit): void
    {
        abort_unless($unit->company_id === $this->companyId(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Unit $unit = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['required', 'string', 'max:16', Rule::unique('units')->where('company_id', $this->companyId())->ignore($unit?->id)],
            'allow_decimal' => ['boolean'],
        ]);
    }
}
