<?php

namespace Tests\Feature\Tenancy;

use App\Http\Middleware\ResolveTenantContext;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class HttpTenantResolverContractTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    private User $userA;

    private User $superAdmin;

    private Order $orderA;

    private Order $orderB;

    protected function setUp(): void
    {
        parent::setUp();

        app(TenantContext::class)->clear();

        app(TenantContext::class)->runBypassed(
            'seed http tenant resolver contract fixtures',
            function (): void {
                $this->shopA = Shop::factory()->create([
                    'name' => 'HTTP Tenant A',
                    'slug' => 'http-tenant-a',
                ]);

                $this->shopB = Shop::factory()->create([
                    'name' => 'HTTP Tenant B',
                    'slug' => 'http-tenant-b',
                ]);

                $this->userA = User::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'role' => 'manager',
                    'is_super_admin' => false,
                ]);

                $this->superAdmin = User::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'role' => 'admin',
                    'is_super_admin' => true,
                ]);

                $categoryA = Category::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'name_en' => 'HTTP Category A',
                ]);

                $categoryB = Category::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'name_en' => 'HTTP Category B',
                ]);

                Product::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'category_id' => $categoryA->id,
                    'name_en' => 'HTTP Product A',
                    'price' => 10,
                ]);

                Product::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'category_id' => $categoryB->id,
                    'name_en' => 'HTTP Product B',
                    'price' => 20,
                ]);

                $this->orderA = Order::forceCreate([
                    'shop_id' => $this->shopA->id,
                    'status' => 'completed',
                    'payment_method' => 'cash',
                    'subtotal_amount' => 10,
                    'tax_amount' => 0,
                    'total_amount' => 10,
                    'paid_at' => now(),
                    'fulfilled_at' => now(),
                ]);

                $this->orderB = Order::forceCreate([
                    'shop_id' => $this->shopB->id,
                    'status' => 'completed',
                    'payment_method' => 'cash',
                    'subtotal_amount' => 20,
                    'tax_amount' => 0,
                    'total_amount' => 20,
                    'paid_at' => now(),
                    'fulfilled_at' => now(),
                ]);
            }
        );

        app(TenantContext::class)->clear();

        Route::middleware(['web', ResolveTenantContext::class])
            ->get(
                '/_tenant-contract/auth/orders/{order}',
                fn (Order $order) => response()->json([
                    'order_id' => $order->id,
                    'shop_id' => $order->shop_id,
                ])
            );

        Route::middleware(['web', ResolveTenantContext::class])
            ->get(
                '/_tenant-contract/menu/{shop:slug}',
                fn (Shop $shop) => response()->json([
                    'shop_id' => $shop->id,
                    'product_ids' => Product::query()
                        ->orderBy('id')
                        ->pluck('id')
                        ->all(),
                ])
            );

        Route::middleware(['web', ResolveTenantContext::class])
            ->get(
                '/_tenant-contract/track/{trackingToken}',
                fn (string $trackingToken) => response()->json([
                    'tenant_shop_id' => app(TenantContext::class)->shopId(),
                    'order_id' => Order::query()
                        ->where('tracking_token', $trackingToken)
                        ->value('id'),
                ])
            )
            ->whereUuid('trackingToken');

        Route::middleware(['web', ResolveTenantContext::class])
            ->get(
                '/_tenant-contract/bound-track/{order:tracking_token}',
                fn (Order $order) => response()->json([
                    'tenant_shop_id' => app(TenantContext::class)->shopId(),
                    'order_id' => $order->id,
                    'shop_id' => $order->shop_id,
                ])
            )
            ->whereUuid('order');

        Route::middleware(['web', ResolveTenantContext::class])
            ->get(
                '/_tenant-contract/no-source',
                fn () => response()->json([
                    'orders' => Order::query()->count(),
                    'products' => Product::query()->count(),
                ])
            );
    }

    public function test_authenticated_user_can_bind_its_own_order(): void
    {
        $this->actingAs($this->userA)
            ->get('/_tenant-contract/auth/orders/'.$this->orderA->id)
            ->assertOk()
            ->assertJson([
                'order_id' => $this->orderA->id,
                'shop_id' => $this->shopA->id,
            ]);
    }

    public function test_authenticated_user_cannot_bind_another_tenants_order(): void
    {
        $this->actingAs($this->userA)
            ->get('/_tenant-contract/auth/orders/'.$this->orderB->id)
            ->assertNotFound();
    }

    public function test_public_shop_route_scopes_queries_to_route_shop(): void
    {
        $response = $this
            ->get('/_tenant-contract/menu/'.$this->shopA->slug)
            ->assertOk();

        $response->assertJsonCount(1, 'product_ids');

        $this->assertSame(
            $this->shopA->id,
            $response->json('shop_id')
        );
    }

    public function test_public_tracking_token_establishes_owning_tenant(): void
    {
        $this->get(
            '/_tenant-contract/track/'.$this->orderA->tracking_token
        )
            ->assertOk()
            ->assertJson([
                'tenant_shop_id' => $this->shopA->id,
                'order_id' => $this->orderA->id,
            ]);
    }

    public function test_tracking_token_is_resolved_before_route_model_binding(): void
    {
        $this->get(
            '/_tenant-contract/bound-track/'.$this->orderB->tracking_token
        )
            ->assertOk()
            ->assertJson([
                'tenant_shop_id' => $this->shopB->id,
                'order_id' => $this->orderB->id,
                'shop_id' => $this->shopB->id,
            ]);
    }

    public function test_unknown_tracking_token_remains_fail_closed(): void
    {
        $this->get(
            '/_tenant-contract/bound-track/'.Str::uuid()
        )->assertNotFound();
    }

    public function test_request_without_trusted_tenant_source_remains_fail_closed(): void
    {
        $this->get('/_tenant-contract/no-source')
            ->assertOk()
            ->assertJson([
                'orders' => 0,
                'products' => 0,
            ]);
    }

    public function test_super_admin_is_not_implicitly_given_cross_tenant_bypass(): void
    {
        $this->actingAs($this->superAdmin)
            ->get('/_tenant-contract/no-source')
            ->assertOk()
            ->assertJson([
                'orders' => 0,
                'products' => 0,
            ]);
    }
}
