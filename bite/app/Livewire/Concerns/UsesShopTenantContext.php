<?php

namespace App\Livewire\Concerns;

use App\Models\Shop;
use App\Tenancy\TenantContext;

/**
 * Re-establishes the tenant boundary for public Livewire components whose
 * trusted tenant authority is an explicit Shop model.
 *
 * The original full-page request may have been scoped by route middleware,
 * but subsequent /livewire/update requests do not carry that route context.
 */
trait UsesShopTenantContext
{
    /**
     * On subsequent Livewire requests the public Shop property has already
     * been hydrated, so restore the tenant before actions execute.
     */
    public function hydrateUsesShopTenantContext(): void
    {
        $this->establishShopTenantContext();
    }

    /**
     * Defence in depth: every render must also occur under the explicit Shop.
     */
    public function renderingUsesShopTenantContext(): void
    {
        $this->establishShopTenantContext();
    }

    protected function establishShopTenantContext(?Shop $explicitShop = null): void
    {
        $shop = $explicitShop;

        if ($shop === null && isset($this->shop) && $this->shop instanceof Shop) {
            $shop = $this->shop;
        }

        abort_unless($shop instanceof Shop, 404);

        $shopId = (int) $shop->getKey();

        abort_if($shopId <= 0, 404);

        $context = app(TenantContext::class);

        /*
         * An explicit platform bypass may enter a shop-bound public component,
         * but it must be narrowed before any tenant-owned query executes.
         */
        if ($context->isBypassed()) {
            $context->clear();
            $context->setShopId($shopId);

            return;
        }

        /*
         * Never silently replace one restaurant tenant with another.
         * Public callers receive 404 so tenant existence is not disclosed.
         */
        abort_if(
            $context->hasTenant()
                && $context->shopId() !== $shopId,
            404
        );

        $context->setShopId($shopId);
    }
}
