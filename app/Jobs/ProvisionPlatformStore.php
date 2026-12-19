<?php

namespace App\Jobs;

use App\Models\PlatformStore;
use App\Services\Store\StoreLicenseSeeder;
use App\Services\Store\StoreProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Create the site (provisioner), activate WooCommerce and WooEasyLife for that
 * site only, then seed a license + Website. The plain token is cached for a
 * few minutes so the signed caller can read it once. It is not written to the row.
 */
class ProvisionPlatformStore implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(public int $storeId) {}

    public function handle(StoreProvisioner $provisioner, StoreLicenseSeeder $licenses): void
    {
        $store = PlatformStore::query()->find($this->storeId);
        if (! $store || $store->status === 'active') {
            return;
        }

        $store->forceFill(['status' => 'provisioning', 'last_error' => null])->save();

        try {
            $result = $provisioner->provision($store);
            if ($result->networkActivated) {
                throw new \RuntimeException('Refusing a provisioner that network-activates plugins.');
            }
            foreach (['woocommerce', 'woo-easy-life'] as $plugin) {
                if (! in_array($plugin, $result->activated, true)) {
                    throw new \RuntimeException('Provisioner did not activate '.$plugin.' for this site only.');
                }
            }

            $seed = $licenses->seed($store, $result);
            $store->forceFill([
                'status' => 'active',
                'user_id' => $seed['user_id'],
                'website_id' => $seed['website_id'],
                'access_token_id' => $seed['access_token_id'],
                'blog_id' => $result->blogId,
                'domain' => $result->domain,
                'wp_user_login' => $result->wpUserLogin,
                'staff_count' => 1,
                'usage_month' => now()->format('Y-m'),
                'provisioned_at' => now(),
                'last_error' => null,
                'provision_result' => [
                    'driver' => (string) config('store_platform.provision_driver'),
                    'activated' => $result->activated,
                    'network_activated' => false,
                ],
            ])->save();

            Cache::put(
                self::tokenCacheKey($store->id),
                $seed['plain_text_token'],
                now()->addMinutes(max(1, (int) config('store_platform.license_reveal_minutes')))
            );
        } catch (Throwable $e) {
            $store->forceFill([
                'status' => 'failed',
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ])->save();

            throw $e;
        }
    }

    public static function tokenCacheKey(int $storeId): string
    {
        return 'wsh.store_license.'.$storeId;
    }
}
