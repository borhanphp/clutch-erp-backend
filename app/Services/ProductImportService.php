<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds and updates products from the rows of a spreadsheet (CSV).
 *
 * The same run serves the preview and the import: with $dryRun it only reports what
 * would happen. An import goes ahead only when no row has an error, and then all of it
 * is saved in one transaction, so a file is never half imported.
 */
class ProductImportService
{
    public const MAX_ROWS = 2000;

    /** Our field => column headings people use for it, already normalized (lowercase, underscores). */
    private const COLUMNS = [
        'sku' => ['sku', 'code', 'item_code', 'product_code', 'sku_code'],
        'name' => ['name', 'product', 'product_name', 'item', 'item_name', 'title'],
        'barcode' => ['barcode', 'bar_code', 'ean', 'upc', 'gtin'],
        'category' => ['category', 'category_name', 'group'],
        'unit' => ['unit', 'uom', 'unit_name'],
        'cost_price' => ['cost_price', 'cost', 'purchase_price', 'buying_price', 'buy_price'],
        'sell_price' => ['sell_price', 'price', 'selling_price', 'sale_price', 'sales_price', 'retail_price', 'mrp'],
        'tax_rate' => ['tax_rate', 'tax', 'vat', 'tax_percent', 'vat_rate', 'vat_percent'],
        'reorder_level' => ['reorder_level', 'min_stock', 'minimum_stock', 'reorder_point', 'alert_quantity'],
        'reorder_quantity' => ['reorder_quantity', 'reorder_qty'],
        'opening_stock' => ['opening_stock', 'stock', 'quantity', 'qty', 'on_hand', 'opening_quantity', 'opening_qty'],
        'description' => ['description', 'details', 'notes'],
        'active' => ['active', 'is_active', 'status'],
    ];

    private const LABELS = [
        'cost_price' => 'Cost price',
        'sell_price' => 'Sell price',
        'tax_rate' => 'Tax rate',
        'reorder_level' => 'Reorder level',
        'reorder_quantity' => 'Reorder quantity',
        'opening_stock' => 'Opening stock',
    ];

    public function __construct(private InventoryService $inventory) {}

    /**
     * @param  list<array<string, mixed>>  $rows  One array per spreadsheet row, keyed by the file's own column headings.
     * @return array<string, mixed>
     */
    public function run(int $companyId, array $rows, bool $updateExisting, ?int $branchId, bool $dryRun): array
    {
        [$mapping, $ignoredColumns] = $this->mapColumns($rows);
        $messages = [];

        if (! isset($mapping['name']) && ! isset($mapping['sku'])) {
            $messages[] = 'No "name" or "sku" column was found. Start from the template so the headings are recognised.';
        }

        $existingSkus = Product::query()->where('company_id', $companyId)->pluck('id', 'sku')
            ->mapWithKeys(fn (int $id, string $sku) => [mb_strtolower($sku) => $id])->all();
        $existingBarcodes = Product::query()->where('company_id', $companyId)->whereNotNull('barcode')->pluck('id', 'barcode')->all();
        $categories = Category::query()->where('company_id', $companyId)->get()->keyBy(fn (Category $c) => mb_strtolower($c->name));
        $units = Unit::query()->where('company_id', $companyId)->get();
        $unitsByKey = $units->keyBy(fn (Unit $u) => mb_strtolower($u->short_name))->all()
            + $units->keyBy(fn (Unit $u) => mb_strtolower($u->name))->all();

        $report = [];
        $seenSkus = [];
        $seenBarcodes = [];
        $newCategories = [];
        $newUnits = [];
        $needsBranch = false;

        foreach ($rows as $index => $raw) {
            $line = $index + 2; // Line 1 of the file holds the headings.
            $row = $this->extract($raw, $mapping);

            if (array_filter($row, fn ($value) => $value !== null) === []) {
                continue; // A blank line.
            }

            $errors = [];
            $notes = [];
            $sku = $row['sku'] !== null ? mb_strtoupper($row['sku']) : null;
            $matchId = $sku !== null ? ($existingSkus[mb_strtolower($sku)] ?? null) : null;
            $action = $matchId === null ? 'create' : ($updateExisting ? 'update' : 'skip');

            if ($sku !== null) {
                if (mb_strlen($sku) > 64) {
                    $errors[] = 'SKU is longer than 64 characters.';
                } elseif (isset($seenSkus[mb_strtolower($sku)])) {
                    $errors[] = "SKU {$sku} is also on line {$seenSkus[mb_strtolower($sku)]}.";
                } else {
                    $seenSkus[mb_strtolower($sku)] = $line;
                }
            }

            if ($action === 'skip') {
                $report[] = ['line' => $line, 'action' => 'skip', 'sku' => $sku, 'name' => $row['name'], 'errors' => $errors,
                    'notes' => ['Already in the catalog. Tick "Update existing products" to change it.']];

                continue;
            }

            if ($action === 'create' && $row['name'] === null) {
                $errors[] = 'Name is missing.';
            } elseif ($row['name'] !== null && mb_strlen($row['name']) > 255) {
                $errors[] = 'Name is longer than 255 characters.';
            }

            $values = [];
            foreach (self::LABELS as $field => $label) {
                $values[$field] = $this->number($row[$field], $label, $errors);
            }

            if ($action === 'create' && $row['sell_price'] === null) {
                $errors[] = 'Sell price is missing.';
            }
            if ($values['tax_rate'] !== null && $values['tax_rate'] > 100) {
                $errors[] = 'Tax rate cannot be more than 100%.';
            }

            $barcode = $row['barcode'];
            if ($barcode !== null) {
                if (preg_match('/^\d+(\.\d+)?e\+?\d+$/i', $barcode)) {
                    $errors[] = "Barcode {$barcode} was turned into a number by Excel. Format the barcode column as Text and type it again.";
                } elseif (mb_strlen($barcode) > 64) {
                    $errors[] = 'Barcode is longer than 64 characters.';
                } elseif (isset($seenBarcodes[$barcode])) {
                    $errors[] = "Barcode {$barcode} is also on line {$seenBarcodes[$barcode]}.";
                } elseif (isset($existingBarcodes[$barcode]) && $existingBarcodes[$barcode] !== $matchId) {
                    $errors[] = "Another product already has the barcode {$barcode}.";
                } else {
                    $seenBarcodes[$barcode] = $line;
                }
            }

            $active = null;
            if ($row['active'] !== null) {
                $active = $this->boolean($row['active']);
                if ($active === null) {
                    $errors[] = "Active \"{$row['active']}\" should be yes or no.";
                }
            }

            if ($row['category'] !== null && ! $categories->has(mb_strtolower($row['category']))) {
                $newCategories[mb_strtolower($row['category'])] ??= $row['category'];
            }
            if ($row['unit'] !== null && ! isset($unitsByKey[mb_strtolower($row['unit'])])) {
                if (mb_strlen($row['unit']) > 16) {
                    $errors[] = 'Unit is longer than 16 characters.';
                } else {
                    $newUnits[mb_strtolower($row['unit'])] ??= $row['unit'];
                }
            }

            if (($values['opening_stock'] ?? 0) > 0) {
                if ($action === 'update') {
                    $notes[] = 'Opening stock is only added to new products, so it is ignored here. Use a stock adjustment instead.';
                } elseif ($branchId === null) {
                    $needsBranch = true;
                }
            }

            if ($action === 'create' && $sku === null) {
                $notes[] = 'An SKU will be generated.';
            }

            $report[] = ['line' => $line, 'action' => $errors === [] ? $action : 'error', 'sku' => $sku, 'name' => $row['name'],
                'errors' => $errors, 'notes' => $notes, 'product_id' => $matchId, 'barcode' => $barcode, 'active' => $active,
                'values' => $values, 'category' => $row['category'], 'unit' => $row['unit'], 'description' => $row['description']];
        }

        if ($needsBranch) {
            $messages[] = 'Some rows have opening stock. Choose the branch it goes to.';
        }
        if ($report === [] && $messages === []) {
            $messages[] = 'The file has no product rows.';
        }

        $count = fn (string $action) => count(array_filter($report, fn (array $row) => $row['action'] === $action));
        $errorCount = $count('error');
        $canImport = $errorCount === 0 && $messages === [] && $count('create') + $count('update') > 0;

        if ($canImport && ! $dryRun) {
            $this->save($companyId, $report, $branchId, $categories->all(), $unitsByKey, array_keys($existingSkus));
        }

        return [
            'imported' => $canImport && ! $dryRun,
            'can_import' => $canImport,
            'created' => $count('create'),
            'updated' => $count('update'),
            'skipped' => $count('skip'),
            'errors' => $errorCount,
            'messages' => $messages,
            'new_categories' => array_values($newCategories),
            'new_units' => array_values($newUnits),
            'ignored_columns' => $ignoredColumns,
            'rows' => array_map(fn (array $row) => array_intersect_key($row, array_flip(['line', 'action', 'sku', 'name', 'errors', 'notes'])), $report),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $report
     * @param  array<string, Category>  $categories
     * @param  array<string, Unit>  $units
     * @param  list<string>  $takenSkus  lowercase
     */
    private function save(int $companyId, array $report, ?int $branchId, array $categories, array $units, array $takenSkus): void
    {
        $taken = array_fill_keys($takenSkus, true);
        $sequence = Product::query()->where('company_id', $companyId)->count();

        DB::transaction(function () use ($companyId, $report, $branchId, &$categories, &$units, &$taken, &$sequence): void {
            foreach ($report as $row) {
                if (! in_array($row['action'], ['create', 'update'], true)) {
                    continue;
                }

                $attributes = array_filter([
                    'name' => $row['name'],
                    'barcode' => $row['barcode'],
                    'description' => $row['description'],
                    'category_id' => $row['category'] !== null ? $this->category($companyId, $row['category'], $categories)->id : null,
                    'unit_id' => $row['unit'] !== null ? $this->unit($companyId, $row['unit'], $units)->id : null,
                    'cost_price' => $row['values']['cost_price'],
                    'sell_price' => $row['values']['sell_price'],
                    'tax_rate' => $row['values']['tax_rate'],
                    'reorder_level' => $row['values']['reorder_level'],
                    'reorder_quantity' => $row['values']['reorder_quantity'],
                    'is_active' => $row['active'],
                ], fn ($value) => $value !== null);

                if ($row['action'] === 'update') {
                    Product::query()->whereKey($row['product_id'])->firstOrFail()->update($attributes);

                    continue;
                }

                $sku = $row['sku'];
                if ($sku === null) {
                    do {
                        $sku = 'P'.str_pad((string) ++$sequence, 5, '0', STR_PAD_LEFT);
                    } while (isset($taken[mb_strtolower($sku)]));
                }
                $taken[mb_strtolower($sku)] = true;

                $product = Product::query()->create([...$attributes, 'company_id' => $companyId, 'sku' => $sku]);

                $opening = $row['values']['opening_stock'];
                if ($branchId !== null && $opening !== null && $opening > 0) {
                    $this->inventory->post($branchId, $product, 'opening', $opening, (float) $product->cost_price, note: 'Opening stock from product import');
                }
            }
        });
    }

    /** @param array<string, Category> $categories */
    private function category(int $companyId, string $name, array &$categories): Category
    {
        return $categories[mb_strtolower($name)] ??= Category::query()->create(['company_id' => $companyId, 'name' => $name]);
    }

    /** @param array<string, Unit> $units */
    private function unit(int $companyId, string $name, array &$units): Unit
    {
        return $units[mb_strtolower($name)] ??= Unit::query()->create(['company_id' => $companyId, 'name' => $name, 'short_name' => $name]);
    }

    /**
     * Which of the file's headings feed which field, and the headings nobody uses.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function mapColumns(array $rows): array
    {
        $headings = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $heading) {
                $headings[(string) $heading] = true;
            }
        }

        $mapping = [];
        $ignored = [];
        foreach (array_keys($headings) as $heading) {
            $normalized = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(str_replace("\u{FEFF}", '', $heading))), '_');
            $field = collect(self::COLUMNS)->search(fn (array $aliases) => in_array($normalized, $aliases, true));

            if ($field !== false && ! isset($mapping[$field])) {
                $mapping[$field] = $heading;
            } elseif (trim($heading) !== '') {
                $ignored[] = $heading;
            }
        }

        return [$mapping, $ignored];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, string>  $mapping
     * @return array<string, string|null>
     */
    private function extract(array $raw, array $mapping): array
    {
        $row = [];
        foreach (array_keys(self::COLUMNS) as $field) {
            $value = isset($mapping[$field]) ? ($raw[$mapping[$field]] ?? null) : null;
            $value = is_scalar($value) ? trim((string) $value) : '';
            $row[$field] = $value === '' ? null : $value;
        }

        return $row;
    }

    /** @param list<string> $errors */
    private function number(?string $value, string $label, array &$errors): ?float
    {
        if ($value === null) {
            return null;
        }

        // Bangla digits, thousands separators and currency signs are all fine.
        $clean = strtr($value, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9', ',' => '']);
        $clean = (string) preg_replace('/[^0-9.\-]/', '', $clean);

        if (! is_numeric($clean)) {
            $errors[] = "{$label} \"{$value}\" is not a number.";

            return null;
        }
        if ((float) $clean < 0) {
            $errors[] = "{$label} cannot be negative.";

            return null;
        }

        return round((float) $clean, 3);
    }

    private function boolean(string $value): ?bool
    {
        return match (Str::lower($value)) {
            'yes', 'y', 'true', '1', 'active' => true,
            'no', 'n', 'false', '0', 'inactive' => false,
            default => null,
        };
    }
}
