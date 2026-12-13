<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Lead;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Product command center, phase 2: potential vendors (vendor or supplier lead) + stock requirements.
class ProductSourcingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $dropshipper;
    private Vendor $current;
    private Vendor $other;
    private Lead $supplierLead;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $this->dropshipper = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->current = Vendor::create(['user_id' => User::factory()->create(['user_type' => 'vendor', 'banned' => 0])->id, 'shop_name' => 'Electric Ghor']);
        $this->other = Vendor::create(['user_id' => User::factory()->create(['user_type' => 'vendor', 'banned' => 0])->id, 'shop_name' => 'Gadget Hub']);
        $this->supplierLead = Lead::create(['name' => 'Chawkbazar Importer', 'phone' => '01711000000', 'phone_normalized' => '1711000000', 'role' => 'supplier', 'status' => 'new']);
        Lead::create(['name' => 'Some dropshipper', 'phone' => '01811000000', 'phone_normalized' => '1811000000', 'role' => 'dropshipper', 'status' => 'new']);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $this->product = Product::create([
            'name' => 'Cooker', 'slug' => 'cooker', 'vendor_id' => $this->current->id, 'category_id' => $category->id,
            'unit_price' => 1000, 'admin_price' => 1050, 'current_stock' => 120, 'low_stock_quantity' => 150,
        ]);
    }

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    private function url(string $tail = ''): string
    {
        return "/api/products/{$this->product->id}{$tail}";
    }

    public function test_sourcing_shows_current_vendor_and_candidates_exclude_it(): void
    {
        $d = $this->getJson($this->url('/sourcing'), $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame('Electric Ghor', $d['current_vendor']['name']);
        $this->assertSame([], $d['potential_vendors']);
        $this->assertTrue($d['stock']['is_low']);

        $c = $this->getJson($this->url('/sourcing/candidates'), $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame(['Gadget Hub'], array_column($c['vendors'], 'name'));
        $this->assertSame(['Chawkbazar Importer'], array_column($c['leads'], 'name'), 'only supplier leads');

        $this->assertSame([], $this->getJson($this->url('/sourcing/candidates?search=hub'), $this->h($this->admin))->json('data.leads'));
    }

    public function test_add_vendor_and_supplier_lead_update_status_and_no_duplicates(): void
    {
        $this->postJson($this->url('/potential-vendors'), ['vendor_id' => $this->other->id, 'quote_price' => 920, 'moq' => 50], $this->h($this->admin))
            ->assertCreated();
        $d = $this->postJson($this->url('/potential-vendors'), ['lead_id' => $this->supplierLead->id, 'note' => 'Sends samples on Friday'], $this->h($this->admin))
            ->assertCreated()->json('data');

        $this->assertCount(2, $d['potential_vendors']);
        $vendorRow = collect($d['potential_vendors'])->firstWhere('type', 'vendor');
        $leadRow = collect($d['potential_vendors'])->firstWhere('type', 'lead');
        $this->assertSame(920, (int) $vendorRow['quote_price']);
        $this->assertTrue($vendorRow['can_switch']);
        $this->assertFalse($leadRow['can_switch']);
        $this->assertSame('contacted', $leadRow['status']);

        // duplicates, the current vendor and non-supplier leads are refused
        $this->postJson($this->url('/potential-vendors'), ['vendor_id' => $this->other->id], $this->h($this->admin))->assertStatus(422);
        $this->postJson($this->url('/potential-vendors'), ['vendor_id' => $this->current->id], $this->h($this->admin))->assertStatus(422);
        $dsLead = Lead::where('role', 'dropshipper')->first();
        $this->postJson($this->url('/potential-vendors'), ['lead_id' => $dsLead->id], $this->h($this->admin))->assertStatus(422);
        $this->postJson($this->url('/potential-vendors'), [], $this->h($this->admin))->assertStatus(422);

        // status change → approved sorts first, note kept
        $d = $this->patchJson($this->url("/potential-vendors/{$leadRow['id']}"), ['status' => 'approved', 'quote_price' => 880], $this->h($this->admin))
            ->assertOk()->json('data');
        $this->assertSame('approved', $d['potential_vendors'][0]['status']);
        $this->assertSame('Sends samples on Friday', $d['potential_vendors'][0]['note']);
        $this->patchJson($this->url("/potential-vendors/{$leadRow['id']}"), ['status' => 'maybe'], $this->h($this->admin))->assertStatus(422);
    }

    public function test_stock_requirement_progress_supplier_and_close(): void
    {
        $pid = $this->postJson($this->url('/potential-vendors'), ['vendor_id' => $this->other->id], $this->h($this->admin))->json('data.potential_vendors.0.id');

        $d = $this->postJson($this->url('/stock-requirements'), [
            'target_qty' => 500, 'needed_by' => now('Asia/Dhaka')->subDay()->format('Y-m-d'), 'potential_vendor_id' => $pid, 'note' => 'Eid campaign',
        ], $this->h($this->admin))->assertCreated()->json('data');
        $r = $d['requirements'][0];
        $this->assertSame(380, $r['shortfall']);
        $this->assertSame(24, $r['progress']);
        $this->assertTrue($r['is_overdue']);
        $this->assertSame('Gadget Hub', $r['supplier_name']);
        $this->assertSame(1, $d['counts']['open_requirements']);

        // supplier must belong to this product
        $this->postJson($this->url('/stock-requirements'), ['target_qty' => 10, 'potential_vendor_id' => 999], $this->h($this->admin))->assertStatus(422);
        $this->postJson($this->url('/stock-requirements'), ['target_qty' => 0], $this->h($this->admin))->assertStatus(422);

        $d = $this->patchJson($this->url("/stock-requirements/{$r['id']}"), ['status' => 'done'], $this->h($this->admin))->assertOk()->json('data');
        $this->assertSame('done', $d['requirements'][0]['status']);
        $this->assertNotNull($d['requirements'][0]['closed_at']);
        $this->assertFalse($d['requirements'][0]['is_overdue']);
        $this->assertSame(0, $d['counts']['open_requirements']);

        // removing the potential vendor unlinks it from the requirement
        $d = $this->deleteJson($this->url("/potential-vendors/{$pid}"), [], $this->h($this->admin))->assertOk()->json('data');
        $this->assertNull($d['requirements'][0]['potential_vendor_id']);
        $this->deleteJson($this->url("/stock-requirements/{$r['id']}"), [], $this->h($this->admin))->assertOk()->assertJsonPath('data.requirements', []);
    }

    public function test_only_admins_and_rows_of_other_products_are_not_reachable(): void
    {
        $this->getJson($this->url('/sourcing'), $this->h($this->dropshipper))->assertStatus(403);
        $this->postJson($this->url('/potential-vendors'), ['vendor_id' => $this->other->id], $this->h($this->dropshipper))->assertStatus(403);

        $pid = $this->postJson($this->url('/potential-vendors'), ['vendor_id' => $this->other->id], $this->h($this->admin))->json('data.potential_vendors.0.id');
        $otherProduct = Product::create(['name' => 'Kettle', 'slug' => 'kettle', 'vendor_id' => $this->current->id, 'category_id' => $this->product->category_id, 'unit_price' => 500, 'admin_price' => 550]);
        $this->patchJson("/api/products/{$otherProduct->id}/potential-vendors/{$pid}", ['status' => 'approved'], $this->h($this->admin))->assertNotFound();
        $this->deleteJson("/api/products/{$otherProduct->id}/potential-vendors/{$pid}", [], $this->h($this->admin))->assertNotFound();
    }
}
