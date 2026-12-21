<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared CRUD for suppliers and customers, which have the same shape.
 */
abstract class PartnerController extends Controller
{
    /**
     * @return class-string<Model>
     */
    abstract protected function model(): string;

    /**
     * The relation holding this partner's documents and the column holding their value.
     *
     * @return array{relation: string, label: string}
     */
    abstract protected function documents(): array;

    /**
     * Validation rules for fields only this kind of partner has.
     *
     * @return array<string, list<mixed>>
     */
    protected function extraRules(): array
    {
        return [];
    }

    public function index(Request $request): JsonResponse
    {
        $documents = $this->documents();

        $partners = $this->query()
            ->withCount($documents['relation'])
            ->withSum([$documents['relation'] => fn (Builder $query) => $query->where('status', '!=', 'cancelled')], 'total')
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm($request->string('search'));
                $query->where(function (Builder $q) use ($term): void {
                    $q->whereRaw('LOWER(name) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(email) LIKE ?', [$term])
                        ->orWhere('phone', 'like', $term)
                        ->orWhereRaw('LOWER(code) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(contact_person) LIKE ?', [$term]);
                });
            })
            ->when($request->filled('status'), fn (Builder $query) => $query->where('is_active', $request->string('status')->toString() === 'active'))
            ->orderBy('name');

        if ($request->boolean('all')) {
            return response()->json($partners->where('is_active', true)->get(['id', 'name', 'code', 'payment_terms', ...array_keys($this->extraRules())]));
        }

        return response()->json($partners->paginate($this->perPage($request, 20)));
    }

    public function store(Request $request): JsonResponse
    {
        $partner = $this->query()->create([...$this->validated($request), 'company_id' => $this->companyId()]);

        return response()->json($partner, 201);
    }

    public function show(int $id): JsonResponse
    {
        $partner = $this->query()->findOrFail($id);
        $relation = $this->documents()['relation'];

        return response()->json([
            ...$partner->toArray(),
            'recent_documents' => $partner->{$relation}()
                ->with('branch:id,name')
                ->latest('order_date')
                ->latest('id')
                ->limit(10)
                ->get(['id', 'number', 'status', 'order_date', 'total', 'branch_id']),
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $partner = $this->query()->findOrFail($id);
        $partner->update($this->validated($request));

        return response()->json($partner);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->requireInventoryManager();

        $partner = $this->query()->findOrFail($id);
        $relation = $this->documents()['relation'];

        if ($partner->{$relation}()->exists()) {
            $partner->update(['is_active' => false]);

            return response()->json(['message' => 'This record has documents, so it was deactivated instead of deleted.']);
        }

        $partner->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function query(): Builder
    {
        return $this->model()::query()->where('company_id', $this->companyId());
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:24'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'tax_number' => ['nullable', 'string', 'max:64'],
            'payment_terms' => ['nullable', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['boolean'],
            ...$this->extraRules(),
        ]);

        $data['payment_terms'] ??= 30;

        // Partner-specific fields left blank keep their column default.
        foreach (array_keys($this->extraRules()) as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                unset($data[$field]);
            }
        }

        return $data;
    }
}
