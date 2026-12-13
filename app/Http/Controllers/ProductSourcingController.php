<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Product;
use App\Models\ProductPotentialVendor as Potential;
use App\Models\ProductStockRequirement as Requirement;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product command center, phase 2 (admin product page → "ভেন্ডর ও স্টক"):
 *  - the current vendor + potential vendors (existing vendors or supplier leads) with quote, MOQ, status;
 *  - stock requirements (target quantity by a date) against current stock.
 * Switching to an approved vendor reuses the existing vendor-change tool (ProductVendorChangeController).
 */
class ProductSourcingController extends Controller
{
    /** GET /products/{id}/sourcing */
    public function show(int $id): JsonResponse
    {
        $product = Product::with('vendor.user:id,name,phone')->find($id);
        if (!$product) {
            return $this->failed('Product not found', 404);
        }

        return $this->ok('Product sourcing', $this->payload($product));
    }

    /** GET /products/{id}/sourcing/candidates?search= — vendors and supplier leads to add. */
    public function candidates(Request $request, int $id): JsonResponse
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', 404);
        }
        $search = trim((string) $request->query('search', ''));
        $taken = Potential::where('product_id', $id)->get(['vendor_id', 'lead_id']);
        $takenVendors = $taken->pluck('vendor_id')->filter()->push($product->vendor_id)->filter()->all();
        $takenLeads = $taken->pluck('lead_id')->filter()->all();

        $vendors = Vendor::with('user:id,name,phone')
            ->whereNotIn('id', $takenVendors)
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('shop_name', 'like', "%{$search}%")
                ->orWhere('owner_name', 'like', "%{$search}%")->orWhere('whatsapp', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($u) => $u->where('phone', 'like', "%{$search}%")->orWhere('name', 'like', "%{$search}%"))))
            ->orderBy('shop_name')->limit(15)->get()
            ->map(fn (Vendor $v) => ['type' => 'vendor', 'id' => $v->id, 'name' => $v->shop_name ?: $v->user?->name, 'phone' => $v->whatsapp ?: $v->user?->phone]);

        $leads = Lead::where('role', 'supplier')
            ->whereNotIn('id', $takenLeads)
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")))
            ->latest('id')->limit(15)->get()
            ->map(fn (Lead $l) => ['type' => 'lead', 'id' => $l->id, 'name' => $l->name, 'phone' => $l->phone, 'lead_status' => $l->status]);

        return $this->ok('Candidates', ['vendors' => $vendors->values(), 'leads' => $leads->values()]);
    }

    /** POST /products/{id}/potential-vendors {vendor_id | lead_id, quote_price?, moq?, status?, note?} */
    public function addPotential(Request $request, int $id): JsonResponse
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', 404);
        }
        try {
            $data = $request->validate([
                'vendor_id' => ['nullable', 'integer', 'required_without:lead_id', 'prohibits:lead_id'],
                'lead_id' => ['nullable', 'integer', 'required_without:vendor_id'],
            ] + $this->potentialRules());
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }

        if (!empty($data['vendor_id'])) {
            if (!Vendor::whereKey($data['vendor_id'])->exists()) {
                return $this->failed('Vendor not found.', 422, ['vendor_id' => ['Choose an existing vendor.']]);
            }
            if ((int) $data['vendor_id'] === (int) $product->vendor_id) {
                return $this->failed('This is already the product\'s vendor.', 422, ['vendor_id' => ['Already the current vendor.']]);
            }
            $dupe = Potential::where('product_id', $id)->where('vendor_id', $data['vendor_id'])->exists();
        } else {
            if (!Lead::whereKey($data['lead_id'])->where('role', 'supplier')->exists()) {
                return $this->failed('Supplier lead not found.', 422, ['lead_id' => ['Choose a supplier lead.']]);
            }
            $dupe = Potential::where('product_id', $id)->where('lead_id', $data['lead_id'])->exists();
        }
        if ($dupe) {
            return $this->failed('Already in this product\'s potential vendors.', 422);
        }

        Potential::create($this->potentialFields($data) + [
            'product_id' => $id,
            'vendor_id' => $data['vendor_id'] ?? null,
            'lead_id' => empty($data['vendor_id']) ? $data['lead_id'] : null,
            'status' => $data['status'] ?? 'contacted',
            'added_by' => $this->adminId($request),
        ]);

        return $this->ok('Potential vendor added', $this->payload($product->fresh('vendor.user')), 201);
    }

    /** PATCH /products/{id}/potential-vendors/{pid} {quote_price?, moq?, status?, note?} */
    public function updatePotential(Request $request, int $id, int $pid): JsonResponse
    {
        $p = Potential::where('product_id', $id)->find($pid);
        if (!$p) {
            return $this->failed('Potential vendor not found', 404);
        }
        try {
            $data = $request->validate($this->potentialRules());
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        $p->update(array_intersect_key($this->potentialFields($data), $data) + (isset($data['status']) ? ['status' => $data['status']] : []));

        return $this->ok('Potential vendor updated', $this->payload(Product::with('vendor.user:id,name,phone')->find($id)));
    }

    /** DELETE /products/{id}/potential-vendors/{pid} — also unlinks it from stock requirements. */
    public function removePotential(int $id, int $pid): JsonResponse
    {
        $p = Potential::where('product_id', $id)->find($pid);
        if (!$p) {
            return $this->failed('Potential vendor not found', 404);
        }
        Requirement::where('potential_vendor_id', $p->id)->update(['potential_vendor_id' => null]);
        $p->delete();

        return $this->ok('Potential vendor removed', $this->payload(Product::with('vendor.user:id,name,phone')->find($id)));
    }

    /** POST /products/{id}/stock-requirements {target_qty, needed_by?, potential_vendor_id?, note?} */
    public function addRequirement(Request $request, int $id): JsonResponse
    {
        $product = Product::find($id);
        if (!$product) {
            return $this->failed('Product not found', 404);
        }
        try {
            $data = $request->validate($this->requirementRules(true));
            $this->checkSupplier($id, $data);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        Requirement::create([
            'product_id' => $id,
            'target_qty' => (int) $data['target_qty'],
            'needed_by' => $data['needed_by'] ?? null,
            'potential_vendor_id' => $data['potential_vendor_id'] ?? null,
            'note' => isset($data['note']) ? trim($data['note']) : null,
            'status' => Requirement::STATUS_OPEN,
            'created_by' => $this->adminId($request),
        ]);

        return $this->ok('Stock requirement added', $this->payload($product->fresh('vendor.user')), 201);
    }

    /** PATCH /products/{id}/stock-requirements/{rid} {target_qty?, needed_by?, potential_vendor_id?, note?, status?} */
    public function updateRequirement(Request $request, int $id, int $rid): JsonResponse
    {
        $r = Requirement::where('product_id', $id)->find($rid);
        if (!$r) {
            return $this->failed('Stock requirement not found', 404);
        }
        try {
            $data = $request->validate($this->requirementRules(false) + ['status' => ['sometimes', Rule::in(Requirement::STATUSES)]]);
            $this->checkSupplier($id, $data);
        } catch (ValidationException $e) {
            return $this->invalid($e);
        }
        if (array_key_exists('note', $data)) {
            $data['note'] = $data['note'] !== null ? trim($data['note']) : null;
        }
        if (isset($data['status'])) {
            $data['closed_at'] = $data['status'] === Requirement::STATUS_OPEN ? null : ($r->closed_at ?? now());
        }
        $r->update($data);

        return $this->ok('Stock requirement updated', $this->payload(Product::with('vendor.user:id,name,phone')->find($id)));
    }

    /** DELETE /products/{id}/stock-requirements/{rid} */
    public function removeRequirement(int $id, int $rid): JsonResponse
    {
        $r = Requirement::where('product_id', $id)->find($rid);
        if (!$r) {
            return $this->failed('Stock requirement not found', 404);
        }
        $r->delete();

        return $this->ok('Stock requirement removed', $this->payload(Product::with('vendor.user:id,name,phone')->find($id)));
    }

    /* ----------------------------------------------------------------- */

    private function payload(Product $product): array
    {
        $potentials = Potential::with(['vendor.user:id,name,phone', 'lead:id,name,phone,status,page_link', 'addedBy:id,name'])
            ->where('product_id', $product->id)
            ->orderByRaw("CASE status WHEN 'approved' THEN 0 WHEN 'sample' THEN 1 WHEN 'quoted' THEN 2 WHEN 'contacted' THEN 3 ELSE 4 END")
            ->orderByDesc('id')->get();

        $requirements = Requirement::with('createdBy:id,name')->where('product_id', $product->id)
            ->orderByRaw("CASE status WHEN 'open' THEN 0 WHEN 'done' THEN 1 ELSE 2 END")->orderBy('needed_by')->orderByDesc('id')->get();

        $stock = (int) $product->current_stock;
        $v = $product->vendor;
        $names = $potentials->mapWithKeys(fn (Potential $p) => [$p->id => $this->who($p)['name']]);

        return [
            'product_id' => $product->id,
            'current_vendor' => $v ? [
                'id' => $v->id, 'name' => $v->shop_name ?: $v->user?->name, 'phone' => $v->whatsapp ?: $v->user?->phone,
                'unit_price' => (float) $product->unit_price,
            ] : null,
            'potential_vendors' => $potentials->map(fn (Potential $p) => [
                'id' => $p->id,
                'status' => $p->status,
                'quote_price' => $p->quote_price,
                'moq' => $p->moq,
                'note' => $p->note,
                'added_by' => $p->addedBy?->name,
                'created_at' => $p->created_at,
                'updated_at' => $p->updated_at,
            ] + $this->who($p))->values(),
            'stock' => [
                'current' => $stock,
                'low_stock_quantity' => $product->low_stock_quantity !== null ? (int) $product->low_stock_quantity : null,
                'is_low' => $product->low_stock_quantity !== null && $stock <= (int) $product->low_stock_quantity,
            ],
            'requirements' => $requirements->map(fn (Requirement $r) => [
                'id' => $r->id,
                'target_qty' => $r->target_qty,
                'needed_by' => $r->needed_by?->format('Y-m-d'),
                'status' => $r->status,
                'note' => $r->note,
                'potential_vendor_id' => $r->potential_vendor_id,
                'supplier_name' => $r->potential_vendor_id ? ($names[$r->potential_vendor_id] ?? null) : null,
                'shortfall' => max(0, $r->target_qty - $stock),
                'progress' => $r->target_qty > 0 ? min(100, (int) floor($stock / $r->target_qty * 100)) : 100,
                'is_overdue' => $r->status === Requirement::STATUS_OPEN && $r->needed_by !== null
                    && $r->needed_by->lt(now('Asia/Dhaka')->startOfDay()) && $stock < $r->target_qty,
                'created_by' => $r->createdBy?->name,
                'created_at' => $r->created_at,
                'closed_at' => $r->closed_at,
            ])->values(),
            'counts' => [
                'potential_vendors' => $potentials->where('status', '!=', 'rejected')->count(),
                'open_requirements' => $requirements->where('status', Requirement::STATUS_OPEN)->count(),
            ],
            'statuses' => Potential::STATUSES,
        ];
    }

    /** Who the potential vendor is: an existing vendor (can be switched to) or a supplier lead. */
    private function who(Potential $p): array
    {
        if ($p->vendor_id) {
            $v = $p->vendor;

            return ['type' => 'vendor', 'vendor_id' => $p->vendor_id, 'lead_id' => null,
                'name' => $v ? ($v->shop_name ?: $v->user?->name) : "Vendor #{$p->vendor_id} (deleted)",
                'phone' => $v ? ($v->whatsapp ?: $v->user?->phone) : null, 'can_switch' => (bool) $v];
        }
        $l = $p->lead;

        return ['type' => 'lead', 'vendor_id' => null, 'lead_id' => $p->lead_id,
            'name' => $l?->name ?? "Lead #{$p->lead_id} (deleted)", 'phone' => $l?->phone,
            'lead_status' => $l?->status, 'page_link' => $l?->page_link, 'can_switch' => false];
    }

    private function potentialRules(): array
    {
        return [
            'quote_price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'moq' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'status' => ['sometimes', Rule::in(Potential::STATUSES)],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function potentialFields(array $data): array
    {
        return [
            'quote_price' => isset($data['quote_price']) && $data['quote_price'] !== '' ? round((float) $data['quote_price'], 2) : null,
            'moq' => isset($data['moq']) && $data['moq'] !== '' ? (int) $data['moq'] : null,
            'note' => isset($data['note']) ? (trim($data['note']) ?: null) : null,
        ];
    }

    private function requirementRules(bool $creating): array
    {
        return [
            'target_qty' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1', 'max:10000000'],
            'needed_by' => ['nullable', 'date_format:Y-m-d'],
            'potential_vendor_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** The chosen supplier must be one of this product's potential vendors. */
    private function checkSupplier(int $productId, array $data): void
    {
        if (!empty($data['potential_vendor_id']) && !Potential::where('product_id', $productId)->whereKey($data['potential_vendor_id'])->exists()) {
            throw ValidationException::withMessages(['potential_vendor_id' => ['Choose one of this product\'s potential vendors.']]);
        }
    }

    private function adminId(Request $request): ?int
    {
        return ($request->attributes->get('api_user') ?? $request->user())?->id;
    }

    private function invalid(ValidationException $e): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
    }

    private function failed(string $message, int $status, ?array $errors = null): JsonResponse
    {
        return response()->json(['status' => 'failed', 'message' => $message, 'errors' => $errors], $status);
    }

    private function ok(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $message, 'data' => $data], $status);
    }
}
