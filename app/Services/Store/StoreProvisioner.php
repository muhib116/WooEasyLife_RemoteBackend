<?php

namespace App\Services\Store;

use App\Models\PlatformStore;

/**
 * Creates the multisite site and activates WooCommerce + WooEasyLife for that site only.
 * The VPS implementation (SSH + scripts/create-store.sh) is not built yet. Do not add one
 * that talks to production from this milestone.
 */
interface StoreProvisioner
{
    public function provision(PlatformStore $store): StoreProvisionResult;
}
