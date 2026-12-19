<?php

namespace App\Services\Store;

use App\Models\PlatformStore;

/**
 * Local stand-in. It does not create a WordPress site, open SSH, or touch DNS.
 * blog_id is a placeholder (1_000_000 + store id) until a real provisioner runs.
 */
final class StubStoreProvisioner implements StoreProvisioner
{
    public function provision(PlatformStore $store): StoreProvisionResult
    {
        $domain = strtolower($store->slug.'.'.config('store_platform.platform_domain'));

        return new StoreProvisionResult(
            blogId: 1_000_000 + (int) $store->id,
            domain: $domain,
            wpUserLogin: $store->slug,
            activated: ['woocommerce', 'woo-easy-life'],
            networkActivated: false,
        );
    }
}
