<?php

namespace App\Http\Middleware;

use App\Models\Shop;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class ResolveTenantContext
{
    public function __construct(
        private readonly TenantContext $context
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /*
         * Every HTTP request starts fail-closed.
         *
         * TenantContext is a scoped container binding, but clearing here is
         * deliberate defense-in-depth for persistent application workers.
         */
        $this->context->clear();

        /*
         * An explicit shop in the route is the strongest tenant source.
         *
         * This middleware runs before SubstituteBindings, therefore the route
         * value may still be the raw slug/id instead of a Shop instance.
         */
        $routeShopId = $this->resolveRouteShopId($request);

        if ($routeShopId !== null) {
            $this->context->setShopId($routeShopId);

            return $next($request);
        }

        /*
         * Public tracking is keyed by an unguessable UUID bearer token.
         *
         * No tenant is known yet, so this is one of the deliberately
         * centralized places allowed to perform an unscoped lookup. It reads
         * only the owning shop_id, then all Order access proceeds through the
         * normal TenantScope.
         */
        $trackingShopId = $this->resolveTrackingShopId($request);

        if ($trackingShopId !== null) {
            $this->context->setShopId($trackingShopId);

            return $next($request);
        }

        /*
         * For normal authenticated restaurant users, shop_id is the trusted
         * tenant boundary.
         *
         * Super Admin is intentionally excluded. Being a Super Admin must
         * never silently turn an ordinary query into cross-tenant access.
         */
        $user = $request->user();

        if (
            $user !== null
            && ! $user->is_super_admin
            && (int) $user->shop_id > 0
        ) {
            $this->context->setShopId((int) $user->shop_id);
        }

        /*
         * No trusted source means no tenant. TenantScope will therefore
         * expose zero rows.
         */
        return $next($request);
    }

    private function resolveTrackingShopId(Request $request): ?int
    {
        $route = $request->route();

        if (! $route) {
            return null;
        }

        $token = null;

        /*
         * Web tracker:
         *   /track/{trackingToken}
         */
        if ($route->hasParameter('trackingToken')) {
            $token = $route->parameter('trackingToken');
        }

        /*
         * Guest JSON API:
         *   /api/guest/orders/{order:tracking_token}
         *
         * Before SubstituteBindings the value is still the raw UUID.
         */
        if (
            $token === null
            && $route->hasParameter('order')
            && $route->bindingFieldFor('order') === 'tracking_token'
        ) {
            $token = $route->parameter('order');
        }

        if (! is_string($token) || ! Str::isUuid($token)) {
            return null;
        }

        $shopId = DB::table('orders')
            ->where('tracking_token', $token)
            ->value('shop_id');

        return $shopId === null
            ? null
            : (int) $shopId;
    }

    private function resolveRouteShopId(Request $request): ?int
    {
        $route = $request->route();

        if (! $route || ! $route->hasParameter('shop')) {
            return null;
        }

        $value = $route->parameter('shop');

        if ($value instanceof Shop) {
            return (int) $value->getKey();
        }

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $bindingField = $route->bindingFieldFor('shop')
            ?: (new Shop)->getRouteKeyName();

        $shopId = Shop::query()
            ->where($bindingField, $value)
            ->value('id');

        return $shopId === null
            ? null
            : (int) $shopId;
    }
}
