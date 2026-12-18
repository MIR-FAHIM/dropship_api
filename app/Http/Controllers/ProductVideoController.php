<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductVideo;
use App\Models\Upload;
use App\Service\ProductEditAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product videos: many per product, each a link (YouTube, Facebook ...) or an uploaded file
 * from the media library, optionally tied to one variant value.
 *
 *   GET    /products/{id}/videos
 *   POST   /products/{id}/videos
 *   PATCH  /products/{id}/videos/{videoId}
 *   DELETE /products/{id}/videos/{videoId}
 *   POST   /products/{id}/videos/reorder      { ids: [videoId, ...] }
 *
 * Admins and product managers can change any product, a vendor only their own.
 */
class ProductVideoController extends Controller
{
    private const RELATIONS = ['upload', 'thumbnail', 'attributeValue'];

    public function index(Request $request, $id)
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', null, 404);
        }

        return $this->success('Product videos', $product->videos()->with(self::RELATIONS)->get());
    }

    public function store(Request $request, $id)
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', null, 404);
        }
        if (!$this->canEdit($request, $product)) {
            return $this->failed('You are not allowed to change this product', null, 403);
        }

        try {
            $data = $this->validated($request, $product, false);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        }

        $video = DB::transaction(function () use ($request, $product, $data) {
            $isFirst = !$product->videos()->exists();
            $makePrimary = $isFirst || !empty($data['is_primary']);
            if ($makePrimary) {
                ProductVideo::where('product_id', $product->id)->update(['is_primary' => false]);
            }

            $video = ProductVideo::create(array_merge($data, [
                'product_id' => $product->id,
                'is_primary' => $makePrimary,
                'status' => $data['status'] ?? ProductVideo::STATUS_ACTIVE,
                'sort_order' => $data['sort_order'] ?? ((int) ProductVideo::where('product_id', $product->id)->max('sort_order') + 1),
                'added_by' => $this->user($request)?->id,
            ]));

            $product->syncPrimaryVideo();

            return $video;
        });

        return $this->success('Video added', $video->fresh(self::RELATIONS), 201);
    }

    public function update(Request $request, $id, $videoId)
    {
        $product = Product::find($id);
        $video = $product ? ProductVideo::where('product_id', $product->id)->find($videoId) : null;
        if (!$video) {
            return $this->failed('Video not found', null, 404);
        }
        if (!$this->canEdit($request, $product)) {
            return $this->failed('You are not allowed to change this product', null, 403);
        }

        try {
            $data = $this->validated($request, $product, true, $video);
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        }

        DB::transaction(function () use ($product, $video, $data) {
            if (!empty($data['is_primary'])) {
                ProductVideo::where('product_id', $product->id)->whereKeyNot($video->id)->update(['is_primary' => false]);
            }
            // Switching type clears the other source so a row never holds both.
            $type = $data['type'] ?? $video->type;
            if ($type === ProductVideo::TYPE_LINK) {
                $data['upload_id'] = null;
            } else {
                $data['url'] = null;
            }

            $video->fill($data)->save();
            $product->syncPrimaryVideo();
        });

        return $this->success('Video updated', $video->fresh(self::RELATIONS));
    }

    public function destroy(Request $request, $id, $videoId)
    {
        $product = Product::find($id);
        $video = $product ? ProductVideo::where('product_id', $product->id)->find($videoId) : null;
        if (!$video) {
            return $this->failed('Video not found', null, 404);
        }
        if (!$this->canEdit($request, $product)) {
            return $this->failed('You are not allowed to change this product', null, 403);
        }

        DB::transaction(function () use ($product, $video) {
            $video->delete(); // the media-library file itself is kept
            $product->syncPrimaryVideo();
        });

        return $this->success('Video deleted');
    }

    public function reorder(Request $request, $id)
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', null, 404);
        }
        if (!$this->canEdit($request, $product)) {
            return $this->failed('You are not allowed to change this product', null, 403);
        }

        try {
            $ids = $request->validate([
                'ids' => ['required', 'array', 'min:1'],
                'ids.*' => ['integer', 'distinct', Rule::exists('product_videos', 'id')->where('product_id', $product->id)],
            ])['ids'];
        } catch (ValidationException $e) {
            return $this->failed('Validation failed', $e->errors(), 422);
        }

        DB::transaction(function () use ($ids) {
            foreach (array_values($ids) as $i => $videoId) {
                ProductVideo::whereKey($videoId)->update(['sort_order' => $i]);
            }
        });

        return $this->success('Videos reordered', $product->videos()->with(self::RELATIONS)->get());
    }

    /* ------------------------------------------------------------------ */

    private function validated(Request $request, Product $product, bool $partial, ?ProductVideo $video = null): array
    {
        $type = $request->input('type', $video?->type ?? ProductVideo::TYPE_LINK);
        $req = $partial ? 'sometimes' : 'nullable';

        $data = $request->validate([
            'type' => [$req, Rule::in(ProductVideo::TYPES)],
            'url' => [
                Rule::requiredIf(fn () => $type === ProductVideo::TYPE_LINK && (!$partial || $request->has('type') || $request->has('url'))),
                'nullable', 'string', 'max:2048', 'url',
            ],
            'upload_id' => [
                Rule::requiredIf(fn () => $type === ProductVideo::TYPE_UPLOAD && (!$partial || $request->has('type') || $request->has('upload_id'))),
                'nullable', 'integer', 'exists:uploads,id',
            ],
            'thumbnail_upload_id' => ['sometimes', 'nullable', 'integer', 'exists:uploads,id'],
            'attribute_value_id' => ['sometimes', 'nullable', 'integer', 'exists:attribute_values,id'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_primary' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(ProductVideo::STATUSES)],
            'meta' => ['sometimes', 'nullable', 'array'],
        ]);

        if (!$partial || array_key_exists('type', $data)) {
            $data['type'] = $type;
        }

        $errors = [];

        if ($type === ProductVideo::TYPE_UPLOAD && !empty($data['upload_id'])) {
            $upload = Upload::find($data['upload_id']);
            $ext = strtolower((string) $upload?->extension);
            if (!str_starts_with(strtolower((string) $upload?->type), 'video/') && !in_array($ext, ProductVideo::VIDEO_EXTENSIONS, true)) {
                $errors['upload_id'] = ['The selected file is not a video (mp4, webm, mov ...).'];
            }
        }

        // A variant video must use one of this product's own variant values.
        if (!empty($data['attribute_value_id'])
            && !ProductAttribute::where('product_id', $product->id)->where('attribute_value_id', $data['attribute_value_id'])->exists()) {
            $errors['attribute_value_id'] = ['This product has no such variant.'];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        if (array_key_exists('url', $data) && $data['url'] !== null) {
            $data['url'] = trim($data['url']);
        }
        if (($data['type'] ?? $video?->type) === ProductVideo::TYPE_UPLOAD) {
            $data['provider'] = 'self';
        } elseif (array_key_exists('url', $data)) {
            $data['provider'] = ProductVideo::detectProvider($data['url']);
        }

        return $data;
    }

    private function user(Request $request)
    {
        return $request->attributes->get('api_user') ?? $request->user();
    }

    private function canEdit(Request $request, Product $product): bool
    {
        return ProductEditAccess::canEdit($this->user($request), $product->id);
    }

    private function success($message, $data = null, int $code = 200)
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $code);
    }

    private function failed($message, $errors = null, int $code = 400)
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $code);
    }
}
