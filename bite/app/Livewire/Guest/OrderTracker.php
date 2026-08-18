<?php

namespace App\Livewire\Guest;

use App\Models\Order;
use App\Models\Shop;
use App\Services\BillingService;
use App\Support\BrandingUrl;
use App\Tenancy\TrackingTenantResolver;
use Livewire\Attributes\Locked;
use Livewire\Component;

class OrderTracker extends Component
{
    /*
     * Keep the public tracking credential as the durable Livewire state.
     *
     * Do not persist a tenant-owned Order model as public component state:
     * each Livewire request must re-establish tenant context from the trusted
     * tracking token before resolving the Order.
     */
    #[Locked]
    public string $trackingToken;

    public Shop $shop;

    public int $rating = 0;

    public string $feedbackComment = '';

    public bool $feedbackSubmitted = false;

    /**
     * Customer-safe visual timeline steps.
     *
     * @var list<string>
     */
    public const TIMELINE_STEPS = ['received', 'accepted', 'preparing', 'ready'];

    /**
     * @var array<string, int>
     */
    private const STATUS_STEP_INDEX = [
        'unpaid' => 0,
        'paid' => 1,
        'preparing' => 2,
        'ready' => 3,
    ];

    public function mount(string $trackingToken): void
    {
        $this->trackingToken = $trackingToken;

        $order = $this->trackedOrder();

        $this->shop = $order->shop;

        abort_if(
            $this->shop->status === 'suspended'
                || ! app(BillingService::class)->isSubscribed($this->shop),
            404
        );

        $order->cancelIfExpiredUnpaid();
        $order->refresh();

        $this->feedbackSubmitted = ! empty($order->customer_rating);
    }

    protected function trackedOrder(): Order
    {
        return app(TrackingTenantResolver::class)
            ->resolveOrder($this->trackingToken);
    }

    public function submitFeedback(): void
    {
        $this->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'feedbackComment' => ['nullable', 'string', 'max:500'],
        ]);

        $order = $this->trackedOrder();
        $order->refresh();

        abort_unless(
            in_array($order->status, ['ready', 'completed'], true),
            403
        );

        if ($order->customer_rating !== null) {
            return;
        }

        $comment = strip_tags(
            mb_substr(
                trim($this->feedbackComment),
                0,
                500
            )
        );

        $order->update([
            'customer_rating' => $this->rating,
            'customer_feedback' => $comment ?: null,
        ]);

        $this->feedbackSubmitted = true;
    }

    /**
     * @return array<int, string>
     */
    public function timelineState(): array
    {
        $status = $this->trackedOrder()->status;

        if ($status === 'completed') {
            return array_fill(
                0,
                count(self::TIMELINE_STEPS),
                'done'
            );
        }

        $activeIndex = self::STATUS_STEP_INDEX[$status] ?? null;

        return array_map(
            function (int $index) use ($activeIndex): string {
                if ($activeIndex === null) {
                    return 'pending';
                }

                return match (true) {
                    $index < $activeIndex => 'done',
                    $index === $activeIndex => 'now',
                    default => 'pending',
                };
            },
            array_keys(self::TIMELINE_STEPS)
        );
    }

    public function googleReviewUrl(): ?string
    {
        return BrandingUrl::safe(
            ($this->shop->branding ?? [])['google_review_url'] ?? null
        );
    }

    public function instagramUrl(): ?string
    {
        return BrandingUrl::safe(
            ($this->shop->branding ?? [])['instagram_url'] ?? null
        );
    }

    public function render()
    {
        $order = $this->trackedOrder();

        $order->refresh();
        $order->cancelIfExpiredUnpaid();
        $order->refresh();

        return view('livewire.guest.order-tracker', [
            'order' => $order,
            'timelineState' => $this->timelineState(),
            'googleReviewUrl' => $this->googleReviewUrl(),
            'instagramUrl' => $this->instagramUrl(),
        ])->layout('layouts.app', ['shop' => $this->shop]);
    }
}
