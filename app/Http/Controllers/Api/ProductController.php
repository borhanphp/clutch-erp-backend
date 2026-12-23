<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchStock;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\ProductImportService;
use App\Support\Barcode;
use App\Support\ProductStockQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ProductStockQuery::make($this->companyId(), $this->context()->branchIds)
            ->with(['category:id,name,color', 'unit:id,name,short_name']);

        ProductStockQuery::applyFilters($query, $request);
        $query->when($request->has('auto_reorder'), fn ($q) => $q->where('products.auto_reorder', $request->boolean('auto_reorder')));
        $query->when($request->has('online'), fn ($q) => $q->where('products.is_online', $request->boolean('online')));
        $sort = ProductStockQuery::sort($request);

        return response()->json(
            $query->orderByRaw("{$sort['column']} {$sort['direction']}")->paginate($this->perPage($request, 20))
        );
    }

    /**
     * Lightweight product list for pickers in document forms.
     */
    public function lookup(Request $request): JsonResponse
    {
        $branchIds = $request->filled('branch_id')
            ? [$this->context()->writableBranchId($request->integer('branch_id'))]
            : $this->context()->branchIds;

        $query = ProductStockQuery::make($this->companyId(), $branchIds)
            ->where('products.is_active', true)
            ->with('unit:id,short_name');

        ProductStockQuery::applyFilters($query, $request);

        // Specific products, e.g. the ones a label sheet is being printed for.
        $ids = array_filter(array_map('intval', explode(',', (string) $request->string('ids'))));
        $query->when($ids !== [], fn (Builder $query) => $query->whereIn('products.id', $ids));

        return response()->json($query->orderBy('products.name')->limit($ids === [] ? 25 : 200)->get([
            'products.id', 'products.sku', 'products.barcode', 'products.name', 'products.cost_price', 'products.sell_price',
            'products.tax_rate', 'products.unit_id', 'products.allow_negative_stock',
        ]));
    }

    /**
     * The one product a scanned code belongs to: its barcode, or failing that its SKU
     * (labels for products without a barcode carry the SKU).
     */
    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'branch_id' => ['nullable', 'integer'],
        ]);
        $code = trim($data['code']);

        $branchIds = isset($data['branch_id'])
            ? [$this->context()->writableBranchId((int) $data['branch_id'])]
            : $this->context()->branchIds;

        $products = ProductStockQuery::make($this->companyId(), $branchIds)->with('unit:id,short_name');

        $product = (clone $products)->where('products.barcode', $code)->first()
            ?? (clone $products)->whereRaw('LOWER(products.sku) = ?', [mb_strtolower($code)])->first();

        abort_if($product === null, 404, "No product has the barcode or SKU {$code}.");
        abort_unless($product->is_active, 422, "{$product->name} is inactive and cannot be sold.");

        return response()->json([
            ...$product->only([
                'id', 'sku', 'barcode', 'name', 'cost_price', 'sell_price', 'tax_rate', 'unit_id', 'allow_negative_stock', 'on_hand',
            ]),
            'unit' => $product->unit?->only(['id', 'short_name']),
        ]);
    }

    /**
     * An unused in-store barcode for a product that came without one.
     */
    public function nextBarcode(): JsonResponse
    {
        return response()->json(['barcode' => Barcode::nextInStore($this->companyId())]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireInventoryManager();

        $product = Product::query()->create([...$this->validated($request), 'company_id' => $this->companyId()]);

        return response()->json($product->load(['category:id,name,color', 'unit:id,name,short_name']), 201);
    }

    /**
     * Add or update products from the rows of a CSV file. With dry_run it only reports
     * what would happen, for the preview; the import itself refuses a file with errors.
     */
    public function import(Request $request, ProductImportService $importer): JsonResponse
    {
        $this->requireInventoryManager();

        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.ProductImportService::MAX_ROWS],
            'rows.*' => ['array'],
            'update_existing' => ['boolean'],
            'branch_id' => ['nullable', 'integer'],
            'dry_run' => ['boolean'],
        ], [
            'rows.required' => 'The file has no product rows.',
            'rows.max' => 'Import at most :max products at a time: split the file into smaller ones.',
        ]);

        $branchId = isset($data['branch_id']) ? $this->context()->writableBranchId((int) $data['branch_id']) : null;
        $dryRun = $data['dry_run'] ?? false;

        $report = $importer->run($this->companyId(), array_values($data['rows']), $data['update_existing'] ?? false, $branchId, $dryRun);

        if (! $dryRun && ! $report['imported']) {
            return response()->json(['message' => $report['messages'][0] ?? 'Fix the rows with errors, then import again.', ...$report], 422);
        }

        return response()->json($report);
    }

    public function show(Product $product): JsonResponse
    {
        $this->ensureOwned($product);

        $stocks = BranchStock::query()
            ->where('product_id', $product->id)
            ->whereIn('branch_id', $this->context()->accessibleBranchIds)
            ->with('branch:id,name,code,type')
            ->get();

        $movements = StockMovement::query()
            ->where('product_id', $product->id)
            ->whereIn('branch_id', $this->context()->branchIds)
            ->with(['branch:id,name', 'user:id,name'])
            ->latest('created_at')
            ->latest('id')
            ->limit(15)
            ->get();

        $since = now()->subDays(90)->startOfDay();
        $trend = StockMovement::query()
            ->where('product_id', $product->id)
            ->whereIn('branch_id', $this->context()->branchIds)
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) as qty_in')
            ->selectRaw('SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END) as qty_out')
            ->groupByRaw('DATE(created_at)')
            ->orderBy('day')
            ->get();

        return response()->json([
            'product' => $product->load(['category:id,name,color', 'unit:id,name,short_name', 'preferredSupplier:id,name,lead_time_days', 'images']),
            'stocks' => $stocks,
            'movements' => $movements,
            'trend' => $trend,
        ]);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($product);

        $product->update($this->validated($request, $product));

        return response()->json($product->load(['category:id,name,color', 'unit:id,name,short_name']));
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($product);

        if ($product->movements()->exists()) {
            $product->update(['is_active' => false]);

            return response()->json(['message' => 'Product has stock history, so it was deactivated instead of deleted.', 'deactivated' => true]);
        }

        $product->delete();

        return response()->json(['message' => 'Product deleted.', 'deactivated' => false]);
    }

    private function ensureOwned(Product $product): void
    {
        abort_unless($product->company_id === $this->companyId(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Product $product = null): array
    {
        $companyId = $this->companyId();

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('products')->where('company_id', $companyId)->ignore($product?->id)],
            'sku' => ['required', 'string', 'max:64', Rule::unique('products')->where('company_id', $companyId)->ignore($product?->id)],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('products')->where('company_id', $companyId)->ignore($product?->id)],
            'description' => ['nullable', 'string', 'max:5000'],
            'online_description' => ['nullable', 'string', 'max:20000'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'unit_id' => ['nullable', 'integer', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'sell_price' => ['required', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'reorder_quantity' => ['nullable', 'numeric', 'min:0'],
            'preferred_supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'lead_time_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'auto_reorder' => ['boolean'],
            'allow_negative_stock' => ['boolean'],
            'is_active' => ['boolean'],
            'is_online' => ['boolean'],
            'is_featured' => ['boolean'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and single dashes only.',
            'barcode.unique' => 'Another product already has this barcode.',
        ]);
    }
}
