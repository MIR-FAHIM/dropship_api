<?php

namespace Tests\Feature;

use App\Models\PartnerStore;
use App\Models\User;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

// Admin → Ecommerce Domains: connected client domains, read from the store API.
class AdminEcommerceStoreTest extends TestCase
{
    use RefreshDatabase;

    private function h(User $u): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($u, ['basic'])['plain'], 'Accept' => 'application/json'];
    }

    public function test_admin_sees_connected_domains_with_owner_and_no_secrets(): void
    {
        config(['services.store_api.url' => 'https://store-api.test/api', 'services.store_api.provision_secret' => 'prov-secret']);
        $admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        $owner = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0, 'business_name' => 'JashoreBro']);
        PartnerStore::create(['user_id' => $owner->id, 'store_name' => 'JB', 'api_key' => 'rb_live_pk_abcd1234', 'api_secret' => 's']);

        Http::fake(['store-api.test/*' => Http::response(['status' => 'success', 'data' => [[
            'id' => 1, 'domain' => 'jashorebro.com', 'store_name' => 'JashoreBro', 'is_active' => true,
            'rb_api_key' => 'rb_live_pk_abcd1234', 'rb_api_secret' => 'should-not-leak',
            'products_count' => 56, 'orders_count' => 1, 'default_markup_amount' => 350, 'default_markup_type' => 'fixed',
        ]]])]);

        $res = $this->getJson('/api/admin/ecommerce-stores', $this->h($admin))->assertOk();
        $store = $res->json('data.stores.0');
        $this->assertSame('jashorebro.com', $store['domain']);
        $this->assertSame(56, $store['products_count']);
        $this->assertSame('…1234', $store['partner_key_hint']);
        $this->assertSame($owner->id, $store['owner']['id']);
        $this->assertTrue($res->json('data.secret_configured'));
        $this->assertStringNotContainsString('should-not-leak', $res->getContent());
        $this->assertStringNotContainsString('rb_live_pk_abcd1234', $res->getContent());
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Provision-Secret', 'prov-secret'));
    }

    public function test_store_api_errors_are_explained_and_non_admins_are_blocked(): void
    {
        config(['services.store_api.url' => 'https://store-api.test/api']);
        $admin = User::factory()->create(['user_type' => 'admin', 'role' => 'admin', 'banned' => 0]);
        Http::fake(['store-api.test/*' => Http::response(['status' => 'failed'], 401)]);
        $this->getJson('/api/admin/ecommerce-stores', $this->h($admin))->assertStatus(502)
            ->assertJsonPath('message', 'The store API refused the request: STORE_API_PROVISION_SECRET does not match its PROVISION_SECRET.');

        $d = User::factory()->create(['user_type' => 'dropshipper', 'banned' => 0]);
        $this->getJson('/api/admin/ecommerce-stores', $this->h($d))->assertForbidden();
    }
}
