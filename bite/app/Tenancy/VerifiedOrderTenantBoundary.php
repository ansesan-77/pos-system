<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Tenant bootstrap for an external event whose authenticity
 * has already been verified by the payment provider.
 *
 * IMPORTANT:
 * Provider authentication/signature verification MUST happen
 * before this boundary is invoked.
 */
final class VerifiedOrderTenantBoundary
{
    public function resolveShopId(int $orderId): ?int
    {
        if ($orderId <= 0) {
            return null;
        }

        $shopId = DB::table('orders')
            ->where('id', $orderId)
            ->value('shop_id');

        if ($shopId === null || (int) $shopId <= 0) {
            return null;
        }

        return (int) $shopId;
    }

    public function runForOrder(int $orderId, callable $callback): bool
    {
        $shopId = $this->resolveShopId($orderId);

        if ($shopId === null) {
            return false;
        }

        app(TenantContext::class)->runForShop(
            $shopId,
            fn () => $callback($shopId)
        );

        return true;
    }
}
