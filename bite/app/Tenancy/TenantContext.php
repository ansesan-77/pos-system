<?php

namespace App\Tenancy;

use RuntimeException;

final class TenantContext
{
    private ?int $shopId = null;

    private bool $bypassed = false;

    private ?string $bypassReason = null;

    public function hasTenant(): bool
    {
        return ! $this->bypassed && $this->shopId !== null;
    }

    public function shopId(): ?int
    {
        return $this->bypassed ? null : $this->shopId;
    }

    public function isBypassed(): bool
    {
        return $this->bypassed;
    }

    public function bypassReason(): ?string
    {
        return $this->bypassReason;
    }

    public function setShopId(int $shopId): void
    {
        if ($shopId <= 0) {
            throw new RuntimeException(
                'Tenant shop ID must be a positive integer.'
            );
        }

        $this->shopId = $shopId;
        $this->bypassed = false;
        $this->bypassReason = null;
    }

    public function clear(): void
    {
        $this->shopId = null;
        $this->bypassed = false;
        $this->bypassReason = null;
    }

    public function runForShop(int $shopId, callable $callback): mixed
    {
        if ($shopId <= 0) {
            throw new RuntimeException(
                'Tenant shop ID must be a positive integer.'
            );
        }

        $previousShopId = $this->shopId;
        $previousBypassed = $this->bypassed;
        $previousBypassReason = $this->bypassReason;

        $this->shopId = $shopId;
        $this->bypassed = false;
        $this->bypassReason = null;

        try {
            return $callback();
        } finally {
            $this->shopId = $previousShopId;
            $this->bypassed = $previousBypassed;
            $this->bypassReason = $previousBypassReason;
        }
    }

    public function runBypassed(string $reason, callable $callback): mixed
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RuntimeException(
                'Tenant bypass requires an explicit non-empty reason.'
            );
        }

        $previousShopId = $this->shopId;
        $previousBypassed = $this->bypassed;
        $previousBypassReason = $this->bypassReason;

        $this->shopId = null;
        $this->bypassed = true;
        $this->bypassReason = $reason;

        try {
            return $callback();
        } finally {
            $this->shopId = $previousShopId;
            $this->bypassed = $previousBypassed;
            $this->bypassReason = $previousBypassReason;
        }
    }
}
