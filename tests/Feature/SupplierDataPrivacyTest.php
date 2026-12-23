<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\DeliveryCompany;
use App\Models\Product;
use App\Models\RelatedProduct;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCarryBeeCredintial;
use App\Service\ApiTokenService;
use App\Service\CarrybeeCredentialResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Courier login keys, supplier contacts and base prices stay behind the right login. */
class SupplierDataPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['cb-client-id', 'cb-client-secret', 'cb-client-context', 'dc-api-key', 'dc-secret-key', 'dc-context'];
    private const CONTACTS = ['supplier@private.test', '01999000111', 'Supplier Home Road', '01888000222', 'Contact Person Name'];

    private User $supplier;
    private User $admin;
    private Vendor $vendor;
    private Product $product;
    private VendorCarryBeeCredintial $credential;
    private DeliveryCompany $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->user('admin');
        $this->supplier = $this->user('vendor');
        $this->supplier->forceFill(['email' => 'supplier@private.test', 'phone' => '01999000111', 'address' => 'Supplier Home Road'])->save();
        $this->vendor = Vendor::create([
            'user_id' => $this->supplier->id, 'shop_name' => 'Supplier Shop', 'whatsapp' => '01888000222',
            'contact_person' => 'Contact Person Name', 'is_active' => true, 'has_own_delivery_account' => true,
        ]);
        // The vendor list reads the account by vendors.id.
        $this->credential = VendorCarryBeeCredintial::create([
            'vendor_id' => $this->vendor->id, 'client_id' => 'cb-client-id', 'client_secret' => 'cb-client-secret',
            'client_context' => 'cb-client-context', 'is_active' => true,
        ]);
        $this->company = DeliveryCompany::create([
            'company_name' => 'CarryBee', 'api_key' => 'dc-api-key', 'secret_key' => 'dc-secret-key', 'client_context' => 'dc-context', 'is_active' => true,
        ]);
        $category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen', 'commision_rate' => 9]);
        $make = fn (string $name) => Product::create([
            'name' => $name, 'slug' => strtolower($name), 'description' => "{$name} text", 'vendor_id' => $this->vendor->id, 'category_id' => $category->id,
            'unit_price' => 1000, 'admin_price' => 1050, 'max_resell_price' => 2000, 'purchase_price' => 7777.77, 'approved' => 1, 'show_home' => 1,
        ]);
        $this->product = $make('Cooker');
        RelatedProduct::create(['product_id' => $this->product->id, 'related_product_id' => $make('Kettle')->id, 'priority' => 1, 'status' => 1]);
    }

    private function user(string $type): User
    {
        return User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => 0]);
    }

    private function auth(?User $user): array
    {
        return $user ? ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']] : [];
    }

    private function assertLacks(array $needles, string $body, string $where): void
    {
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $body, $where);
        }
    }

    public function test_the_supplier_list_never_holds_courier_keys_for_anyone(): void
    {
        foreach ([null, $this->user('dropshipper'), $this->supplier, $this->admin] as $viewer) {
            foreach (['/api/vendors/list', '/api/public/vendors/list', "/api/vendors/profile/{$this->vendor->id}"] as $url) {
                $this->assertLacks(self::KEYS, $this->getJson($url, $this->auth($viewer))->assertOk()->getContent(), $url);
            }
        }
    }

    public function test_only_admins_and_the_supplier_see_supplier_contacts(): void
    {
        $profile = "/api/vendors/profile/{$this->vendor->id}";
        foreach ([null, $this->user('dropshipper'), $this->user('vendor')] as $viewer) {
            foreach (['/api/vendors/list', '/api/public/vendors/list', $profile] as $url) {
                $body = $this->getJson($url, $this->auth($viewer))->assertOk()->getContent();
                $this->assertLacks([...self::CONTACTS, 'carry_bee_info'], $body, $url);
                $this->assertStringContainsString('Supplier Shop', $body);
            }
        }

        // Admin pages need the contacts and whether a CarryBee account is connected.
        foreach ([$this->admin, $this->user('product manager')] as $viewer) {
            $this->getJson('/api/vendors/list', $this->auth($viewer))->assertOk()
                ->assertJsonPath('data.0.whatsapp', '01888000222')
                ->assertJsonPath('data.0.user.phone', '01999000111')
                ->assertJsonPath('data.0.total_products', 2)
                ->assertJsonPath('data.0.carry_bee_info.id', $this->credential->id);
        }
        foreach ([$this->admin, $this->supplier] as $viewer) {
            $this->getJson($profile, $this->auth($viewer))->assertOk()
                ->assertJsonPath('data.has_own_delivery_account', true)
                ->assertJsonPath('data.user.email', 'supplier@private.test');
        }
    }

    public function test_only_admins_reach_the_courier_keys(): void
    {
        $requests = [
            ['GET', '/api/vendor-carrybee-credentials/list'],
            ['GET', "/api/vendor-carrybee-credentials/{$this->credential->id}"],
            ['PUT', "/api/vendor-carrybee-credentials/update/{$this->credential->id}"],
            ['DELETE', "/api/vendor-carrybee-credentials/delete/{$this->credential->id}"],
            ['POST', '/api/vendor-carrybee-credentials/add'],
            ['GET', '/api/delivery-companies/list'],
            ['PUT', "/api/delivery-companies/update/{$this->company->id}"],
            ['POST', '/api/delivery-companies/add'],
        ];
        foreach ($requests as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
            foreach (['dropshipper', 'vendor', 'product manager'] as $type) {
                $this->json($method, $url, ['client_secret' => 'stolen', 'company_name' => 'x'], $this->auth($this->user($type)))->assertForbidden();
            }
        }
        $this->assertSame('cb-client-secret', $this->credential->fresh()->client_secret);

        // The admin forms are filled from these replies.
        $admin = $this->auth($this->admin);
        $this->getJson("/api/vendor-carrybee-credentials/list?vendor_id={$this->vendor->id}", $admin)->assertOk()
            ->assertJsonPath('data.0.client_id', 'cb-client-id')->assertJsonPath('data.0.client_secret', 'cb-client-secret');
        $this->putJson("/api/vendor-carrybee-credentials/update/{$this->credential->id}", ['client_secret' => 'rotated'], $admin)->assertOk()
            ->assertJsonPath('data.client_secret', 'rotated');
        $this->getJson('/api/delivery-companies/list', $admin)->assertOk()
            ->assertJsonPath('data.data.0.api_key', 'dc-api-key')->assertJsonPath('data.data.0.client_context', 'dc-context');
    }

    public function test_the_courier_still_connects_with_the_hidden_keys(): void
    {
        $this->assertNotNull(app(CarrybeeCredentialResolver::class)->forVendor($this->vendor->id)['service']);
        $this->assertNotNull(app(CarrybeeCredentialResolver::class)->forVendor()['service']);
    }

    public function test_the_supplier_report_is_for_the_supplier_and_admins(): void
    {
        foreach (["/api/vendors/dashboard/report/{$this->vendor->id}", "/api/public/vendors/dashboard/report/{$this->vendor->id}"] as $url) {
            foreach ([null, $this->user('dropshipper'), $this->user('vendor')] as $viewer) {
                $this->assertLacks(self::CONTACTS, $this->getJson($url, $this->auth($viewer))->assertForbidden()->getContent(), $url);
            }
            $this->getJson($url, $this->auth($this->supplier))->assertOk()->assertJsonPath('data.vendor.id', $this->vendor->id);
            $this->getJson($url, $this->auth($this->admin))->assertOk();
        }
    }

    public function test_product_lists_show_prices_only_after_login(): void
    {
        $lists = [
            '/api/products/list-home-product' => 'data.data',
            "/api/vendors/products/{$this->vendor->id}" => 'data.data',
            "/api/related-products/list/{$this->product->id}" => 'items',
        ];
        foreach ($lists as $url => $path) {
            $guest = $this->getJson($url)->assertOk();
            $this->assertLacks(['"unit_price"', '"admin_price"', '"max_resell_price"', '"purchase_price"', '"commision_rate"', '"vendor"', ...self::CONTACTS, ...self::KEYS], $guest->getContent(), $url);
            $row = $guest->json($path)[0];
            $row = $row['related_product'] ?? $row;
            $this->assertSame('Kettle', $row['name']);
            $this->assertSame('Kettle text', $row['description']);
            $this->assertSame('Kitchen', $row['category']['name']);
            $this->assertNotEmpty($row['updated_at']);

            $row = $this->getJson($url, $this->auth($this->user('dropshipper')))->assertOk()->json($path)[0];
            $row = $row['related_product'] ?? $row;
            $this->assertEquals(1050, $row['admin_price'], $url);
        }

        $this->getJson('/api/products/list-home-product?per_page=1')->assertJsonPath('data.last_page', 2)->assertJsonCount(1, 'data.data');

        $url = "/api/vendors/products/{$this->vendor->id}";
        $this->assertArrayNotHasKey('purchase_price', $this->getJson($url, $this->auth($this->user('dropshipper')))->json('data.data.0'));
        $this->assertEquals(7777.77, $this->getJson($url, $this->auth($this->supplier))->json('data.data.0.purchase_price'));
    }
}
