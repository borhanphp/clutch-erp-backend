<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Photos shown for a product in the web shop. The first photo is the main one.
 */
class ProductImageController extends Controller
{
    public const MAX_IMAGES = 8;

    public function store(Request $request, Product $product): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($product);

        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=200,min_height=200,max_width=6000,max_height=6000'],
            'alt' => ['nullable', 'string', 'max:255'],
        ]);

        if ($product->images()->count() >= self::MAX_IMAGES) {
            throw ValidationException::withMessages(['image' => 'A product can have up to '.self::MAX_IMAGES.' photos.']);
        }

        $disk = config('filesystems.media_disk');
        $file = $request->file('image');
        $path = $file->storeAs(
            "products/{$product->company_id}/{$product->id}",
            Str::uuid()->toString().'.'.$file->extension(),
            ['disk' => $disk, 'visibility' => 'public'],
        );

        $image = $product->images()->create([
            'disk' => $disk,
            'path' => $path,
            'alt' => $request->input('alt'),
            'sort_order' => (int) $product->images()->max('sort_order') + 1,
        ]);

        return response()->json($image, 201);
    }

    public function update(Request $request, Product $product, ProductImage $image): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($product, $image);

        $image->update($request->validate(['alt' => ['nullable', 'string', 'max:255']]));

        return response()->json($image);
    }

    public function destroy(Product $product, ProductImage $image): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($product, $image);

        $image->delete();

        return response()->json(['message' => 'Photo removed.']);
    }

    /**
     * Save a new photo order; the first id becomes the main photo.
     */
    public function reorder(Request $request, Product $product): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($product);

        $ids = $product->images()->pluck('id')->all();
        $data = $request->validate([
            'ids' => ['required', 'array', 'size:'.count($ids)],
            'ids.*' => ['integer', 'distinct', Rule::in($ids)],
        ]);

        DB::transaction(function () use ($data): void {
            foreach ($data['ids'] as $position => $id) {
                ProductImage::query()->whereKey($id)->update(['sort_order' => $position]);
            }
        });

        return response()->json($product->images()->get());
    }

    private function ensureOwned(Product $product, ?ProductImage $image = null): void
    {
        abort_unless($product->company_id === $this->companyId(), 404);
        abort_if($image !== null && $image->product_id !== $product->id, 404);
    }
}
