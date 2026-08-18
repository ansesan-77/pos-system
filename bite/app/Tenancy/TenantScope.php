<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        /*
         * Resolve the scoped TenantContext when the query is built.
         *
         * Do not capture tenant state in this Scope instance. Eloquent model
         * boot state can outlive an individual request/job in long-running
         * workers, while TenantContext is intentionally lifecycle-scoped.
         */
        $context = app(TenantContext::class);

        /*
         * Cross-tenant access exists only through an explicit, temporary
         * TenantContext bypass with a recorded reason.
         */
        if ($context->isBypassed()) {
            return;
        }

        $shopId = $context->shopId();

        /*
         * Fail closed.
         *
         * A tenant-owned model queried without an explicitly resolved tenant
         * must expose zero rows instead of silently becoming cross-tenant.
         */
        if ($shopId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where(
            $model->qualifyColumn('shop_id'),
            $shopId
        );
    }
}
