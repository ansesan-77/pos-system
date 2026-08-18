<?php

namespace Tests\Feature\Tenancy;

use App\Livewire\Concerns\AuthorizesRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

final class LivewireTenantBoundaryProbe extends Component
{
    use AuthorizesRole;

    public ?int $observedTenantShopId = null;

    public bool $observedBypassed = true;

    public int $visibleProducts = -1;

    protected function allowedRoles(): array
    {
        return ['server', 'admin'];
    }

    protected function requiresActiveSubscribedShop(): bool
    {
        return false;
    }

    public function capture(): void
    {
        $context = app(TenantContext::class);

        $this->observedTenantShopId = $context->shopId();
        $this->observedBypassed = $context->isBypassed();
        $this->visibleProducts = Product::query()->count();
    }

    public function render()
    {
        return <<<'HTML'
            <div>livewire-tenant-boundary-probe</div>
        HTML;
    }
}

class LivewireTenantBoundaryContractTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $context;

    private Shop $shopA;

    private Shop $shopB;

    private User $userA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(TenantContext::class);
        $this->context->clear();

        $this->context->runBypassed(
            'seed livewire tenant boundary fixtures',
            function (): void {
                $this->shopA = Shop::factory()->create([
                    'name' => 'Livewire Tenant A',
                    'slug' => 'livewire-tenant-a',
                ]);

                $this->shopB = Shop::factory()->create([
                    'name' => 'Livewire Tenant B',
                    'slug' => 'livewire-tenant-b',
                ]);

                $categoryA = Category::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'name_en' => 'Category A',
                ]);

                $categoryB = Category::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'name_en' => 'Category B',
                ]);

                Product::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'category_id' => $categoryA->id,
                    'name_en' => 'Product A',
                ]);

                Product::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'category_id' => $categoryB->id,
                    'name_en' => 'Product B',
                ]);

                $this->userA = User::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'role' => 'server',
                    'is_super_admin' => false,
                ]);
            }
        );

        $this->context->clear();
    }

    public function test_authenticated_livewire_user_establishes_its_tenant(): void
    {
        $this->assertFalse($this->context->hasTenant());

        Livewire::actingAs($this->userA)
            ->test(LivewireTenantBoundaryProbe::class)
            ->call('capture')
            ->assertSet(
                'observedTenantShopId',
                $this->shopA->id
            )
            ->assertSet('observedBypassed', false)
            ->assertSet('visibleProducts', 1);
    }

    public function test_livewire_reestablishes_tenant_on_each_hydration(): void
    {
        /*
         * Simulate the initial HTTP request already establishing the tenant.
         */
        $this->context->setShopId($this->shopA->id);

        $component = Livewire::actingAs($this->userA)
            ->test(LivewireTenantBoundaryProbe::class)
            ->call('capture')
            ->assertSet(
                'observedTenantShopId',
                $this->shopA->id
            )
            ->assertSet('visibleProducts', 1);

        /*
         * A Livewire update is a new lifecycle boundary.
         * TenantContext must not depend on state left by the previous one.
         */
        $this->context->clear();

        $component
            ->call('capture')
            ->assertSet(
                'observedTenantShopId',
                $this->shopA->id
            )
            ->assertSet('observedBypassed', false)
            ->assertSet('visibleProducts', 1);
    }

    public function test_super_admin_does_not_receive_implicit_tenant_or_bypass(): void
    {
        $superAdmin = User::factory()->create([
            'shop_id' => $this->shopA->id,
            'role' => 'admin',
            'is_super_admin' => true,
        ]);

        $this->context->clear();

        Livewire::actingAs($superAdmin)
            ->test(LivewireTenantBoundaryProbe::class)
            ->call('capture')
            ->assertSet('observedTenantShopId', null)
            ->assertSet('observedBypassed', false)
            ->assertSet('visibleProducts', 0);
    }
}
