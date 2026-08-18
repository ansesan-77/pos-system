<?php

namespace Tests\Feature\Tenancy;

use App\Livewire\Guest\OrderTracker;
use App\Models\Order;
use App\Models\Shop;
use App\Tenancy\TenantContext;
use App\Tenancy\TrackingTenantResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class TrackingTenantBoundaryContractTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $context;

    private Shop $shopA;

    private Shop $shopB;

    private Order $orderA;

    private Order $orderB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(TenantContext::class);
        $this->context->clear();

        $this->shopA = Shop::create([
            'name' => 'Tracker A',
            'slug' => 'tracker-a',
        ]);

        $this->shopB = Shop::create([
            'name' => 'Tracker B',
            'slug' => 'tracker-b',
        ]);

        $this->orderA = Order::forceCreate([
            'shop_id' => $this->shopA->id,
            'status' => 'completed',
            'total_amount' => 10,
        ]);

        $this->orderB = Order::forceCreate([
            'shop_id' => $this->shopB->id,
            'status' => 'completed',
            'total_amount' => 20,
        ]);

        $this->context->clear();
    }

    public function test_tracking_token_establishes_owning_tenant(): void
    {
        $order = app(TrackingTenantResolver::class)
            ->resolveOrder($this->orderA->tracking_token);

        $this->assertSame($this->orderA->id, $order->id);
        $this->assertSame($this->shopA->id, $this->context->shopId());

        $this->assertSame(
            [$this->orderA->id],
            Order::query()->pluck('id')->all()
        );
    }

    public function test_unknown_tracking_token_remains_fail_closed(): void
    {
        $this->expectException(NotFoundHttpException::class);

        app(TrackingTenantResolver::class)
            ->resolveOrder('00000000-0000-4000-8000-000000000000');
    }

    public function test_tracking_token_does_not_silently_switch_existing_tenant(): void
    {
        $this->context->setShopId($this->shopA->id);

        try {
            app(TrackingTenantResolver::class)
                ->resolveOrder($this->orderB->tracking_token);

            $this->fail('Expected tracking tenant mismatch to fail closed.');
        } catch (NotFoundHttpException) {
            $this->assertSame(
                $this->shopA->id,
                $this->context->shopId()
            );
        }
    }

    public function test_platform_bypass_is_narrowed_to_tracking_shop(): void
    {
        $this->context->runBypassed(
            'test explicit tracking boundary',
            function (): void {
                $order = app(TrackingTenantResolver::class)
                    ->resolveOrder($this->orderA->tracking_token);

                $this->assertSame($this->orderA->id, $order->id);
                $this->assertFalse($this->context->isBypassed());
                $this->assertSame(
                    $this->shopA->id,
                    $this->context->shopId()
                );
            }
        );

        $this->assertFalse($this->context->hasTenant());
        $this->assertFalse($this->context->isBypassed());
    }

    public function test_livewire_tracker_can_reestablish_context_from_token(): void
    {
        $component = Livewire::test(
            OrderTracker::class,
            ['trackingToken' => $this->orderA->tracking_token]
        );

        $this->context->clear();

        $component
            ->set('rating', 5)
            ->set('feedbackComment', 'Tenant safe')
            ->call('submitFeedback')
            ->assertHasNoErrors();

        $this->assertSame(
            5,
            $this->orderA->fresh()->customer_rating
        );

        $this->assertNull(
            $this->orderB->fresh()->customer_rating
        );
    }
}
