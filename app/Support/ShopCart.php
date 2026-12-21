<?php

namespace App\Support;

use App\Models\OnlineStore;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Prices a shopper's cart from the live catalogue: the website only sends product ids and quantities,
 * so prices, stock and delivery always come from here.
 */
class ShopCart
{
    /** Most units of one product a single web order may ask for. */
    public const MAX_QUANTITY = 99;

    /** Most different products in one web order. */
    public const MAX_LINES = 50;

    public const ZONES = ['inside_dhaka', 'outside_dhaka'];

    /**
     * @param  list<array{product_id: int|string, quantity: int|string}>  $items
     * @return array{
     *     lines: list<array{product: Product, quantity: int, unit_price: float, line_total: float, max_quantity: int|null, problem: string|null}>,
     *     subtotal: float,
     *     delivery_charge: float|null,
     *     total: float,
     *     problems: int
     * }
     */
    public static function price(OnlineStore $store, array $items, ?string $zone): array
    {
        $quantities = self::mergeQuantities($items);

        /** @var Collection<int, Product> $products */
        $products = ShopCatalog::products($store)
            ->with(['category:id,name,slug', 'unit:id,short_name', 'images'])
            ->whereIn('products.id', array_keys($quantities))
            ->get()
            ->keyBy('id');

        $lines = [];
        $gross = 0.0;
        $tax = 0.0;
        $problems = 0;

        foreach ($quantities as $productId => $quantity) {
            $product = $products->get($productId);

            if ($product === null) {
                $problems++;

                continue;
            }

            $maxQuantity = $product->allow_negative_stock ? null : (int) floor(max(0, (float) $product->available));
            $problem = match (true) {
                $maxQuantity === 0 => 'out_of_stock',
                $maxQuantity !== null && $quantity > $maxQuantity => 'not_enough_stock',
                default => null,
            };

            if ($problem === null) {
                // Same arithmetic as SalesOrderService, so the order total matches what the shopper saw.
                $lineGross = round($quantity * $product->sell_price, 2);
                $gross += $lineGross;
                $tax += $lineGross * $product->tax_rate / 100;
            } else {
                $problems++;
            }

            $unitPrice = $product->shopPrice();
            $lines[] = [
                'product' => $product,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => round($quantity * $unitPrice, 2),
                'max_quantity' => $maxQuantity === null ? self::MAX_QUANTITY : min($maxQuantity, self::MAX_QUANTITY),
                'problem' => $problem,
            ];
        }

        $subtotal = round($gross + $tax, 2);
        $deliveryCharge = self::deliveryCharge($store, $zone, $subtotal);

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'delivery_charge' => $deliveryCharge,
            'total' => round($subtotal + ($deliveryCharge ?? 0), 2),
            'problems' => $problems,
        ];
    }

    /**
     * What delivery costs to a zone, or null when the shopper has not picked one yet.
     */
    public static function deliveryCharge(OnlineStore $store, ?string $zone, float $subtotal): ?float
    {
        if (! in_array($zone, self::ZONES, true)) {
            return null;
        }

        if ($store->free_delivery_over !== null && $subtotal >= $store->free_delivery_over) {
            return 0.0;
        }

        return $zone === 'inside_dhaka' ? $store->delivery_charge_inside : $store->delivery_charge_outside;
    }

    /**
     * Quantity per product, adding up lines for the same product.
     *
     * @param  list<array{product_id: int|string, quantity: int|string}>  $items
     * @return array<int, int>
     */
    private static function mergeQuantities(array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $quantities[$productId] = min(self::MAX_QUANTITY, ($quantities[$productId] ?? 0) + (int) $item['quantity']);
        }

        return $quantities;
    }
}
