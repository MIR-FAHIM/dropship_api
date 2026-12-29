<?php


namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductClicks;
use App\Models\ProductImage;
use App\Models\ProductVideo;
use App\Models\ProductCreateErrorLog;
use App\Models\PriceUpdateLog;
use App\Models\ResellerProductPage;
use App\Models\User;
use App\Service\ApiTokenService;
use App\Service\ProductEditAccess;
use App\Service\PublicShopData;
use App\Service\ProductReadinessService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller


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

    private function logProductCreateError(Request $request, \Throwable $e, string $level = 'error', ?array $requestData = null): void
    {
        try {
            ProductCreateErrorLog::create([
                'user_id' => $request->user()?->id ?? $request->input('user_id'),
                'level' => $level,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'request_data' => json_encode($requestData ?? $request->all()),
                'stack_trace' => $e->getTraceAsString(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $ignored) {
            Log::error('Failed to write product create error log', [
                'logging_error' => $ignored->getMessage(),
                'url' => $request->fullUrl(),
                'method' => $request->method(),
            ]);
        }
    }

    private function uniqueProductSlug(string $base, ?int $ignoreId = null): string
    {
        $slug = Str::slug($base) ?: 'product';
        $candidate = $slug;
        $counter = 1;

        while (
            Product::where('slug', $candidate)
                ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $candidate = $slug . '-copy-' . $counter;
            $counter++;
        }

        return $candidate;
    }

    private function uniqueProductSku(Product $product): string
    {
        $base = $product->sku
            ? Str::slug($product->sku, '-')
            : 'p' . $product->id . 'v' . ($product->vendor_id ?? '0');
        $base = $base ?: 'product-' . $product->id;
        $candidate = $base;
        $counter = 1;

        while (Product::where('sku', $candidate)->where('id', '!=', $product->id)->exists()) {
            $candidate = $base . '-copy-' . $counter;
            $counter++;
        }

        return $candidate;
    }

    private function defaultAdminPrice($unitPrice): ?float
    {
        return is_null($unitPrice) ? null : (float) ceil((float) $unitPrice * 1.05);
    }

    /**
     * POST /products/duplicate/{id}
     */
    public function duplicateProductAndCreate(Request $request, $id)
    {
        try {
            $original = Product::with(['images', 'videos', 'productAttributes', 'productDiscount'])->find($id);

            if (!$original) {
                return $this->failed('Product not found', null, 404);
            }
            if ($deny = $this->denyUnlessCanEdit($request, $original->id)) {
                return $deny;
            }

            $duplicate = DB::transaction(function () use ($original) {
                $copy = $original->replicate();
                $copy->slug = $this->uniqueProductSlug($original->slug ?: $original->name);
                $copy->sku = null;
                $copy->num_of_sale = 0;
                $copy->rating = 0;
                $copy->created_at = now();
                $copy->updated_at = now();
                $copy->save();

                $copy->sku = $this->uniqueProductSku($copy);
                $copy->save();

                foreach ($original->images as $image) {
                    $imageCopy = $image->replicate();
                    $imageCopy->product_id = $copy->id;
                    $imageCopy->created_at = now();
                    $imageCopy->updated_at = now();
                    $imageCopy->save();
                }

                foreach ($original->videos as $video) {
                    $videoCopy = $video->replicate();
                    $videoCopy->product_id = $copy->id;
                    $videoCopy->created_at = now();
                    $videoCopy->updated_at = now();
                    $videoCopy->save();
                }

                foreach ($original->productAttributes as $attribute) {
                    $attributeCopy = $attribute->replicate();
                    $attributeCopy->product_id = $copy->id;
                    $attributeCopy->created_at = now();
                    $attributeCopy->updated_at = now();
                    $attributeCopy->save();
                }

                if ($original->productDiscount) {
                    $discountCopy = $original->productDiscount->replicate();
                    $discountCopy->product_id = $copy->id;
                    $discountCopy->created_at = now();
                    $discountCopy->updated_at = now();
                    $discountCopy->save();
                }

                return $copy->load([
                    'images',
                    'primaryImage',
                    'category',
                    'subCategory',
                    'vendor',
                    'brand',
                    'productAttributes.attribute',
                    'productAttributes.value',
                    'productDiscount',
                ]);
            });

            return $this->success('Product duplicated successfully', $duplicate, 201);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /** Admins / product managers may change every product, a supplier only its own. Null = allowed. */
    private function denyUnlessCanEdit(Request $request, $productId)
    {
        return ProductEditAccess::canEdit($request->attributes->get('api_user') ?? $request->user(), $productId)
            ? null
            : $this->failed('You are not allowed to change this product', null, 403);
    }

    /**
     * POST /products/create
     * Creates product (optionally with images array)
     */
    public function createProduct(Request $request)
    {
        try {
            $user = $request->attributes->get('api_user') ?? $request->user();
            $isAdmin = ProductEditAccess::isAdmin($user);
            $ownVendorId = $isAdmin ? null : ProductEditAccess::activeVendorId($user);
            if (!$isAdmin && !$ownVendorId) {
                return $this->failed('Only admins and suppliers can add products', null, 403);
            }

            $validated = $request->validate([
                'name' => ['nullable', 'string', 'max:255'],
                'added_by' => ['nullable', 'string', 'max:255'],
                'vendor_id' => ['nullable', 'integer', 'exists:users,id'],
                'category_id' => ['nullable', 'integer', 'exists:categories,id'],
                'brand_id' => ['nullable', 'integer', 'exists:brands,id'],

                // photos may be an array of upload ids or a comma-separated string
                'photos' => ['nullable'],
                'photos.*' => ['integer', 'exists:uploads,id'],
                'thumbnail_img' => ['nullable', 'integer', 'exists:uploads,id'],

                'video_provider' => ['nullable', 'string', 'max:100'],
                'video_link' => ['nullable', 'string', 'max:2048'],
                // More than one video at create time: list of URLs.
                'video_links' => ['nullable', 'array'],
                'video_links.*' => ['nullable', 'string', 'max:2048'],
                'tags' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string'],
                'sku' => ['nullable', 'string'],

                'unit_price' => ['nullable', 'numeric', 'min:0'],
                'admin_price' => ['nullable', 'numeric', 'min:0'],
                'max_resell_price' => ['nullable', 'numeric', 'min:0'],
                'purchase_price' => ['nullable', 'numeric', 'min:0'],

                'variant_product' => ['nullable', 'boolean'],
                'attributes' => ['nullable'],
                'choice_options' => ['nullable'],
                'colors' => ['nullable'],
                'variations' => ['nullable'],

                'todays_deal' => ['nullable', 'boolean'],
                'published' => ['nullable', 'boolean'],
                'approved' => ['nullable', 'boolean'],
                'stock_visibility_state' => ['nullable', 'string', 'max:50'],
                'cash_on_delivery' => ['nullable', 'boolean'],
                'featured' => ['nullable', 'boolean'],
                'seller_featured' => ['nullable', 'boolean'],

                'current_stock' => ['nullable', 'integer', 'min:0'],
                'unit' => ['nullable', 'string', 'max:50'],
                'weight' => ['nullable', 'numeric'],
                'min_qty' => ['nullable', 'integer'],
                'low_stock_quantity' => ['nullable', 'integer'],

                'discount' => ['nullable', 'numeric'],
                'discount_type' => ['nullable', 'string', 'max:20'],
                'discount_start_date' => ['nullable', 'date'],
                'discount_end_date' => ['nullable', 'date'],

                'tax' => ['nullable', 'numeric'],
                'tax_type' => ['nullable', 'string', 'max:20'],

                'shipping_type' => ['nullable', 'string', 'max:50'],
                'shipping_cost' => ['nullable', 'numeric'],

                'is_quantity_multiplied' => ['nullable', 'boolean'],
                'est_shipping_days' => ['nullable', 'integer'],

                'meta_title' => ['nullable', 'string', 'max:255'],
                'meta_description' => ['nullable', 'string', 'max:1000'],
                'meta_img' => ['nullable', 'string', 'max:255'],

                'slug' => ['nullable', 'string', 'max:255', 'unique:products,slug'],
                'refundable' => ['nullable', 'boolean'],
                'earn_point' => ['nullable', 'integer'],
                'barcode' => ['nullable', 'string', 'max:255'],
                'digital' => ['nullable', 'boolean'],
                'auction_product' => ['nullable', 'boolean'],
                'file_name' => ['nullable', 'string', 'max:255'],
                'file_path' => ['nullable', 'string', 'max:255'],
                'external_link' => ['nullable', 'string', 'max:255'],
                'external_link_btn' => ['nullable', 'string', 'max:255'],
                'wholesale_product' => ['nullable', 'boolean'],
                'frequently_brought_selection_type' => ['nullable', 'string', 'max:50'],
            ]);

            // A supplier's product always goes to its own shop, and only an admin sets the admin price.
            if ($ownVendorId) {
                $validated['vendor_id'] = $ownVendorId;
                unset($validated['admin_price']);
            }

            // Normalize photos: accept array of ids or comma string
            $photos = null;
            if (array_key_exists('photos', $validated)) {
                if (is_array($validated['photos'])) {
                    $photos = implode(',', $validated['photos']);
                } else {
                    $photos = (string) $validated['photos'];
                }
            }

            // Generate slug from product name if not provided
            $slug = $validated['slug'] ?? null;
            if (!$slug && !empty($request->name)) {
                // Use Str::slug helper
                $slug = \Illuminate\Support\Str::slug($request->name);
            }

            $unitPrice = array_key_exists('unit_price', $validated) && !is_null($validated['unit_price'])
                ? round((float) $validated['unit_price'], 2)
                : null;
            $adminPrice = array_key_exists('admin_price', $validated) && !is_null($validated['admin_price'])
                ? (float) ceil((float) $validated['admin_price'])
                : $this->defaultAdminPrice($unitPrice);

            $productData = [
                'name' => $validated['name'] ?? null,
                'added_by' => $validated['added_by'] ?? 'admin',
                'vendor_id' => $validated['vendor_id'] ?? null,
                'category_id' => $validated['category_id'] ?? null,
                'brand_id' => $validated['brand_id'] ?? null,
                'sku' => null,
                'photos' => $photos,
                'thumbnail_img' => $validated['thumbnail_img'] ?? null,
                'video_provider' => $validated['video_provider'] ?? null,
                'video_link' => $validated['video_link'] ?? null,
                'tags' => $validated['tags'] ?? null,
                'description' => $validated['description'] ?? null,
                'unit_price' => $unitPrice,
                'admin_price' => $adminPrice,
                'max_resell_price' => $validated['max_resell_price'] ?? null,
                'purchase_price' => $validated['purchase_price'] ?? null,
                'variant_product' => !empty($validated['variant_product']) ? 1 : 0,
                'attributes' => $validated['attributes'] ?? '[]',
                'choice_options' => $validated['choice_options'] ?? null,
                'colors' => $validated['colors'] ?? null,
                'variations' => $validated['variations'] ?? null,
                'todays_deal' => !empty($validated['todays_deal']) ? 1 : 0,
                'published' => array_key_exists('published', $validated) && !is_null($validated['published'])
                    ? (int)(bool)$validated['published']
                    : 1,
                'approved' => 0,
                'stock_visibility_state' => $validated['stock_visibility_state'] ?? 'quantity',
                'cash_on_delivery' => !empty($validated['cash_on_delivery']) ? 1 : 0,
                'featured' => !empty($validated['featured']) ? 1 : 0,
                'seller_featured' => !empty($validated['seller_featured']) ? 1 : 0,
                'current_stock' => $validated['current_stock'] ?? 0,
                'unit' => $validated['unit'] ?? null,
                'weight' => $validated['weight'] ?? 0.00,
                'min_qty' => array_key_exists('min_qty', $validated) && !is_null($validated['min_qty'])
                    ? (int)$validated['min_qty']
                    : 1,
                'low_stock_quantity' => $validated['low_stock_quantity'] ?? null,
                'discount' => $validated['discount'] ?? null,
                'discount_type' => $validated['discount_type'] ?? null,
                'discount_start_date' => $validated['discount_start_date'] ?? null,
                'discount_end_date' => $validated['discount_end_date'] ?? null,
                'tax' => $validated['tax'] ?? null,
                'tax_type' => $validated['tax_type'] ?? null,
                'shipping_type' => $validated['shipping_type'] ?? 'flat_rate',
                'shipping_cost' => $validated['shipping_cost'] ?? 0.00,
                'is_quantity_multiplied' => !empty($validated['is_quantity_multiplied']) ? 1 : 0,
                'est_shipping_days' => $validated['est_shipping_days'] ?? null,
                'num_of_sale' => $validated['num_of_sale'] ?? 0,
                'meta_title' => $validated['meta_title'] ?? null,
                'meta_description' => $validated['meta_description'] ?? null,
                'meta_img' => $validated['meta_img'] ?? null,
                'pdf' => $validated['pdf'] ?? null,
                'slug' => $slug,
                'refundable' => !empty($validated['refundable']) ? 1 : 0,
                'earn_point' => $validated['earn_point'] ?? 0.00,
                'rating' => 0.00, // star is set only by admin: PATCH /products/{id}/star-rating
                'barcode' => $validated['barcode'] ?? null,
                'digital' => !empty($validated['digital']) ? 1 : 0,
                'auction_product' => !empty($validated['auction_product']) ? 1 : 0,
                'file_name' => $validated['file_name'] ?? null,
                'file_path' => $validated['file_path'] ?? null,
                'external_link' => $validated['external_link'] ?? null,
                'external_link_btn' => $validated['external_link_btn'] ?? 'Buy Now',
                'wholesale_product' => !empty($validated['wholesale_product']) ? 1 : 0,
                'frequently_brought_selection_type' => $validated['frequently_brought_selection_type'] ?? null,
            ];

            try {
                $product = Product::create($productData);

                // Auto-generate SKU: p{id}v{vendor_id}
                $product->sku = 'p' . $product->id . 'v' . ($product->vendor_id ?? '0');
                $product->save();

                $this->createVideosFromLinks($product, array_merge(
                    [$validated['video_link'] ?? null],
                    $validated['video_links'] ?? []
                ), $request);
            } catch (\Throwable $e) {
                $this->logProductCreateError($request, $e, 'error', $productData);

                return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
            }

            return $this->success('Product created successfully', $product, 201);
        } catch (ValidationException $e) {
            $this->logProductCreateError($request, $e, 'validation_error', [
                'validation_errors' => $e->errors(),
                'payload' => $request->all(),
            ]);

            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /products/images/upload/{productId}
     * Upload product images separately (store paths/urls, not multipart file yet)
     */
    public function productImageUpload(Request $request, $productId)
    {
        DB::beginTransaction();

        try {
            $product = Product::find($productId);
            if (!$product) {
                DB::rollBack();
                return $this->failed('Product not found', null, 404);
            }
            if ($deny = $this->denyUnlessCanEdit($request, $product->id)) {
                DB::rollBack();
                return $deny;
            }

            // 1) Validate multipart form-data files
            $validated = $request->validate([
                'images' => ['required', 'array', 'min:1'],

                // IMPORTANT: This must be a file, not a string
                'images.*.image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],

                'images.*.alt_text' => ['nullable', 'string', 'max:255'],
                'images.*.sort_order' => ['nullable', 'integer'],
                'images.*.is_primary' => ['nullable'], // handle manually because form-data can be "true","false","1","0"
                'images.*.status' => ['nullable', 'string', 'max:50'],
            ]);

            $created = [];

            foreach ($validated['images'] as $img) {

                // 2) Normalize is_primary from form-data reliably
                $isPrimary = false;
                if (array_key_exists('is_primary', $img)) {
                    $isPrimary = filter_var($img['is_primary'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    $isPrimary = ($isPrimary === null) ? false : $isPrimary;
                }

                // 3) If this one is primary, reset other primary flags
                if ($isPrimary) {
                    ProductImage::where('product_id', $product->id)->update(['is_primary' => false]);
                }

                // 4) Store file and save path
                // storage/app/public/products/{productId}/xxxx.webp
                $path = $img['image']->store("products/{$product->id}", 'public');

                $created[] = ProductImage::create([
                    'product_id' => $product->id,
                    'image' => $path, // store path in DB
                    'alt_text' => $img['alt_text'] ?? null,
                    'sort_order' => $img['sort_order'] ?? null,
                    'is_primary' => $isPrimary,
                    'status' => $img['status'] ?? 'active',
                ]);
            }

            DB::commit();

            $product->load(['images', 'primaryImage']);

            return $this->success('Product images uploaded successfully', [
                'product' => $product,
                'created_images' => $created,
            ], 201);
        } catch (ValidationException $e) {
            DB::rollBack();
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /products/list
     * Filters: shop_id, category_id, sub_category_id, brand_id, status, is_active, search
     */
    public function listProducts(Request $request)
    {
        try {
            $query = Product::query()->withAvg('activeReviews as review_avg', 'star_count')->with(['primaryImage', 'images', 'category',
              'subCategory', 'vendor.division',
              'vendor.district', 'brand', 'productDiscount'])
                // clicks_count: shown under the product name on the admin products list.
                ->withCount('clicks');

            if ($request->filled('vendor_id')) {
                $query->where('vendor_id', $request->vendor_id);
            }

            if ($request->filled('category_id')) {
                $query->where('category_id', $request->category_id);
            }

            if ($request->filled('sub_category_id')) {
                $query->where('sub_category_id', $request->sub_category_id);
            }

            if ($request->filled('brand_id')) {
                $query->where('brand_id', $request->brand_id);
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('is_active')) {
                $query->where('approved', (int) $request->is_active);
            }

            // Product command center (admin list): focus products only / focus products first,
            // and the content checklist's pending count per product.
            if ($request->boolean('admin_fav')) {
                $query->where('admin_fav', true);
            }
            $adminView = $request->boolean('admin_view');
            if ($adminView) {
                ProductReadinessService::withChecklistCounts($query);
            }

            if ($request->filled('search')) {
                $search = trim($request->search);
                // split into tokens so multi-word searches behave well
                $tokens = preg_split('/\s+/', $search);

                $query->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $t = "%" . $token . "%";
                        // Product code "p{id}v{vendor}" (the auto SKU) also finds the product by id,
                        // even when its SKU was customised or changed with a vendor switch.
                        $codeId = preg_match('/^p(\d+)v\d*$/i', $token, $m) ? (int) $m[1] : null;
                        $q->where(function ($qq) use ($t, $codeId) {
                            $qq->where('name', 'like', $t)
                                ->orWhere('sku', 'like', $t)
                                ->when($codeId, fn ($w) => $w->orWhere('id', $codeId))

                                ->orWhere('slug', 'like', $t)
                                ->orWhereHas('category', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                })

                                ->orWhereHas('brand', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                });
                        });
                    }
                });
            }

            $perPage = (int) $request->get('per_page', 24);
            if ($adminView) {
                $query->orderByDesc('admin_fav')->orderByDesc('admin_fav_at');
            }
            $products = $query->latest()->paginate($perPage);

            Product::flagOrderable($products->getCollection());

            if ($adminView) {
                $products->getCollection()->transform(function (Product $p) {
                    $c = ProductReadinessService::checklist($p);
                    $p->setAttribute('content_pending', $c['pending']);
                    $p->setAttribute('content_total', $c['total']);
                    $p->setAttribute('content_missing', array_values(array_map(fn ($i) => $i['key'], array_filter($c['items'], fn ($i) => !$i['done']))));

                    return $p->makeHidden(['rc_images', 'rc_facebook', 'rc_qas', 'rc_winning']);
                });
            }

            return $this->success('Products fetched successfully', $products, 200,);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function listHomeProducts(Request $request)
    {
        try {
            $query = Product::query()->withAvg('activeReviews as review_avg', 'star_count')->with([
                'primaryImage',
                'images',
                'category',
                'subCategory',
                'vendor.division',
                'vendor.district',
                'brand',
                'productDiscount'
            ])->visibleOnHome();

            if ($request->filled('vendor_id')) {
                $query->where('vendor_id', $request->vendor_id);
            }

            if ($request->filled('category_id')) {
                $categoryId = (int) $request->category_id;
                $query->where(function ($category) use ($categoryId) {
                    $category->where('category_id', $categoryId)
                        ->orWhereHas('category', fn ($child) => $child->where('parent_id', $categoryId));
                });
            }

            if ($request->filled('sub_category_id')) {
                $query->where('sub_category_id', $request->sub_category_id);
            }

            if ($request->filled('brand_id')) {
                $query->where('brand_id', $request->brand_id);
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('is_active')) {
                $query->where('approved', (int) $request->is_active);
            }

            if ($request->filled('search')) {
                $search = trim($request->search);
                // split into tokens so multi-word searches behave well
                $tokens = preg_split('/\s+/', $search);

                $query->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $t = "%" . $token . "%";
                        // Product code "p{id}v{vendor}" (the auto SKU) also finds the product by id,
                        // even when its SKU was customised or changed with a vendor switch.
                        $codeId = preg_match('/^p(\d+)v\d*$/i', $token, $m) ? (int) $m[1] : null;
                        $q->where(function ($qq) use ($t, $codeId) {
                            $qq->where('name', 'like', $t)
                                ->orWhere('sku', 'like', $t)
                                ->when($codeId, fn ($w) => $w->orWhere('id', $codeId))

                                ->orWhere('slug', 'like', $t)
                                ->orWhereHas('category', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                })

                                ->orWhereHas('brand', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                });
                        });
                    }
                });
            }

            $perPage = (int) $request->get('per_page', 24);
            $products = $query->latest()->orderByDesc('id')->paginate($perPage);

            // Prices and supplier details are shown after login only.
            if (!ApiTokenService::resolveUser($request->bearerToken())) {
                $products->through(fn (Product $product) => PublicShopData::card($product));
            }

            return $this->success('Products fetched successfully', $products, 200,);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function listFeaturedProducts(Request $request)
    {
        try {
            $query = Product::query()
                ->where('featured', 1)
                ->withAvg('activeReviews as review_avg', 'star_count')->with(['primaryImage', 'images', 'category', 'subCategory', 'vendor.division', 'vendor.district', 'brand', 'productDiscount']);

            if ($request->filled('is_active')) {
                $query->where('is_active', (int) $request->is_active);
            }

            if ($request->filled('search')) {
                $search = trim($request->search);
                // split into tokens so multi-word searches behave well
                $tokens = preg_split('/\s+/', $search);

                $query->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $t = "%" . $token . "%";
                        // Product code "p{id}v{vendor}" (the auto SKU) also finds the product by id,
                        // even when its SKU was customised or changed with a vendor switch.
                        $codeId = preg_match('/^p(\d+)v\d*$/i', $token, $m) ? (int) $m[1] : null;
                        $q->where(function ($qq) use ($t, $codeId) {
                            $qq->where('name', 'like', $t)
                                ->orWhere('sku', 'like', $t)
                                ->when($codeId, fn ($w) => $w->orWhere('id', $codeId))

                                ->orWhere('slug', 'like', $t)
                                ->orWhereHas('category', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                })

                                ->orWhereHas('brand', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                });
                        });
                    }
                });
            }

            $perPage = (int) $request->get('per_page', 24);
            $products = $query->latest()->paginate($perPage);
            Product::flagOrderable($products->getCollection());

            return $this->success('Products fetched successfully', $products, 200,);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }
    public function listTodayDealProducts(Request $request)
    {
        try {
            $query = Product::query()->withAvg('activeReviews as review_avg', 'star_count')->with(['primaryImage', 'images', 'category', 'subCategory', 'vendor.division', 'vendor.district', 'brand', 'productDiscount']);



            if ($request->filled('todays_deal')) {
                $query->where('todays_deal', $request->todays_deal);
            }

            if ($request->filled('is_active')) {
                $query->where('is_active', (int) $request->is_active);
            }

            if ($request->filled('search')) {
                $search = trim($request->search);
                // split into tokens so multi-word searches behave well
                $tokens = preg_split('/\s+/', $search);

                $query->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $t = "%" . $token . "%";
                        // Product code "p{id}v{vendor}" (the auto SKU) also finds the product by id,
                        // even when its SKU was customised or changed with a vendor switch.
                        $codeId = preg_match('/^p(\d+)v\d*$/i', $token, $m) ? (int) $m[1] : null;
                        $q->where(function ($qq) use ($t, $codeId) {
                            $qq->where('name', 'like', $t)
                                ->orWhere('sku', 'like', $t)
                                ->when($codeId, fn ($w) => $w->orWhere('id', $codeId))

                                ->orWhere('slug', 'like', $t)
                                ->orWhereHas('category', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                })

                                ->orWhereHas('brand', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                });
                        });
                    }
                });
            }

            $perPage = (int) $request->get('per_page', 24);
            $products = $query->latest()->paginate($perPage);
            Product::flagOrderable($products->getCollection());

            return $this->success('Products fetched successfully', $products, 200,);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /products/details/{id}
     */
    public function getProductDetails($id, Request $request)
    {
        try {
            $product = Product::withAvg('activeReviews as review_avg', 'star_count')->with([
                'images.image',
                'videos.upload',
                'videos.thumbnail',
                'videos.attributeValue',
                'vendor.division',
                'vendor.district',
                'primaryImage',
                'brand',
                'category',
                'subCategory',
                'averageReview',
                'shop',
                'related',
                'productAttributes.attribute',
                'productAttributes.value',
                'productDiscount',
                'productClicks',
            ])->find($id);

            if (!$product) {
                return $this->failed('Product not found', null, 404);
            }

            $viewer = ApiTokenService::resolveUser($request->bearerToken());
            ProductClicks::create([
                'product_id' => $product->id,
                'page' => $request->page ?? 'product_details',
                'clicked_by' => $viewer?->id,
                'is_guest' => false,
            ]);

            // Visitors log in to see the price: they get only what the public product page shows.
            if (!$viewer) {
                return $this->success('Product fetched successfully', PublicShopData::product($product));
            }

            // The purchase price is for admins and the product's own vendor.
            if (!ProductEditAccess::canEdit($viewer, $product->id)) {
                $product->makeHidden('purchase_price');
            }

            $resellerId = $request->input('reseller_id') ?? $request->input('user_id');
            $resellerProductPage = null;

            if ($resellerId) {
                $resellerProductPage = ResellerProductPage::with(['reseller'])
                    ->where('reseller_id', $resellerId)
                    ->where('product_id', $product->id)
                    ->first();
            }

            $product->setAttribute('reseller_product_page', $resellerProductPage);
            Product::flagOrderable([$product]);

            return $this->success('Product fetched successfully', $product);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PUT /products/update/{id}
     */
    public function updateProduct(Request $request, $id)
    {
        try {
            $product = Product::find($id);

            if (!$product) {
                return $this->failed('Product not found', null, 404);
            }

            if ($deny = $this->denyUnlessCanEdit($request, $product->id)) {
                return $deny;
            }

            // The vendor is changed only through POST /products/{id}/vendor-change, which also
            // updates the SKU and open carts and keeps a log. Here it may only stay the same.
            if ($request->filled('vendor_id') && (int) $request->input('vendor_id') !== (int) $product->vendor_id) {
                return $this->failed('Use "Change vendor" on the product page to move a product to another vendor.', [
                    'vendor_id' => ['The vendor can only be changed with the Change vendor option.'],
                ], 422);
            }

            // Normalize photos input: accept comma string or single id and convert to array

            $validated = $request->validate([
                'name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'added_by' => ['sometimes', 'nullable', 'string', 'max:255'],
                // Only the current vendor is allowed here (checked above); kept so it isn't silently dropped.
                'vendor_id' => ['sometimes', 'required', 'integer', 'exists:vendors,id'],
                'user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
                'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
                'brand_id' => ['sometimes', 'nullable', 'integer', 'exists:brands,id'],


                'thumbnail_img' => ['sometimes', 'nullable', 'integer', 'exists:uploads,id'],

                'video_provider' => ['sometimes', 'nullable', 'string', 'max:100'],
                'video_link' => ['sometimes', 'nullable', 'string', 'max:2048'],
                'tags' => ['sometimes', 'nullable', 'string', 'max:255'],
                'description' => ['sometimes', 'nullable', 'string'],
                'sku' => ['sometimes', 'nullable', 'string'],

                'unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'admin_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'max_resell_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'purchase_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],

                'variant_product' => ['sometimes', 'nullable', 'boolean'],
                'attributes' => ['sometimes', 'nullable'],
                'choice_options' => ['sometimes', 'nullable'],
                'colors' => ['sometimes', 'nullable'],
                'variations' => ['sometimes', 'nullable'],

                'todays_deal' => ['sometimes', 'nullable', 'boolean'],
                'published' => ['sometimes', 'nullable', 'boolean'],
                'approved' => ['sometimes', 'nullable', 'boolean'],
                'stock_visibility_state' => ['sometimes', 'nullable', 'boolean'],
                'cash_on_delivery' => ['sometimes', 'nullable', 'boolean'],
                'featured' => ['sometimes', 'nullable', 'boolean'],
                'seller_featured' => ['sometimes', 'nullable', 'boolean'],

                'current_stock' => ['sometimes', 'required', 'integer', 'min:0', 'max:2147483647'],
                'unit' => ['sometimes', 'nullable', 'string', 'max:50'],
                'weight' => ['sometimes', 'nullable', 'numeric'],
                'min_qty' => ['sometimes', 'nullable', 'integer'],
                'low_stock_quantity' => ['sometimes', 'nullable', 'integer'],

                'discount' => ['sometimes', 'nullable', 'numeric'],
                'discount_type' => ['sometimes', 'nullable', 'string', 'max:20'],
                'discount_start_date' => ['sometimes', 'nullable', 'date'],
                'discount_end_date' => ['sometimes', 'nullable', 'date'],

                'tax' => ['sometimes', 'nullable', 'numeric'],
                'tax_type' => ['sometimes', 'nullable', 'string', 'max:20'],

                'shipping_type' => ['sometimes', 'nullable', 'string', 'max:50'],
                'shipping_cost' => ['sometimes', 'nullable', 'numeric'],

                'is_quantity_multiplied' => ['sometimes', 'nullable', 'boolean'],
                'est_shipping_days' => ['sometimes', 'nullable', 'integer'],

                'meta_title' => ['sometimes', 'nullable', 'string', 'max:255'],
                'meta_description' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'meta_img' => ['sometimes', 'nullable', 'string', 'max:255'],

                'slug' => ['sometimes', 'nullable', 'string', 'max:255', Rule::unique('products', 'slug')->ignore($product->id)],
                'refundable' => ['sometimes', 'nullable', 'boolean'],
                'show_home' => ['sometimes', 'nullable', 'boolean'],
                'earn_point' => ['sometimes', 'nullable', 'integer'],
                'barcode' => ['sometimes', 'nullable', 'string', 'max:255'],
                'digital' => ['sometimes', 'nullable', 'boolean'],
                'auction_product' => ['sometimes', 'nullable', 'boolean'],
                'file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
                'file_path' => ['sometimes', 'nullable', 'string', 'max:255'],
                'external_link' => ['sometimes', 'nullable', 'string', 'max:255'],
                'external_link_btn' => ['sometimes', 'nullable', 'string', 'max:255'],
                'wholesale_product' => ['sometimes', 'nullable', 'boolean'],
                'frequently_brought_selection_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            ]);

            // Admin-only fields: ignored when a supplier sends them (like `rating`).
            if (!ProductEditAccess::isAdmin($request->attributes->get('api_user') ?? $request->user())) {
                unset($validated['admin_price'], $validated['show_home']);
            }

            if (array_key_exists('vendor_id', $validated)) {
                $validated['vendor_id'] = (int) $validated['vendor_id']; // the page sends "9"
            }

            if (array_key_exists('photos', $validated) && is_array($validated['photos'])) {
                $validated['photos'] = implode(',', $validated['photos']);
            }

            // Normalize boolean flags explicitly when present
            foreach (
                [
                    'variant_product',
                    'todays_deal',
                    'published',
                    'approved',
                    'cash_on_delivery',
                    'featured',
                    'seller_featured',
                    'is_quantity_multiplied',
                    'refundable',
                    'digital',
                    'auction_product',
                    'wholesale_product',
                ] as $flag
            ) {
                if (array_key_exists($flag, $validated)) {
                    $validated[$flag] = (bool) $validated[$flag];
                }
            }

            $oldUnitPrice = $product->unit_price;
            $oldAdminPrice = $product->admin_price;

            if (array_key_exists('unit_price', $validated) && !is_null($validated['unit_price'])) {
                $validated['unit_price'] = round((float) $validated['unit_price'], 2);
                $validated['admin_price'] = $this->defaultAdminPrice($validated['unit_price']);
            } elseif (array_key_exists('admin_price', $validated) && !is_null($validated['admin_price'])) {
                $validated['admin_price'] = (float) ceil((float) $validated['admin_price']);
            }

            // video_link is now kept in sync from product_videos; the old single field edits the primary link video.
            $legacyVideoLink = array_key_exists('video_link', $validated) ? $validated['video_link'] : false;
            unset($validated['video_link']);

            $product->fill($validated);
            $product->save();

            if ($legacyVideoLink !== false) {
                $this->applyLegacyVideoLink($product, $legacyVideoLink, $request);
            }

            if (array_key_exists('unit_price', $validated)) {
                $beforePrice = is_null($oldUnitPrice) ? null : (float) $oldUnitPrice;
                $newPrice = is_null($product->unit_price) ? null : (float) $product->unit_price;

                if ($beforePrice !== $newPrice) {
                    $updatedBy = $request->input('updated_by') ?? null;

                    if (!is_null($updatedBy)) {
                        PriceUpdateLog::create([
                            'product_id' => $product->id,
                            'before_price' => $beforePrice ?? 0,
                            'new_price' => $newPrice ?? 0,
                            'updated_by' => $updatedBy,
                            'status' => 'updated',
                            'note' => 'Unit price updated from product update endpoint',
                        ]);
                    }
                }
            }

            if (array_key_exists('admin_price', $validated)) {
                $beforePrice = is_null($oldAdminPrice) ? null : (float) $oldAdminPrice;
                $newPrice = is_null($product->admin_price) ? null : (float) $product->admin_price;

                if ($beforePrice !== $newPrice) {
                    $updatedBy = $request->input('updated_by') ?? null;

                    if (!is_null($updatedBy)) {
                        PriceUpdateLog::create([
                            'product_id' => $product->id,
                            'before_price' => $beforePrice ?? 0,
                            'new_price' => $newPrice ?? 0,
                            'updated_by' => $updatedBy,
                            'status' => 'updated',
                            'note' => 'Admin price updated from product update endpoint',
                        ]);
                    }
                }
            }



            return $this->success('Product updated successfully', $product);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /** Adds each non-empty URL as a link video (first one primary if the product has none yet). */
    private function createVideosFromLinks(Product $product, array $links, Request $request): void
    {
        $links = array_values(array_unique(array_filter(array_map(fn ($l) => trim((string) $l), $links))));
        if (!$links) {
            return;
        }
        $userId = ($request->attributes->get('api_user') ?? $request->user())?->id;
        $order = (int) ProductVideo::where('product_id', $product->id)->max('sort_order');

        foreach ($links as $url) {
            ProductVideo::create([
                'product_id' => $product->id,
                'type' => ProductVideo::TYPE_LINK,
                'provider' => ProductVideo::detectProvider($url),
                'url' => $url,
                'sort_order' => ++$order,
                'status' => ProductVideo::STATUS_ACTIVE,
                'added_by' => $userId,
            ]);
        }
        $product->syncPrimaryVideo();
    }

    /**
     * Old clients still send one `video_link`: it replaces the primary link video
     * (or adds one); an empty value removes the primary link video.
     */
    private function applyLegacyVideoLink(Product $product, ?string $link, Request $request): void
    {
        $link = trim((string) $link);
        $primary = $product->videos()->where('is_primary', true)->first();

        if ($link === '') {
            if ($primary && $primary->type === ProductVideo::TYPE_LINK) {
                $primary->delete();
            }
        } elseif ($primary && $primary->type === ProductVideo::TYPE_LINK) {
            $primary->update(['url' => $link, 'provider' => ProductVideo::detectProvider($link)]);
        } elseif (!$product->videos()->where('url', $link)->exists()) {
            $this->createVideosFromLinks($product, [$link], $request);
            ProductVideo::where('product_id', $product->id)->update(['is_primary' => false]);
            ProductVideo::where('product_id', $product->id)->where('url', $link)->update(['is_primary' => true]);
        }

        $product->syncPrimaryVideo();
    }

    /**
     * DELETE /products/delete/{id}
     */
    public function deleteProduct(Request $request, $id)
    {
        try {
            $product = Product::find($id);

            if (!$product) {
                return $this->failed('Product not found', null, 404);
            }
            if ($deny = $this->denyUnlessCanEdit($request, $product->id)) {
                return $deny;
            }

            // Optional: delete images too (if you want cascade behavior at app layer)
            ProductImage::where('product_id', $product->id)->delete();

            $product->delete();

            return $this->success('Product deleted successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /products/images/add/{id}
     * Adds a new image to an existing product
     */
    public function addProductImage(Request $request, $id)
    {
        try {
            $product = Product::find($id);
            if (!$product) {
                return $this->failed('Product not found', null, 404);
            }
            if ($deny = $this->denyUnlessCanEdit($request, $product->id)) {
                return $deny;
            }

            $validated = $request->validate([
                'image' => ['nullable', 'integer'],
                'alt_text' => ['nullable', 'string', 'max:255'],
                'sort_order' => ['nullable', 'integer'],
                'is_primary' => ['nullable', 'boolean'],
                'status' => ['nullable', 'string', 'max:50'],
            ]);

            // If setting as primary, unset others (optional but useful)
            if (array_key_exists('is_primary', $validated) && (bool) $validated['is_primary'] === true) {
                ProductImage::where('product_id', $product->id)->update(['is_primary' => false]);
            }

            $img = ProductImage::create([
                'product_id' => $product->id,
                'image' => $validated['image'] ?? null,
                'alt_text' => $validated['alt_text'] ?? null,
                'sort_order' => $validated['sort_order'] ?? null,
                'is_primary' => array_key_exists('is_primary', $validated) ? (bool) $validated['is_primary'] : null,
                'status' => $validated['status'] ?? null,
            ]);

            return $this->success('Product image added successfully', $img, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * DELETE /products/images/delete/{imageId}
     */
    public function deleteProductImage(Request $request, $imageId)
    {
        try {
            $img = ProductImage::find($imageId);

            if (!$img) {
                return $this->failed('Product image not found', null, 404);
            }
            if ($deny = $this->denyUnlessCanEdit($request, $img->product_id)) {
                return $deny;
            }

            $img->delete();

            return $this->success('Product image deleted successfully');
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    public function listCategoryProducts(Request $request)
    {
        try {
            $query = Product::query()->withAvg('activeReviews as review_avg', 'star_count')->with([
                'primaryImage',
                'vendor.division',
                'vendor.district',
                'images',
                'category',
                'subCategory',
                'brand',
                'productDiscount',
                'averageReview',
                      'productAttributes.attribute',
                'productAttributes.value',
            ])->where('approved', 1)->whereHas('vendor', function ($q) {
                $q->where('is_active', 1);
            });

            if ($request->filled('category_id')) {
                $categoryId = (int) $request->category_id;
                $query->where(function ($q) use ($categoryId) {
                    $q->where('category_id', $categoryId)
                        ->orWhereHas('category', function ($qc) use ($categoryId) {
                            $qc->where('parent_id', $categoryId);
                        });
                });
            }



            if ($request->filled('featured')) {
                $query->where('featured', $request->featured);
            }

            if ($request->filled('is_active')) {
                $query->where('is_active', (int) $request->is_active);
            }

            if ($request->filled('search')) {
                $search = trim($request->search);
                // split into tokens so multi-word searches behave well
                $tokens = preg_split('/\s+/', $search);

                $query->where(function ($q) use ($tokens) {
                    foreach ($tokens as $token) {
                        $t = "%" . $token . "%";
                        // Product code "p{id}v{vendor}" (the auto SKU) also finds the product by id,
                        // even when its SKU was customised or changed with a vendor switch.
                        $codeId = preg_match('/^p(\d+)v\d*$/i', $token, $m) ? (int) $m[1] : null;
                        $q->where(function ($qq) use ($t, $codeId) {
                            $qq->where('name', 'like', $t)
                                ->when($codeId, fn ($w) => $w->orWhere('id', $codeId))

                                ->orWhere('sku', 'like', $t)
                                ->orWhereHas('category', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                })

                                ->orWhereHas('brand', function ($qc) use ($t) {
                                    $qc->where('name', 'like', $t);
                                });
                        });
                    }
                });
            }

            $perPage = (int) $request->get('per_page', 24);
            $products = $query->latest()->paginate($perPage);
            Product::flagOrderable($products->getCollection());

            return $this->success('Products fetched successfully', $products, 200,);
        } catch (\Throwable $e) {
            return $this->failed('Something went wrong', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /products/approval/{id}
     * Approve or reject a product (approved = 1 or 0)
     * Request: { "approved": 1|0 } - if not provided, it will toggle the current status
     */
    public function productApproval(Request $request, $id)
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', null, 404);
        }

        // Suppliers publish / hide their own products with this switch too (supplier panel).
        if ($deny = $this->denyUnlessCanEdit($request, $product->id)) {
            return $deny;
        }

        // If approved is provided, validate and set it. Otherwise, toggle.
        if ($request->has('approved')) {
            $validated = $request->validate([
                'approved' => ['required', 'integer', Rule::in([1, 0])],
            ]);
            $product->approved = $validated['approved'];
        } else {
            $product->approved = ($product->approved == 1) ? 0 : 1;
        }
        $product->save();

        return $this->success('Product approval status updated', $product);
    }

    /**
     * PATCH /products/{id}/star-rating (admin, product manager)
     * Sets the star shown to sellers on product cards and details.
     * rating: 5, 4, 3, 2, 1 (1 = low-budget product), or 0 to go back to automatic
     * (average of reviews, otherwise 4 stars).
     */
    /** GET /products/{id}/focus (admin) — focus pin + content checklist for the product details page. */
    public function focusStatus($id)
    {
        $product = ProductReadinessService::withChecklistCounts(Product::query())->find($id);
        if (!$product) {
            return $this->failed('Product not found', null, 404);
        }

        return $this->success('Product focus status', $this->focusPayload($product));
    }

    /** PATCH /products/{id}/admin-fav (admin) {admin_fav: bool} — pin / unpin as a focus product. */
    public function setAdminFav(Request $request, $id)
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', null, 404);
        }
        $validated = $request->validate(['admin_fav' => ['required', 'boolean']]);
        $on = (bool) $validated['admin_fav'];
        $admin = $request->attributes->get('api_user') ?? $request->user();

        // Not mass-assignable: only this endpoint changes the pin.
        $product->forceFill([
            'admin_fav' => $on,
            'admin_fav_at' => $on ? now() : null,
            'admin_fav_by' => $on ? $admin?->id : null,
        ])->saveQuietly(); // no price / Meta side effects from Product::updated

        $product = ProductReadinessService::withChecklistCounts(Product::query())->find($product->id);

        return $this->success($on ? 'Pinned as a focus product' : 'Removed from focus products', $this->focusPayload($product));
    }

    private function focusPayload(Product $product): array
    {
        $by = $product->admin_fav_by ? User::select('id', 'name')->find($product->admin_fav_by) : null;
        $checklist = ProductReadinessService::checklist($product);

        return [
            'id' => $product->id,
            'admin_fav' => (bool) $product->admin_fav,
            'admin_fav_at' => $product->admin_fav_at,
            'admin_fav_by' => $by ? ['id' => $by->id, 'name' => $by->name] : null,
            'checklist' => $checklist,
            'readiness' => ProductReadinessService::score($product, $checklist),
        ];
    }

    public function setStarRating(Request $request, $id)
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', null, 404);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', Rule::in([0, 1, 2, 3, 4, 5])],
        ]);

        $product->rating = $validated['rating'];
        $product->save();

        $product = Product::withAvg('activeReviews as review_avg', 'star_count')->find($product->id);

        return $this->success('Product star updated', [
            'id' => $product->id,
            'rating' => (int) $product->rating,
            'star_rating' => $product->star_rating,
            'star_rating_source' => $product->star_rating_source,
        ]);
    }
}
