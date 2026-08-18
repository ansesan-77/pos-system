<?php

namespace Tests\Feature\Tenancy;

use App\Tenancy\TenantContext;
use RuntimeException;
use Tests\TestCase;

class TenantContextContractTest extends TestCase
{
    public function test_context_starts_unresolved_and_not_bypassed(): void
    {
        $context = app(TenantContext::class);

        $this->assertFalse($context->hasTenant());
        $this->assertFalse($context->isBypassed());
        $this->assertNull($context->shopId());
    }

    public function test_context_can_be_explicitly_bound_to_a_shop(): void
    {
        $context = app(TenantContext::class);

        $context->setShopId(101);

        $this->assertTrue($context->hasTenant());
        $this->assertFalse($context->isBypassed());
        $this->assertSame(101, $context->shopId());
    }

    public function test_invalid_shop_id_is_rejected(): void
    {
        $context = app(TenantContext::class);

        $this->expectException(RuntimeException::class);

        $context->setShopId(0);
    }

    public function test_clear_returns_context_to_fail_closed_state(): void
    {
        $context = app(TenantContext::class);

        $context->setShopId(101);
        $context->clear();

        $this->assertFalse($context->hasTenant());
        $this->assertFalse($context->isBypassed());
        $this->assertNull($context->shopId());
    }

    public function test_run_for_shop_restores_previous_context_even_after_exception(): void
    {
        $context = app(TenantContext::class);

        $context->setShopId(10);

        try {
            $context->runForShop(20, function () use ($context): void {
                $this->assertSame(20, $context->shopId());

                throw new RuntimeException('expected-test-exception');
            });

            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'expected-test-exception',
                $exception->getMessage()
            );
        }

        $this->assertSame(10, $context->shopId());
        $this->assertFalse($context->isBypassed());
    }

    public function test_platform_bypass_is_explicit_and_temporarily_restored(): void
    {
        $context = app(TenantContext::class);

        $context->setShopId(10);

        $result = $context->runBypassed(
            'super-admin-platform-operation',
            function () use ($context): string {
                $this->assertFalse($context->hasTenant());
                $this->assertTrue($context->isBypassed());
                $this->assertNull($context->shopId());

                return 'ok';
            }
        );

        $this->assertSame('ok', $result);

        $this->assertTrue($context->hasTenant());
        $this->assertFalse($context->isBypassed());
        $this->assertSame(10, $context->shopId());
    }

    public function test_bypass_requires_a_non_empty_reason(): void
    {
        $context = app(TenantContext::class);

        $this->expectException(RuntimeException::class);

        $context->runBypassed('', fn () => null);
    }

    public function test_scoped_container_resolution_returns_same_context_inside_cycle(): void
    {
        $first = app(TenantContext::class);
        $second = app(TenantContext::class);

        $first->setShopId(77);

        $this->assertSame($first, $second);
        $this->assertSame(77, $second->shopId());
    }
}
