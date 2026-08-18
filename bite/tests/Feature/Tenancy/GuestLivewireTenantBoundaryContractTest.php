<?php

namespace Tests\Feature\Tenancy;

use App\Livewire\GuestMenu;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class GuestLivewireTenantBoundaryContractTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $context;

    private Shop $shopA;

    private Shop $shopB;

    private Product $productA;

    private Product $productB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(TenantContext::class);
        $this->context->clear();

        $this->context->runBypassed(
            'seed public livewire tenant fixtures',
            function (): void {
                $this->shopA = Shop::create([
                    'name' => 'Guest Tenant A',
                    'slug' => 'guest-tenant-a',
                ]);

                $this->shopB = Shop::create([
                    'name' => 'Guest Tenant B',
                    'slug' => 'guest-tenant-b',
                ]);

                $categoryA = Category::create([
                    'shop_id' => $this->shopA->id,
                    'name_en' => 'Coffee A',
                ]);

                $categoryB = Category::create([
                    'shop_id' => $this->shopB->id,
                    'name_en' => 'Coffee B',
                ]);

                $this->productA = Product::forceCreate([
                    'shop_id' => $this->shopA->id,
                    'category_id' => $categoryA->id,
                    'name_en' => 'Latte Tenant A',
                    'price' => 4.500,
                    'is_available' => true,
                    'is_visible' => true,
                ]);

                $this->productB = Product::forceCreate([
                    'shop_id' => $this->shopB->id,
                    'category_id' => $categoryB->id,
                    'name_en' => 'Latte Tenant B',
                    'price' => 5.500,
                    'is_available' => true,
                    'is_visible' => true,
                ]);
            }
        );

        $this->context->clear();
    }

    public function test_guest_menu_establishes_tenant_from_explicit_shop_on_initial_mount(): void
    {
        $this->assertFalse($this->context->hasTenant());

        Livewire::test(
            GuestMenu::class,
            ['shop' => $this->shopA]
        )
            ->assertSee('Coffee A')
            ->assertSee('Latte Tenant A')
            ->assertDontSee('Latte Tenant B');
    }

    public function test_guest_menu_reestablishes_shop_tenant_on_livewire_hydration(): void
    {
        /*
         * Initial page request already had a trusted route Shop.
         */
        $component = $this->context->runForShop(
            $this->shopA->id,
            fn () => Livewire::test(
                GuestMenu::class,
                ['shop' => $this->shopA]
            )->assertSee('Latte Tenant A')
        );

        /*
         * Simulate a later /livewire/update request. The original route
         * middleware is no longer the source of tenant context.
         */
        $this->context->clear();

        $component->call(
            'addToCart',
            $this->productA->id
        );

        $cart = $component->get('cart');
        $key = $this->productA->id.'-plain';

        $this->assertSame(
            $this->productA->id,
            $cart[$key]['id'] ?? null
        );

        $this->assertArrayNotHasKey(
            $this->productB->id.'-plain',
            $cart
        );
    }

    public function test_guest_menu_narrows_platform_bypass_to_explicit_shop_during_queries(): void
    {
        $observed = [];

        DB::listen(
            function (QueryExecuted $query) use (&$observed): void {
                if (! str_contains(
                    strtolower($query->sql),
                    'products'
                )) {
                    return;
                }

                $context = app(TenantContext::class);

                $observed[] = [
                    'shop_id' => $context->shopId(),
                    'bypassed' => $context->isBypassed(),
                ];
            }
        );

        $this->context->runBypassed(
            'platform renders explicit public restaurant menu',
            fn () => Livewire::test(
                GuestMenu::class,
                ['shop' => $this->shopA]
            )->assertSee('Latte Tenant A')
        );

        $this->assertNotEmpty(
            $observed,
            'Expected at least one Product query during GuestMenu render.'
        );

        $narrowed = collect($observed)->contains(
            fn (array $state): bool => $state['shop_id'] === $this->shopA->id
                && $state['bypassed'] === false
        );

        $this->assertTrue(
            $narrowed,
            'GuestMenu must narrow execution to its explicit Shop.'
        );

        $this->assertFalse($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());
    }
}
