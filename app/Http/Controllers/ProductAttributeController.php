<?php

namespace App\Http\Controllers;

use App\Models\AttributeValue;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductAttribute;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProductAttributeController extends Controller
{
    private function success($message, $data = null, int $code = 200)
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json([
            'status' => 'failed',
            'message' => $message,
            'errors' => $errors
        ], $code);
    }

    /**
     * Admins / product managers, or the vendor who owns the product (same rule as stock updates).
     */
    private function canManage(Request $request, ?Product $product): bool
    {
        $user = $request->user() ?: $request->attributes->get('api_user');
        if (!$user || !$product || (int) $user->banned === 1) {
            return false;
        }
        $roles = [strtolower((string) $user->user_type), strtolower((string) $user->role)];
        if (array_intersect($roles, ['admin', 'superadmin', 'product manager'])) {
            return true;
        }

        return (bool) array_intersect($roles, ['vendor', 'seller'])
            && $product->vendor()->where('user_id', $user->id)->exists();
    }

    /** How many order lines use this variant (its value cannot change / it cannot be deleted then). */
    private function orderCount(int $productAttributeId): int
    {
        return OrderItem::where('attribute_id', $productAttributeId)->count();
    }

    private function duplicateExists(int $productId, int $attributeId, int $valueId, ?int $exceptId = null): bool
    {
        return ProductAttribute::where('product_id', $productId)
            ->where('attribute_id', $attributeId)
            ->where('attribute_value_id', $valueId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    /**
     * POST /product-attributes/create
     */
    public function create(Request $request)
    {
        try {
            $validated = $request->validate([
                'product_id' => ['required', 'integer'],
              
                'attribute_id' => ['required', 'integer', 'exists:attributes,id'],
                'attribute_value_id' => ['required', 'integer', 'exists:attribute_values,id'],
                'stock' => ['nullable', 'integer', 'min:0'],
                'is_active' => ['nullable', 'boolean'],
            ]);

            if (!$this->canManage($request, Product::find($validated['product_id']))) {
                return $this->failed('You are not allowed to change this product', null, 403);
            }
            if (!AttributeValue::where('id', $validated['attribute_value_id'])->where('attribute_id', $validated['attribute_id'])->exists()) {
                return $this->failed('এই ভ্যালু এই অ্যাট্রিবিউটের নয়।', null, 422);
            }
            if ($this->duplicateExists($validated['product_id'], $validated['attribute_id'], $validated['attribute_value_id'])) {
                return $this->failed('এই ভ্যালু এই পণ্যে আগেই যোগ করা আছে — তালিকা থেকে স্টক বদলান।', null, 422);
            }

            $pa = ProductAttribute::create([
                'product_id' => $validated['product_id'],
                'attribute_id' => $validated['attribute_id'],
                'attribute_value_id' => $validated['attribute_value_id'],
                'stock' => $validated['stock'] ?? 0,
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            ]);

            return $this->success('Product attribute created successfully', $pa->load(['attribute', 'value']), 201);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function getProductAttribute($product_id)
    {
        try {
            $attributes = ProductAttribute::with(['attribute', 'value'])
                ->where('product_id', $product_id)
                ->orderBy('id')
                ->get();
            if ($attributes->isEmpty()) {
                return $this->failed('No product attributes found for this product', null, 404);
            }
            // order_count: variants used by orders keep their value (orders point at the row).
            $counts = OrderItem::whereIn('attribute_id', $attributes->pluck('id'))
                ->selectRaw('attribute_id, COUNT(*) as c')->groupBy('attribute_id')->pluck('c', 'attribute_id');
            $attributes->each(fn ($a) => $a->setAttribute('order_count', (int) ($counts[$a->id] ?? 0)));
            return $this->success('Product attributes fetched successfully', $attributes);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    /**
     * GET /product-attributes/list
     * Optional query: product_id
     */
    public function list(Request $request)
    {
        try {
            $query = ProductAttribute::with(['product', 'attribute', 'value']);

            if ($request->filled('product_id')) {
                $query->where('product_id', $request->product_id);
            }

            $perPage = (int) $request->get('per_page', 20);
            $items = $query->latest()->paginate($perPage);

            return $this->success('Product attributes fetched successfully', $items);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /product-attributes/details/{id}
     */
    public function details($id)
    {
        try {
            $pa = ProductAttribute::with(['product', 'attribute', 'value'])->find($id);
            if (!$pa) {
                return $this->failed('Product attribute not found', null, 404);
            }

            return $this->success('Product attribute fetched successfully', $pa);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PUT /product-attributes/update/{id}
     */
    public function update(Request $request, $id)
    {
        try {
            $pa = ProductAttribute::find($id);
            if (!$pa) {
                return $this->failed('Product attribute not found', null, 404);
            }

            if (!$this->canManage($request, $pa->product)) {
                return $this->failed('You are not allowed to change this product', null, 403);
            }

            $validated = $request->validate([
                'attribute_value_id' => ['nullable', 'integer'],
                'stock' => ['nullable', 'integer', 'min:0'],
                'is_active' => ['nullable', 'boolean'],
            ]);

            // Change the value (e.g. Red → Blue) within the same attribute.
            $newValueId = isset($validated['attribute_value_id']) ? (int) $validated['attribute_value_id'] : null;
            if ($newValueId && $newValueId !== (int) $pa->attribute_value_id) {
                if (!AttributeValue::where('id', $newValueId)->where('attribute_id', $pa->attribute_id)->exists()) {
                    return $this->failed('এই ভ্যালু এই অ্যাট্রিবিউটের নয়।', null, 422);
                }
                if ($used = $this->orderCount($pa->id)) {
                    return $this->failed("এই ভ্যারিয়েন্ট {$used}টি অর্ডারে আছে, তাই ভ্যালু বদলানো যাবে না — এটি বন্ধ করে নতুন ভ্যালু যোগ করুন।", ['order_count' => $used], 422);
                }
                if ($this->duplicateExists($pa->product_id, $pa->attribute_id, $newValueId, $pa->id)) {
                    return $this->failed('এই ভ্যালু এই পণ্যে আগেই যোগ করা আছে।', null, 422);
                }
                $pa->attribute_value_id = $newValueId;
            }

            if (array_key_exists('stock', $validated)) {
                $pa->stock = $validated['stock'];
            }

            if (array_key_exists('is_active', $validated)) {
                $pa->is_active = (bool) $validated['is_active'];
            }

            $pa->save();
            $pa->load(['attribute', 'value'])->setAttribute('order_count', $this->orderCount($pa->id));

            return $this->success('Product attribute updated successfully', $pa);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * DELETE /product-attributes/delete/{id}
     */
    public function delete(Request $request, $id)
    {
        try {
            $pa = ProductAttribute::find($id);
            if (!$pa) {
                return $this->failed('Product attribute not found', null, 404);
            }
            if (!$this->canManage($request, $pa->product)) {
                return $this->failed('You are not allowed to change this product', null, 403);
            }
            if ($used = $this->orderCount($pa->id)) {
                return $this->failed("এই ভ্যারিয়েন্ট {$used}টি অর্ডারে আছে, তাই মোছা যাবে না — বন্ধ (off) করে দিন।", ['order_count' => $used], 422);
            }

            $pa->delete();

            return $this->success('Product attribute deleted successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
}
