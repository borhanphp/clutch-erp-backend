<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            Category::query()->forCompany($this->companyId())->withCount('products')->orderBy('name')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireInventoryManager();

        $category = Category::query()->create([...$this->validated($request), 'company_id' => $this->companyId()]);

        return response()->json($category, 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($category);

        $category->update($this->validated($request, $category));

        return response()->json($category);
    }

    public function destroy(Category $category): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($category);

        $category->delete();

        return response()->json(['message' => 'Category deleted.']);
    }

    private function ensureOwned(Category $category): void
    {
        abort_unless($category->company_id === $this->companyId(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('categories')->where('company_id', $this->companyId())->ignore($category?->id)],
            'slug' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('categories')->where('company_id', $this->companyId())->ignore($category?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'color' => ['nullable', 'string', 'max:16'],
            'is_online' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and single dashes only.',
        ]);
    }
}
