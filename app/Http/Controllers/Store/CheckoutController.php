<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveOnlineStore;
use App\Http\Resources\Store\ShopOrderResource;
use App\Http\Resources\Store\ShopProductResource;
use App\Models\Customer;
use App\Models\OnlineStore;
use App\Models\SalesOrder;
use App\Services\SalesOrderService;
use App\Support\ShopCart;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cart pricing, cash-on-delivery checkout and order tracking for the public web shop.
 *
 * A placed order becomes a confirmed sales order (channel "online") at the shop's dispatching
 * branch, so its stock is held until staff fulfil or cancel it in the dashboard.
 */
class CheckoutController extends Controller
{
    /**
     * Price a cart with live prices, stock and delivery, without placing anything.
     */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->itemRules(),
            'delivery_zone' => ['nullable', Rule::in(ShopCart::ZONES)],
        ]);

        $cart = ShopCart::price($this->shop($request), $data['items'], $data['delivery_zone'] ?? null);

        return response()->json(['data' => $this->cartPayload($cart, $request)]);
    }

    public function store(Request $request, SalesOrderService $orders): JsonResponse
    {
        $store = $this->shop($request);

        abort_unless($store->cash_on_delivery && $store->fulfilment_branch_id !== null, 422, 'This shop is not taking online orders right now.');

        $data = $request->validate([
            ...$this->itemRules(),
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'max:40', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($this->normalizePhone((string) $value) === null) {
                    $fail('Enter a valid mobile number.');
                }
            }],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['required', 'string', 'min:5', 'max:500'],
            'area' => ['required', 'string', 'max:120'],
            'delivery_zone' => ['required', Rule::in(ShopCart::ZONES)],
            'payment_method' => ['required', Rule::in(['cash_on_delivery'])],
            'notes' => ['nullable', 'string', 'max:1000'],
            'checkout_key' => ['nullable', 'string', 'max:64'],
        ], [
            'name.required' => 'Enter your name.',
            'address.required' => 'Enter your delivery address.',
            'address.min' => 'Enter your full delivery address.',
            'area.required' => 'Enter your area or district.',
            'delivery_zone.required' => 'Choose where we deliver.',
        ]);

        $checkoutKey = $data['checkout_key'] ?? null;
        $previous = $this->previousAttempt($store, $checkoutKey);
        if ($previous !== null) {
            return $this->placed($previous, 200);
        }

        $cart = ShopCart::price($store, $data['items'], $data['delivery_zone']);

        if ($cart['problems'] > 0 || $cart['lines'] === []) {
            return response()->json([
                'message' => 'Some items in your cart have changed. Please check your cart and try again.',
                'errors' => ['items' => ['Some items in your cart have changed. Please check your cart and try again.']],
                'cart' => $this->cartPayload($cart, $request),
            ], 422);
        }

        try {
            $order = DB::transaction(function () use ($store, $data, $cart, $orders, $checkoutKey): SalesOrder {
                $phone = (string) $this->normalizePhone($data['phone']);
                $customer = $this->customer($store, $data, $phone);

                $order = $orders->save(null, [
                    'branch_id' => $store->fulfilment_branch_id,
                    'customer_id' => $customer->id,
                    'order_date' => now()->toDateString(),
                    'notes' => $data['notes'] ?? null,
                    'delivery_charge' => $cart['delivery_charge'],
                    'items' => array_map(fn (array $line): array => [
                        'product_id' => $line['product']->id,
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['product']->sell_price,
                        'tax_rate' => $line['product']->tax_rate,
                    ], $cart['lines']),
                ], $store->company_id, 'online');

                $order->forceFill([
                    'delivery_zone' => $data['delivery_zone'],
                    'payment_method' => $data['payment_method'],
                    'shipping_name' => $data['name'],
                    'shipping_phone' => $phone,
                    'shipping_email' => $data['email'] ?? null,
                    'shipping_address' => $data['address'],
                    'shipping_area' => $data['area'],
                    'public_token' => Str::random(40),
                    'checkout_key' => $checkoutKey,
                ])->save();

                // Holds the stock; throws (and undoes everything) if someone else bought it meanwhile.
                return $orders->confirm($order);
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same checkout was submitted twice at once: answer with the order the first one placed.
            $previous = $this->previousAttempt($store, $checkoutKey);
            if ($previous === null) {
                throw $exception;
            }

            return $this->placed($previous, 200);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => 'Some items in your cart have changed. Please check your cart and try again.',
                'errors' => $exception->errors(),
                'cart' => $this->cartPayload(ShopCart::price($store, $data['items'], $data['delivery_zone']), $request),
            ], 422);
        }

        return $this->placed($order, 201);
    }

    /**
     * An order's status page, found by its secret link.
     */
    public function show(Request $request, string $token): ShopOrderResource
    {
        $order = SalesOrder::query()
            ->forCompany($this->shop($request)->company_id)
            ->where('channel', 'online')
            ->where('public_token', $token)
            ->with(['items.product:id,name,slug', 'items.product.images'])
            ->firstOrFail();

        return new ShopOrderResource($order);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function itemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.ShopCart::MAX_LINES],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.ShopCart::MAX_QUANTITY],
        ];
    }

    private function placed(SalesOrder $order, int $status): JsonResponse
    {
        $order->loadMissing(['items.product:id,name,slug', 'items.product.images']);

        return (new ShopOrderResource($order))
            ->additional(['token' => $order->public_token])
            ->response()
            ->setStatusCode($status);
    }

    private function previousAttempt(OnlineStore $store, ?string $checkoutKey): ?SalesOrder
    {
        if ($checkoutKey === null || $checkoutKey === '') {
            return null;
        }

        return SalesOrder::query()
            ->forCompany($store->company_id)
            ->where('checkout_key', $checkoutKey)
            ->first();
    }

    /**
     * The shopper as a customer of the company, matched by mobile number so repeat buyers build a history.
     *
     * @param  array<string, mixed>  $data
     */
    private function customer(OnlineStore $store, array $data, string $phone): Customer
    {
        $customer = Customer::query()
            ->forCompany($store->company_id)
            ->where('phone', $phone)
            ->orderBy('id')
            ->first();

        if ($customer === null) {
            return Customer::query()->create([
                'company_id' => $store->company_id,
                'name' => $data['name'],
                'phone' => $phone,
                'email' => $data['email'] ?? null,
                'address' => $data['address'],
                'city' => $data['area'],
                'notes' => 'Signed up through the web shop.',
            ]);
        }

        // Fill in what we did not know, but never overwrite details staff have entered.
        $customer->fill(array_filter([
            'email' => $customer->email ? null : ($data['email'] ?? null),
            'address' => $customer->address ? null : $data['address'],
            'city' => $customer->city ? null : $data['area'],
        ]))->save();

        return $customer;
    }

    /**
     * A phone number in a single format: Bangladeshi mobiles as 01XXXXXXXXX, others as digits with a leading +.
     */
    private function normalizePhone(string $phone): ?string
    {
        $hasPlus = str_starts_with(trim($phone), '+');
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        if (preg_match('/^(?:00)?(?:88)?(01[3-9]\d{8})$/', $digits, $match) === 1) {
            return $match[1];
        }

        if ($hasPlus && strlen($digits) >= 8 && strlen($digits) <= 15) {
            return "+{$digits}";
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * @param  array{lines: list<array<string, mixed>>, subtotal: float, delivery_charge: float|null, total: float, problems: int}  $cart
     * @return array<string, mixed>
     */
    private function cartPayload(array $cart, Request $request): array
    {
        return [
            'lines' => array_map(fn (array $line): array => [
                'product' => (new ShopProductResource($line['product']))->toArray($request),
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'line_total' => $line['line_total'],
                'max_quantity' => $line['max_quantity'],
                'problem' => $line['problem'],
            ], $cart['lines']),
            'subtotal' => $cart['subtotal'],
            'delivery_charge' => $cart['delivery_charge'],
            'total' => $cart['total'],
            'has_problems' => $cart['problems'] > 0,
        ];
    }

    private function shop(Request $request): OnlineStore
    {
        return $request->attributes->get(ResolveOnlineStore::ATTRIBUTE);
    }
}
