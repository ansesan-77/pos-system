<?php

namespace Tests\Feature\Tenancy;

use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shop;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantOwnedModelScopeContractTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $context;

    private Shop $shopA;

    private Shop $shopB;

    private int $orderAId;

    private int $orderBId;

    private int $productAId;

    private int $productBId;

    private int $paymentAId;

    private int $paymentBId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(TenantContext::class);
        $this->context->clear();

        /*
         * Fixtures are deliberately created inside an explicit platform bypass.
         * This keeps the test valid after fail-closed model behavior exists and
         * avoids making fixture creation depend on the tenant being tested.
         */
        $this->context->runBypassed(
            'seed tenant model scope contract fixtures',
            function (): void {
                $this->shopA = Shop::factory()->create([
                    'name' => 'Tenant A',
                    'slug' => 'tenant-a',
                ]);

                $this->shopB = Shop::factory()->create([
                    'name' => 'Tenant B',
                    'slug' => 'tenant-b',
                ]);

                $categoryA = Category::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'name_en' => 'Category A',
                ]);

                $categoryB = Category::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'name_en' => 'Category B',
                ]);

                $productA = Product::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'category_id' => $categoryA->id,
                    'name_en' => 'Product A',
                    'price' => 10,
                ]);

                $productB = Product::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'category_id' => $categoryB->id,
                    'name_en' => 'Product B',
                    'price' => 20,
                ]);

                $orderA = Order::forceCreate([
                    'shop_id' => $this->shopA->id,
                    'status' => 'completed',
                    'payment_method' => 'cash',
                    'subtotal_amount' => 10,
                    'tax_amount' => 0,
                    'total_amount' => 10,
                    'paid_at' => now(),
                    'fulfilled_at' => now(),
                ]);

                $orderB = Order::forceCreate([
                    'shop_id' => $this->shopB->id,
                    'status' => 'completed',
                    'payment_method' => 'cash',
                    'subtotal_amount' => 20,
                    'tax_amount' => 0,
                    'total_amount' => 20,
                    'paid_at' => now(),
                    'fulfilled_at' => now(),
                ]);

                $paymentA = Payment::forceCreate([
                    'shop_id' => $this->shopA->id,
                    'order_id' => $orderA->id,
                    'amount' => 10,
                    'method' => 'cash',
                    'paid_at' => now(),
                ]);

                $paymentB = Payment::forceCreate([
                    'shop_id' => $this->shopB->id,
                    'order_id' => $orderB->id,
                    'amount' => 20,
                    'method' => 'cash',
                    'paid_at' => now(),
                ]);

                $this->orderAId = $orderA->id;
                $this->orderBId = $orderB->id;

                $this->productAId = $productA->id;
                $this->productBId = $productB->id;

                $this->paymentAId = $paymentA->id;
                $this->paymentBId = $paymentB->id;
            }
        );

        $this->context->clear();
    }

    public function test_tenant_owned_models_fail_closed_without_context(): void
    {
        $this->assertFalse($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_tenant_a_only_sees_its_own_records(): void
    {
        $this->context->setShopId($this->shopA->id);

        $this->assertSame(
            [$this->orderAId],
            Order::query()->orderBy('id')->pluck('id')->all()
        );

        $this->assertSame(
            [$this->productAId],
            Product::query()->orderBy('id')->pluck('id')->all()
        );

        $this->assertSame(
            [$this->paymentAId],
            Payment::query()->orderBy('id')->pluck('id')->all()
        );
    }

    public function test_run_for_shop_switches_visibility_and_restores_context(): void
    {
        $this->context->setShopId($this->shopA->id);

        $this->context->runForShop(
            $this->shopB->id,
            function (): void {
                $this->assertSame(
                    [$this->orderBId],
                    Order::query()->orderBy('id')->pluck('id')->all()
                );

                $this->assertSame(
                    [$this->productBId],
                    Product::query()->orderBy('id')->pluck('id')->all()
                );

                $this->assertSame(
                    [$this->paymentBId],
                    Payment::query()->orderBy('id')->pluck('id')->all()
                );
            }
        );

        $this->assertSame($this->shopA->id, $this->context->shopId());

        $this->assertSame(
            [$this->orderAId],
            Order::query()->orderBy('id')->pluck('id')->all()
        );
    }

    public function test_direct_find_cannot_cross_tenant_boundary(): void
    {
        $this->context->setShopId($this->shopA->id);

        $this->assertNotNull(Order::find($this->orderAId));
        $this->assertNull(Order::find($this->orderBId));

        $this->assertNotNull(Product::find($this->productAId));
        $this->assertNull(Product::find($this->productBId));

        $this->assertNotNull(Payment::find($this->paymentAId));
        $this->assertNull(Payment::find($this->paymentBId));
    }

    public function test_explicit_platform_bypass_can_see_all_tenants_and_restores_previous_tenant(): void
    {
        $this->context->setShopId($this->shopA->id);

        $counts = $this->context->runBypassed(
            'platform cross-tenant audit',
            fn (): array => [
                Order::query()->count(),
                Product::query()->count(),
                Payment::query()->count(),
            ]
        );

        $this->assertSame([2, 2, 2], $counts);

        $this->assertTrue($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());
        $this->assertSame($this->shopA->id, $this->context->shopId());
    }
}
