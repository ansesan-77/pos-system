<?php

namespace Tests\Feature\Tenancy;

use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Services\GuestOrderService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class GuestOrderServiceTenantBoundaryContractTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $context;

    private GuestOrderService $service;

    private Shop $shopA;

    private Shop $shopB;

    private Product $productA;

    private Product $productB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(TenantContext::class);
        $this->service = app(GuestOrderService::class);

        $this->context->clear();

        $this->context->runBypassed(
            'seed guest service tenant boundary fixtures',
            function (): void {
                $this->shopA = Shop::factory()->create([
                    'name' => 'Guest Service Tenant A',
                    'slug' => 'guest-service-a',
                ]);

                $this->shopB = Shop::factory()->create([
                    'name' => 'Guest Service Tenant B',
                    'slug' => 'guest-service-b',
                ]);

                $categoryA = Category::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'name_en' => 'Category A',
                ]);

                $categoryB = Category::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'name_en' => 'Category B',
                ]);

                $this->productA = Product::factory()->create([
                    'shop_id' => $this->shopA->id,
                    'category_id' => $categoryA->id,
                    'name_en' => 'Product A',
                    'price' => 5,
                    'is_available' => true,
                    'is_visible' => true,
                ]);

                $this->productB = Product::factory()->create([
                    'shop_id' => $this->shopB->id,
                    'category_id' => $categoryB->id,
                    'name_en' => 'Product B',
                    'price' => 7,
                    'is_available' => true,
                    'is_visible' => true,
                ]);
            }
        );

        $this->context->clear();
    }

    public function test_service_establishes_shop_context_when_none_exists_and_restores_it_afterwards(): void
    {
        $this->assertFalse($this->context->hasTenant());

        $result = $this->service->quote(
            $this->shopA,
            [$this->line($this->productA)]
        );

        $this->assertSame('ok', $result['outcome']);
        $this->assertCount(1, $result['items']);
        $this->assertSame(
            $this->productA->id,
            $result['items'][0]['product_id']
        );

        $this->assertFalse($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());
        $this->assertNull($this->context->shopId());
    }

    public function test_service_does_not_silently_switch_from_one_tenant_to_another(): void
    {
        $this->context->setShopId($this->shopA->id);

        $caught = null;

        try {
            $this->service->quote(
                $this->shopB,
                [$this->line($this->productB)]
            );
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertNotNull(
            $caught,
            'Expected an explicit tenant mismatch exception.'
        );

        $this->assertStringContainsString(
            'tenant',
            strtolower($caught->getMessage())
        );

        $this->assertSame(
            $this->shopA->id,
            $this->context->shopId()
        );

        $this->assertFalse($this->context->isBypassed());
    }

    public function test_service_narrows_platform_bypass_to_explicit_shop_during_database_work(): void
    {
        $observedTenantStates = [];

        DB::listen(
            function (QueryExecuted $query) use (&$observedTenantStates): void {
                if (! str_contains(strtolower($query->sql), 'products')) {
                    return;
                }

                $context = app(TenantContext::class);

                $observedTenantStates[] = [
                    'shop_id' => $context->shopId(),
                    'bypassed' => $context->isBypassed(),
                ];
            }
        );

        $result = $this->context->runBypassed(
            'platform invokes shop-bound guest service',
            fn (): array => $this->service->quote(
                $this->shopA,
                [$this->line($this->productA)]
            )
        );

        $this->assertSame('ok', $result['outcome']);

        $this->assertNotEmpty(
            $observedTenantStates,
            'Expected to observe at least one Product database query.'
        );

        $narrowed = collect($observedTenantStates)->contains(
            fn (array $state): bool => $state['shop_id'] === $this->shopA->id
                && $state['bypassed'] === false
        );

        $this->assertTrue(
            $narrowed,
            'GuestOrderService must narrow platform bypass to the explicit Shop.'
        );

        $this->assertFalse($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());
        $this->assertNull($this->context->shopId());
    }

    private function line(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name_en,
            'quantity' => 1,
            'selectedModifiers' => [],
            'note' => null,
        ];
    }
}
