<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Jobs\ProvisionPlatformStore;
use App\Models\PlatformStore;
use App\Models\StorePlan;
use App\Models\User;
use App\Services\Store\StoreSlug;
use App\Services\Store\StoreSsoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class StoreProvisionController extends Controller
{
    public function provision(Request $request): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:30'],
            'title' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['required', 'string', 'max:16'],
            'name' => ['required', 'string', 'max:120'],
            'plan' => ['nullable', 'string', 'max:40'],
        ]);

        $slug = StoreSlug::validate($data['slug']);
        if (! $slug['valid']) {
            return response()->json(['message' => $slug['error']], 422);
        }

        $title = trim(strip_tags($data['title']));
        $name = trim(strip_tags($data['name']));
        if ($title === '' || $name === '' || str_contains($title, '<') || str_contains($name, '<')) {
            return response()->json(['message' => 'Invalid title or name'], 422);
        }
        if (! preg_match('/^01[3-9]\d{8}$/', $data['phone'])) {
            return response()->json(['message' => 'Invalid phone'], 422);
        }

        $planSlug = $data['plan'] ?? 'free';
        $plan = StorePlan::query()->where('slug', $planSlug)->where('is_active', true)->first();
        if (! $plan) {
            return response()->json(['message' => 'Unknown plan'], 422);
        }

        if (PlatformStore::query()->where('slug', $slug['slug'])->exists()) {
            return response()->json(['message' => 'Slug is already used'], 422);
        }

        $email = strtolower($data['email']);
        $existing = User::query()->where('email', $email)->first();
        if (! $existing && User::query()->where('phone', $data['phone'])->exists()) {
            return response()->json(['message' => 'Phone is already used'], 422);
        }

        $domain = $slug['slug'].'.'.strtolower((string) config('store_platform.platform_domain'));
        $store = PlatformStore::query()->create([
            'store_plan_id' => $plan->id,
            'slug' => $slug['slug'],
            'title' => $title,
            'domain' => $domain,
            'owner_name' => $name,
            'owner_email' => $email,
            'owner_phone' => $data['phone'],
            'status' => 'pending',
            'usage_month' => now()->format('Y-m'),
        ]);

        try {
            ProvisionPlatformStore::dispatch($store->id);
        } catch (Throwable) {
            $store->refresh();

            return response()->json([
                'id' => $store->id,
                'status' => $store->status,
                'message' => 'Provisioning failed',
            ], 502);
        }

        $store->refresh();
        $token = Cache::pull(ProvisionPlatformStore::tokenCacheKey($store->id));

        return response()->json([
            'id' => $store->id,
            'status' => $store->status,
            'slug' => $store->slug,
            'domain' => $store->domain,
            'blog_id' => $store->blog_id,
            'website_id' => $store->website_id,
            'plan' => $plan->slug,
            'activated' => $store->provision_result['activated'] ?? [],
            'network_activated' => (bool) ($store->provision_result['network_activated'] ?? false),
            // Present only while the queue ran before this response (sync). Never logged.
            'license_token' => is_string($token) ? $token : null,
        ], $store->status === 'active' ? 201 : 202);
    }

    public function issueSso(Request $request, StoreSsoService $sso): JsonResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:30'],
        ]);
        $store = PlatformStore::query()->where('slug', strtolower($data['slug']))->first();
        if (! $store) {
            return response()->json(['message' => 'Store not found'], 404);
        }
        if ($store->status !== 'active' || ! $store->blog_id) {
            return response()->json(['message' => 'Store is not ready'], 409);
        }

        $issued = $sso->issue($store);

        return response()->json([
            'url' => $issued['url'],
            'expires_in' => $issued['expires_in'],
            'blog_id' => $issued['blog_id'],
            'slug' => $issued['slug'],
        ]);
    }
}
