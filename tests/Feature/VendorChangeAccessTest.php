<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vendor;
use App\Service\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** A supplier account can only be changed by that supplier or an admin, and only an admin can switch it off or remove it. */
class VendorChangeAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $supplier;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = $this->user('vendor');
        $this->supplier->forceFill(['email' => 'supplier@example.test', 'password' => Hash::make('original-pass')])->save();
        $this->vendor = Vendor::create([
            'user_id' => $this->supplier->id, 'shop_name' => 'Supplier Shop', 'is_active' => true, 'has_own_delivery_account' => false,
        ]);
    }

    private function user(string $type, int $banned = 0): User
    {
        return User::factory()->create(['user_type' => $type, 'role' => $type, 'banned' => $banned]);
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer ' . ApiTokenService::create($user, ['basic'])['plain']];
    }

    private function requests(): array
    {
        return [
            ['PUT', "/api/vendors/update/{$this->vendor->id}", ['email' => 'thief@example.test', 'password' => 'stolen-pass', 'shop_name' => 'Stolen', 'has_own_delivery_account' => true]],
            ['PATCH', "/api/vendors/is-active/{$this->vendor->id}", ['is_active' => false]],
            ['DELETE', "/api/vendors/remove/{$this->vendor->id}", []],
        ];
    }

    private function assertSupplierUntouched(string $who): void
    {
        $user = $this->supplier->fresh();
        $vendor = $this->vendor->fresh();
        $this->assertNotNull($vendor, "{$who} removed the supplier");
        $this->assertSame('supplier@example.test', $user->email, $who);
        $this->assertTrue(Hash::check('original-pass', $user->password), "{$who} changed the password");
        $this->assertSame(0, (int) $user->banned, $who);
        $this->assertSame('Supplier Shop', $vendor->shop_name, $who);
        $this->assertTrue($vendor->is_active, $who);
        $this->assertFalse($vendor->has_own_delivery_account, $who);
    }

    public function test_guests_and_other_accounts_can_not_change_a_supplier(): void
    {
        foreach ($this->requests() as [$method, $url, $data]) {
            $this->json($method, $url, $data)->assertUnauthorized();
        }
        $this->assertSupplierUntouched('guest');

        $others = ['dropshipper' => 0, 'vendor' => 0, 'customer' => 0, 'product manager' => 0, 'admin' => 1]; // the last one: a banned admin
        foreach ($others as $type => $banned) {
            $headers = $this->auth($this->user($type, $banned));
            foreach ($this->requests() as [$method, $url, $data]) {
                $this->json($method, $url, $data, $headers)->assertForbidden();
            }
            $this->assertSupplierUntouched($type);
        }
    }

    public function test_a_supplier_edits_its_own_shop_but_not_the_admin_switches(): void
    {
        $headers = $this->auth($this->supplier);
        $url = "/api/vendors/update/{$this->vendor->id}";

        $this->putJson($url, ['shop_name' => 'New Name', 'whatsapp' => '01700000000', 'phone' => '01800000000'], $headers)->assertOk();
        $this->assertSame('New Name', $this->vendor->fresh()->shop_name);
        $this->assertSame('01800000000', $this->supplier->fresh()->phone);

        // Whose courier account is used decides who gets the COD money: admin only.
        $this->putJson($url, ['shop_name' => 'Other', 'has_own_delivery_account' => true], $headers)->assertForbidden();
        $this->assertFalse($this->vendor->fresh()->has_own_delivery_account);
        $this->assertSame('New Name', $this->vendor->fresh()->shop_name);
        // Sending the value it already has (a full form) is fine.
        $this->putJson($url, ['shop_name' => 'Full Form', 'has_own_delivery_account' => false], $headers)->assertOk();

        $this->patchJson("/api/vendors/is-active/{$this->vendor->id}", ['is_active' => false], $headers)->assertForbidden();
        $this->deleteJson("/api/vendors/remove/{$this->vendor->id}", [], $headers)->assertForbidden();
        $this->assertTrue($this->vendor->fresh()->is_active);
    }

    public function test_a_switched_off_supplier_can_not_edit_or_switch_itself_back_on(): void
    {
        $this->vendor->update(['is_active' => false]);
        $this->supplier->forceFill(['banned' => 1])->save();
        $headers = $this->auth($this->supplier);

        $this->putJson("/api/vendors/update/{$this->vendor->id}", ['shop_name' => 'X'], $headers)->assertForbidden();
        $this->patchJson("/api/vendors/is-active/{$this->vendor->id}", ['is_active' => true], $headers)->assertForbidden();
        $this->assertSame(1, (int) $this->supplier->fresh()->banned);
    }

    public function test_admins_keep_every_supplier_action(): void
    {
        foreach (['admin', 'superadmin'] as $type) {
            $headers = $this->auth($this->user($type));
            $this->putJson("/api/vendors/update/{$this->vendor->id}", ['has_own_delivery_account' => true, 'shop_name' => "By {$type}"], $headers)->assertOk();
            $this->assertTrue($this->vendor->fresh()->has_own_delivery_account);
            $this->assertSame("By {$type}", $this->vendor->fresh()->shop_name);

            $this->patchJson("/api/vendors/is-active/{$this->vendor->id}", ['is_active' => 0], $headers)->assertOk();
            $this->assertSame(1, (int) $this->supplier->fresh()->banned);
            $this->patchJson("/api/vendors/is-active/{$this->vendor->id}", ['is_active' => 1], $headers)->assertOk();
            $this->assertSame(0, (int) $this->supplier->fresh()->banned);
        }

        $this->deleteJson("/api/vendors/remove/{$this->vendor->id}", [], $this->auth($this->user('admin')))->assertOk();
        $this->assertNull($this->vendor->fresh());
    }
}
