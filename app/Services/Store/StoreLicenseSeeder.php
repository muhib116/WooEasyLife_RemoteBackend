<?php

namespace App\Services\Store;

use App\Models\PlatformStore;
use App\Models\User;
use App\Services\LicenseProvisioningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Issues a WooEasyLife license for a platform store without requiring a legacy
 * UserPackage. requireDns is false because the platform creates the hostname
 * (custom domains and public DNS are M5). Legacy create() callers keep both defaults.
 */
final class StoreLicenseSeeder
{
    public function __construct(private LicenseProvisioningService $licenses) {}

    /**
     * @return array{user_id: int, website_id: int|null, access_token_id: int, plain_text_token: string}
     */
    public function seed(PlatformStore $store, StoreProvisionResult $result): array
    {
        return DB::transaction(function () use ($store, $result) {
            $user = User::query()->where('email', $store->owner_email)->first();
            if (! $user) {
                $user = User::query()->create([
                    'name' => $store->owner_name,
                    'email' => $store->owner_email,
                    'phone' => $store->owner_phone,
                    'password' => Hash::make(Str::random(40)),
                    'role' => 'user',
                    'status' => true,
                ]);
            }

            $licensed = $this->licenses->create(
                $user,
                'https://'.$result->domain,
                [
                    'title' => $store->title,
                    'description' => 'WPSaleHub store license',
                ],
                requireUserPackage: false,
                requireDns: false,
            );

            return [
                'user_id' => (int) $user->id,
                'website_id' => $licensed['access_token']->website_id ? (int) $licensed['access_token']->website_id : null,
                'access_token_id' => (int) $licensed['access_token']->id,
                'plain_text_token' => $licensed['plain_text_token'],
            ];
        });
    }
}
