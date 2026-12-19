<?php

namespace App\Services\Store;

final class StoreProvisionResult
{
    /**
     * @param  list<string>  $activated  Plugins activated for this site only.
     */
    public function __construct(
        public readonly int $blogId,
        public readonly string $domain,
        public readonly string $wpUserLogin,
        public readonly array $activated = ['woocommerce', 'woo-easy-life'],
        public readonly bool $networkActivated = false,
    ) {}
}
