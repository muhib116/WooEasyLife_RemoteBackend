<?php

namespace App\Services\Store;

use App\Models\PlatformStore;
use App\Models\StoreSsoToken;
use Illuminate\Support\Carbon;

/**
 * One-click login into a store's wp-admin.
 *
 * The platform (allowlisted HMAC caller) mints a random token. Only its sha256
 * is stored. It expires in STORE sso_ttl seconds (60) and can be redeemed once.
 * Redeem requires the same blog_id and slug that were stored — a token minted
 * for store A does not log into store B. The shared SSO secret lets a store
 * prove it is the platform's WordPress, but it cannot mint tokens (that key
 * is the provision secret). See docs/sso.md in the WPSaleHubStore repo.
 */
final class StoreSsoService
{
    /**
     * @return array{token: string, expires_in: int, url: string, blog_id: int, slug: string}
     */
    public function issue(PlatformStore $store): array
    {
        if ($store->status !== 'active' || ! $store->blog_id || $store->wp_user_login === '') {
            throw new \RuntimeException('Store is not ready for sign-in.');
        }

        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ttl = max(15, (int) config('store_platform.sso_ttl'));

        StoreSsoToken::query()->create([
            'platform_store_id' => $store->id,
            'token_hash' => hash('sha256', $raw),
            'blog_id' => $store->blog_id,
            'slug' => $store->slug,
            'expires_at' => now()->addSeconds($ttl),
        ]);

        $scheme = rtrim((string) config('store_platform.scheme'), ':');
        $url = $scheme.'://'.$store->domain.'/wp-admin/admin-post.php?action=wsh_sso&token='.rawurlencode($raw);

        return [
            'token' => $raw,
            'expires_in' => $ttl,
            'url' => $url,
            'blog_id' => (int) $store->blog_id,
            'slug' => $store->slug,
        ];
    }

    /**
     * @return array{login: string, blog_id: int, slug: string}
     */
    public function consume(string $rawToken, int $blogId, string $slug): array
    {
        $hash = hash('sha256', $rawToken);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($hash, $blogId, $slug) {
            $row = StoreSsoToken::query()->where('token_hash', $hash)->lockForUpdate()->first();
            if (! $row) {
                throw new StoreSsoException('invalid', 401);
            }
            if ($row->used_at !== null) {
                throw new StoreSsoException('used', 410);
            }
            if (Carbon::parse($row->expires_at)->lte(now())) {
                throw new StoreSsoException('expired', 410);
            }
            if ((int) $row->blog_id !== $blogId || $row->slug !== $slug) {
                throw new StoreSsoException('binding', 403);
            }

            $store = PlatformStore::query()->find($row->platform_store_id);
            if (! $store || $store->status !== 'active' || (int) $store->blog_id !== $blogId || $store->slug !== $slug) {
                throw new StoreSsoException('binding', 403);
            }
            if ($store->wp_user_login === null || $store->wp_user_login === '') {
                throw new StoreSsoException('binding', 403);
            }

            $row->used_at = now();
            $row->save();

            return [
                'login' => $store->wp_user_login,
                'blog_id' => $blogId,
                'slug' => $slug,
            ];
        });
    }
}
