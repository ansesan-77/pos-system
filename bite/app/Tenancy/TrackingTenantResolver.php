<?php

namespace App\Tenancy;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TrackingTenantResolver
{
    public function resolveShopId(string $trackingToken): ?int
    {
        $trackingToken = trim($trackingToken);

        if (! Str::isUuid($trackingToken)) {
            return null;
        }

        $shopId = DB::table('orders')
            ->where('tracking_token', $trackingToken)
            ->value('shop_id');

        if ($shopId === null || (int) $shopId <= 0) {
            return null;
        }

        return (int) $shopId;
    }

    public function establish(string $trackingToken): int
    {
        $shopId = $this->resolveShopId($trackingToken);

        if ($shopId === null) {
            throw new NotFoundHttpException;
        }

        $context = app(TenantContext::class);

        /*
         * Public tracking is always restaurant-bound. An outer platform bypass
         * must be narrowed before the tenant-owned Order is queried.
         */
        if ($context->isBypassed()) {
            $context->clear();
            $context->setShopId($shopId);

            return $shopId;
        }

        /*
         * Never silently move a request from one restaurant to another.
         * Return 404 so tenant existence is not disclosed.
         */
        if ($context->hasTenant() && $context->shopId() !== $shopId) {
            throw new NotFoundHttpException;
        }

        $context->setShopId($shopId);

        return $shopId;
    }

    public function resolveOrder(string $trackingToken): Order
    {
        $this->establish($trackingToken);

        return Order::query()
            ->where('tracking_token', $trackingToken)
            ->firstOrFail();
    }
}
