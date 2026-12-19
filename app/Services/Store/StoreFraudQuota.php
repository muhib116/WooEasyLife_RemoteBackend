<?php

namespace App\Services\Store;

use App\Models\PlatformStore;
use App\Services\Courier\CourierAccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Monthly fraud cap for platform-store licenses only.
 * A request with no platform_stores row is a legacy WooEasyLife customer:
 * applies() is false and PluginFraudCheckFreeQuota is left alone.
 * Store licenses do not get the daily plugin quota and are not unlimited
 * just because a Steadfast key is saved. A null plan cap means uncapped (paid).
 */
final class StoreFraudQuota
{
    public function __construct(private CourierAccountService $accounts) {}

    public function applies(Request $request): bool
    {
        return $this->store($request) !== null;
    }

    public function hasRemaining(Request $request, int $needed): bool
    {
        $store = $this->store($request);
        if (! $store) {
            return true;
        }
        $needed = max(0, $needed);
        if ($needed === 0) {
            return true;
        }
        if ($store->status === 'suspended' || ! in_array($store->status, ['active', 'grace'], true)) {
            return false;
        }
        $limit = $store->plan?->cap('fraud_checks_per_month');
        if ($limit === null) {
            return true;
        }
        $this->roll($store);

        return ((int) $store->fraud_count) + $needed <= $limit;
    }

    public function consume(Request $request, int $count): void
    {
        if ($count < 1) {
            return;
        }
        $token = $this->accounts->resolveAccessToken($request);
        if (! $token) {
            return;
        }

        DB::transaction(function () use ($token, $count, $request) {
            $store = PlatformStore::query()
                ->where('access_token_id', $token->id)
                ->lockForUpdate()
                ->first();
            if (! $store) {
                return;
            }
            $store->load('plan');
            $this->roll($store);
            $limit = $store->plan?->cap('fraud_checks_per_month');
            $next = (int) $store->fraud_count + $count;
            if ($limit !== null) {
                $next = min($limit, $next);
            }
            $store->fraud_count = $next;
            $store->save();
            $store->setRelation('plan', $store->plan);
            $request->attributes->set('wsh.platform_store', $store);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function denyPayload(Request $request, int $needed = 1): array
    {
        $store = $this->store($request);
        $limit = $store?->plan?->cap('fraud_checks_per_month') ?? 0;
        $used = (int) ($store->fraud_count ?? 0);

        if ($store && ($store->status === 'suspended' || ! in_array($store->status, ['active', 'grace'], true))) {
            return [
                'status' => false,
                'limited' => true,
                'code' => 'store_suspended',
                'message' => 'এই স্টোরের ফ্রড চেক আপাতত বন্ধ আছে।',
                'message_en' => 'Fraud checks are paused for this store.',
            ];
        }

        return [
            'status' => false,
            'limited' => true,
            'code' => 'store_fraud_quota',
            'message' => "এই মাসের {$limit}টি ফ্রড চেক শেষ।",
            'message_en' => "This month's {$limit} fraud checks are used up.",
            'fraud_check_limit' => $limit,
            'used_fraud_checks' => $used,
            'remaining_fraud_checks' => max(0, $limit - $used),
            'requested_checks' => max(1, $needed),
        ];
    }

    private function store(Request $request): ?PlatformStore
    {
        $cached = $request->attributes->get('wsh.platform_store');
        if ($cached instanceof PlatformStore) {
            return $cached;
        }
        $token = $this->accounts->resolveAccessToken($request);
        if (! $token) {
            return null;
        }
        $store = PlatformStore::query()->where('access_token_id', $token->id)->with('plan')->first();
        if ($store) {
            $request->attributes->set('wsh.platform_store', $store);
        }

        return $store;
    }

    private function roll(PlatformStore $store): void
    {
        $month = now()->format('Y-m');
        if ($store->usage_month === $month) {
            return;
        }
        $store->usage_month = $month;
        $store->fraud_count = 0;
        $store->orders_count = 0;
        $store->grace_started_at = null;
        if (in_array($store->status, ['grace', 'blocked'], true)) {
            $store->status = 'active';
        }
        $store->save();
    }
}
