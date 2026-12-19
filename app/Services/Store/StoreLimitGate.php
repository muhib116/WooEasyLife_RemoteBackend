<?php

namespace App\Services\Store;

use App\Models\PlatformStore;
use Illuminate\Support\Facades\DB;

/**
 * Order limit: the order that crosses the cap starts a grace window (default 3 days)
 * and is allowed. Further orders are allowed until that window ends, then blocked
 * until the next calendar month. Product and staff caps have no grace.
 * The owner counts as the one staff seat on the free plan.
 */
final class StoreLimitGate
{
    /**
     * @return array{allowed: bool, code: string, grace: bool, limit: int|null, used: int}
     */
    public function previewOrder(PlatformStore $store): array
    {
        return $this->order($store, false);
    }

    /**
     * @return array{allowed: bool, code: string, grace: bool, limit: int|null, used: int}
     */
    public function commitOrder(PlatformStore $store): array
    {
        return $this->order($store, true);
    }

    /**
     * @return array{allowed: bool, code: string, limit: int|null, used: int}
     */
    public function commitProduct(PlatformStore $store, string $op): array
    {
        return $this->counter($store, 'product_count', 'product_limit', 'product_limit', $op);
    }

    /**
     * @return array{allowed: bool, code: string, limit: int|null, used: int}
     */
    public function commitStaff(PlatformStore $store, string $op): array
    {
        return $this->counter($store, 'staff_count', 'staff_limit', 'staff_limit', $op);
    }

    /**
     * @return array{allowed: bool, code: string, grace: bool, limit: int|null, used: int}
     */
    private function order(PlatformStore $store, bool $write): array
    {
        return DB::transaction(function () use ($store, $write) {
            $locked = $this->lock($store);
            $this->rollMonth($locked, $write);
            $plan = $locked->plan;
            $limit = $plan?->cap('orders_per_month');
            $used = (int) $locked->orders_count;

            if ($locked->status === 'suspended') {
                return $this->orderResult(false, 'store_suspended', false, $limit, $used);
            }
            if ($locked->status !== 'active' && $locked->status !== 'grace') {
                return $this->orderResult(false, 'store_not_active', false, $limit, $used);
            }
            if ($limit === null || $used < $limit) {
                if ($write) {
                    $locked->orders_count = $used + 1;
                    $locked->save();
                }

                return $this->orderResult(true, 'ok', false, $limit, $write ? $used + 1 : $used);
            }

            $graceDays = (int) ($plan?->grace_days ?? 0);
            if ($graceDays <= 0) {
                if ($write) {
                    $locked->status = 'blocked';
                    $locked->save();
                }

                return $this->orderResult(false, 'orders_blocked', false, $limit, $used);
            }

            $started = $locked->grace_started_at;
            if ($started === null) {
                if ($write) {
                    $locked->grace_started_at = now();
                    $locked->status = 'grace';
                    $locked->orders_count = $used + 1;
                    $locked->save();
                }

                return $this->orderResult(true, 'grace', true, $limit, $write ? $used + 1 : $used);
            }

            if (now()->lt($started->copy()->addDays($graceDays))) {
                if ($write) {
                    $locked->orders_count = $used + 1;
                    $locked->status = 'grace';
                    $locked->save();
                }

                return $this->orderResult(true, 'grace', true, $limit, $write ? $used + 1 : $used);
            }

            if ($write) {
                $locked->status = 'blocked';
                $locked->save();
            }

            return $this->orderResult(false, 'orders_blocked', false, $limit, $used);
        });
    }

    /**
     * @return array{allowed: bool, code: string, limit: int|null, used: int}
     */
    private function counter(PlatformStore $store, string $countColumn, string $capColumn, string $denyCode, string $op): array
    {
        return DB::transaction(function () use ($store, $countColumn, $capColumn, $denyCode, $op) {
            $locked = $this->lock($store);
            if (! in_array($locked->status, ['active', 'grace'], true)) {
                return [
                    'allowed' => false,
                    'code' => 'store_not_active',
                    'limit' => $locked->plan?->cap($capColumn),
                    'used' => (int) $locked->{$countColumn},
                ];
            }

            $limit = $locked->plan?->cap($capColumn);
            $used = (int) $locked->{$countColumn};

            if ($op === 'remove') {
                $locked->{$countColumn} = max(0, $used - 1);
                $locked->save();

                return [
                    'allowed' => true,
                    'code' => 'ok',
                    'limit' => $limit,
                    'used' => (int) $locked->{$countColumn},
                ];
            }

            if ($limit !== null && $used >= $limit) {
                return [
                    'allowed' => false,
                    'code' => $denyCode,
                    'limit' => $limit,
                    'used' => $used,
                ];
            }

            $locked->{$countColumn} = $used + 1;
            $locked->save();

            return [
                'allowed' => true,
                'code' => 'ok',
                'limit' => $limit,
                'used' => $used + 1,
            ];
        });
    }

    private function lock(PlatformStore $store): PlatformStore
    {
        $locked = PlatformStore::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
        $locked->load('plan');

        return $locked;
    }

    private function rollMonth(PlatformStore $store, bool $write): void
    {
        $month = now()->format('Y-m');
        if ($store->usage_month === $month) {
            return;
        }
        $store->usage_month = $month;
        $store->orders_count = 0;
        $store->fraud_count = 0;
        $store->grace_started_at = null;
        if (in_array($store->status, ['grace', 'blocked'], true)) {
            $store->status = 'active';
        }
        if ($write) {
            $store->save();
        }
    }

    /**
     * @return array{allowed: bool, code: string, grace: bool, limit: int|null, used: int}
     */
    private function orderResult(bool $allowed, string $code, bool $grace, ?int $limit, int $used): array
    {
        return [
            'allowed' => $allowed,
            'code' => $code,
            'grace' => $grace,
            'limit' => $limit,
            'used' => $used,
        ];
    }
}
