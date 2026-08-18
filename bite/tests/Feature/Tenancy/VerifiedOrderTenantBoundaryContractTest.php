<?php

namespace Tests\Feature\Tenancy;

use App\Models\Order;
use App\Models\Shop;
use App\Tenancy\TenantContext;
use App\Tenancy\VerifiedOrderTenantBoundary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerifiedOrderTenantBoundaryContractTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $context;

    private Shop $shopA;

    private Shop $shopB;

    private Order $orderA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(TenantContext::class);
        $this->context->clear();

        $this->shopA = Shop::create([
            'name' => 'Payment Boundary A',
            'slug' => 'payment-boundary-a',
        ]);

        $this->shopB = Shop::create([
            'name' => 'Payment Boundary B',
            'slug' => 'payment-boundary-b',
        ]);

        $this->orderA = Order::forceCreate([
            'shop_id' => $this->shopA->id,
            'status' => 'unpaid',
            'total_amount' => 10,
            'subtotal_amount' => 10,
            'tax_amount' => 0,
        ]);

        Order::forceCreate([
            'shop_id' => $this->shopB->id,
            'status' => 'unpaid',
            'total_amount' => 20,
            'subtotal_amount' => 20,
            'tax_amount' => 0,
        ]);

        $this->context->clear();
    }

    public function test_verified_order_runs_inside_owning_tenant(): void
    {
        $executed = app(VerifiedOrderTenantBoundary::class)
            ->runForOrder(
                $this->orderA->id,
                function (int $shopId): void {
                    $this->assertSame($this->shopA->id, $shopId);
                    $this->assertSame(
                        $this->shopA->id,
                        $this->context->shopId()
                    );

                    $this->assertSame(
                        [$this->orderA->id],
                        Order::query()->pluck('id')->all()
                    );
                }
            );

        $this->assertTrue($executed);
        $this->assertFalse($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());
    }

    public function test_unknown_order_does_not_open_tenant_context(): void
    {
        $called = false;

        $executed = app(VerifiedOrderTenantBoundary::class)
            ->runForOrder(
                999999,
                function () use (&$called): void {
                    $called = true;
                }
            );

        $this->assertFalse($executed);
        $this->assertFalse($called);
        $this->assertFalse($this->context->hasTenant());
    }

    public function test_existing_tenant_is_temporarily_replaced_and_restored(): void
    {
        $this->context->setShopId($this->shopB->id);

        app(VerifiedOrderTenantBoundary::class)
            ->runForOrder(
                $this->orderA->id,
                function (): void {
                    $this->assertSame(
                        $this->shopA->id,
                        $this->context->shopId()
                    );

                    $this->assertSame(
                        [$this->orderA->id],
                        Order::query()->pluck('id')->all()
                    );
                }
            );

        $this->assertSame(
            $this->shopB->id,
            $this->context->shopId()
        );
    }

    public function test_platform_bypass_is_narrowed_and_restored(): void
    {
        $this->context->runBypassed(
            'verified payment boundary contract',
            function (): void {
                $this->assertTrue($this->context->isBypassed());

                app(VerifiedOrderTenantBoundary::class)
                    ->runForOrder(
                        $this->orderA->id,
                        function (): void {
                            $this->assertFalse(
                                $this->context->isBypassed()
                            );

                            $this->assertSame(
                                $this->shopA->id,
                                $this->context->shopId()
                            );
                        }
                    );

                $this->assertTrue($this->context->isBypassed());

                $this->assertSame(
                    'verified payment boundary contract',
                    $this->context->bypassReason()
                );
            }
        );

        $this->assertFalse($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());
    }

    public function test_context_is_restored_when_processing_throws(): void
    {
        $this->context->setShopId($this->shopB->id);

        try {
            app(VerifiedOrderTenantBoundary::class)
                ->runForOrder(
                    $this->orderA->id,
                    function (): void {
                        $this->assertSame(
                            $this->shopA->id,
                            $this->context->shopId()
                        );

                        throw new \RuntimeException(
                            'verified payment processing failed'
                        );
                    }
                );

            $this->fail('Expected processing exception.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'verified payment processing failed',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $this->shopB->id,
            $this->context->shopId()
        );
    }
}
