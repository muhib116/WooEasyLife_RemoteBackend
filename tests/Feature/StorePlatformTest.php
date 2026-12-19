<?php

namespace Tests\Feature;

use App\Models\PackageHub;
use App\Models\PlatformStore;
use App\Models\User;
use App\Models\UserPackage;
use App\Models\Website;
use App\Services\OrderIntelligence\FraudCheckCoordinator;
use App\Services\Store\StoreHmac;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StorePlatformTest extends TestCase
{
    use RefreshDatabase;

    private const PROVISION_SECRET = 'test-provision-secret';

    private const SSO_SECRET = 'test-sso-secret';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'store_platform.provision_secret' => self::PROVISION_SECRET,
            'store_platform.sso_secret' => self::SSO_SECRET,
            'store_platform.allowlist' => ['wsh-local', 'wsh-store'],
            'store_platform.provision_driver' => 'stub',
            'store_platform.platform_domain' => 'wooeasylife.test',
            'store_platform.scheme' => 'https',
            'store_platform.sso_ttl' => 60,
            'fraud_check.plugin_free_checks_without_steadfast' => 1,
        ]);
    }

    public function test_signed_provision_seeds_a_store_license_without_a_legacy_package(): void
    {
        $beforePackages = UserPackage::query()->count();

        $response = $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local');

        $response->assertCreated();
        $response->assertJsonPath('status', 'active');
        $response->assertJsonPath('slug', 'rahim');
        $response->assertJsonPath('domain', 'rahim.wooeasylife.test');
        $response->assertJsonPath('network_activated', false);
        $response->assertJsonPath('plan', 'free');
        $this->assertNotEmpty($response->json('license_token'));
        $this->assertContains('woocommerce', $response->json('activated'));
        $this->assertContains('woo-easy-life', $response->json('activated'));
        $this->assertGreaterThanOrEqual(1_000_000, (int) $response->json('blog_id'));

        $store = PlatformStore::query()->where('slug', 'rahim')->firstOrFail();
        $this->assertSame('active', $store->status);
        $this->assertNotNull($store->access_token_id);
        $this->assertNotNull($store->website_id);
        $this->assertSame(1, (int) $store->staff_count);
        $this->assertSame($beforePackages, UserPackage::query()->count());
        $this->assertSame('rahim.wooeasylife.test', Website::query()->find($store->website_id)->domain);
        $this->assertNull($store->accessToken->user_package_id);
    }

    public function test_provision_rejects_bad_signatures_and_phishing_slugs(): void
    {
        $this->signed('POST', '/api/stores/provision', $this->payload(), 'nope', 'wsh-local')->assertUnauthorized();
        $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'stranger')->assertForbidden();
        $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local', time() - 3600)->assertUnauthorized();

        $stamp = time();
        $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local', $stamp)->assertCreated();
        $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local', $stamp)->assertStatus(409);
        $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local', $stamp + 1)->assertStatus(422);

        $this->signed('POST', '/api/stores/provision', $this->payload('bkash-shop', 'bkash@example.com', '01712345678'), self::PROVISION_SECRET, 'wsh-local')
            ->assertStatus(422);
        $this->assertSame(0, PlatformStore::query()->where('slug', 'bkash-shop')->count());
    }

    public function test_existing_wel_customer_keeps_their_package_when_a_store_is_added(): void
    {
        $user = User::query()->create([
            'name' => 'Legacy',
            'email' => 'rahim@example.com',
            'phone' => '01755555555',
            'password' => Hash::make('password'),
            'role' => 'user',
            'status' => true,
        ]);
        $hub = PackageHub::query()->create([
            'title' => 'Standard',
            'per_order_rate' => 1,
            'is_active' => true,
        ]);
        UserPackage::query()->create([
            'title' => 'Standard',
            'domain' => 'shop.example.com',
            'user_id' => $user->id,
            'package_hub_id' => $hub->id,
            'total_order_can_handle' => 100,
            'remaining_order' => 100,
            'total_order_handled' => 0,
            'per_order_rate' => 1,
            'total_cost' => 100,
            'transaction_charge' => 0,
            'is_active' => true,
        ]);

        $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local')->assertCreated();

        $this->assertSame(1, UserPackage::query()->where('user_id', $user->id)->count());
        $this->assertSame('shop.example.com', UserPackage::query()->where('user_id', $user->id)->value('domain'));
        $this->assertSame((int) $user->id, (int) PlatformStore::query()->where('slug', 'rahim')->value('user_id'));
        $this->assertSame(1, User::query()->where('email', 'rahim@example.com')->count());
    }

    public function test_sso_token_is_single_use_and_bound_to_blog_and_slug(): void
    {
        $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local', time())->assertCreated();
        $store = PlatformStore::query()->where('slug', 'rahim')->firstOrFail();
        $t = time();

        $issued = $this->signed('POST', '/api/stores/sso', ['slug' => 'rahim'], self::PROVISION_SECRET, 'wsh-local', $t);
        $issued->assertOk();
        $token = $this->tokenFromUrl((string) $issued->json('url'));

        $this->consume($token, (int) $store->blog_id, 'rahim', $t + 1)->assertOk()->assertJsonPath('login', 'rahim');
        $this->consume($token, (int) $store->blog_id, 'rahim', $t + 2)->assertStatus(410);

        $again = $this->signed('POST', '/api/stores/sso', ['slug' => 'rahim'], self::PROVISION_SECRET, 'wsh-local', $t + 3);
        $again->assertOk();
        $second = $this->tokenFromUrl((string) $again->json('url'));
        $this->consume($second, (int) $store->blog_id + 1, 'rahim', $t + 4)->assertForbidden();
        $this->consume($second, (int) $store->blog_id, 'other', $t + 5)->assertForbidden();
        $this->consume($second, (int) $store->blog_id, 'rahim', $t + 6)->assertOk();

        $thirdIssue = $this->signed('POST', '/api/stores/sso', ['slug' => 'rahim'], self::PROVISION_SECRET, 'wsh-local', $t + 7);
        $third = $this->tokenFromUrl((string) $thirdIssue->json('url'));
        Carbon::setTestNow(now()->addSeconds(61));
        try {
            $this->consume($third, (int) $store->blog_id, 'rahim', $t + 8)->assertStatus(410);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_store_license_uses_the_monthly_fraud_cap_and_legacy_tokens_keep_the_daily_cap(): void
    {
        $this->mockFraudReport();
        $created = $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local');
        $created->assertCreated();
        $token = (string) $created->json('license_token');
        $store = PlatformStore::query()->where('slug', 'rahim')->firstOrFail();
        $store->plan->forceFill(['fraud_checks_per_month' => 2])->save();

        $this->fraud($token, 'https://rahim.wooeasylife.test')->assertOk();
        $this->fraud($token, 'https://rahim.wooeasylife.test')->assertOk();
        $this->fraud($token, 'https://rahim.wooeasylife.test')
            ->assertStatus(429)
            ->assertJsonPath('code', 'store_fraud_quota');
        $this->assertSame(2, (int) $store->fresh()->fraud_count);

        $legacy = $this->legacyToken('shop.example.com');
        $this->fraud($legacy, 'https://shop.example.com')->assertOk();
        $this->fraud($legacy, 'https://shop.example.com')
            ->assertStatus(429)
            ->assertJsonPath('code', 'steadfast_credentials_required');
    }

    public function test_order_grace_then_block_and_product_and_staff_caps(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-10 12:00:00'));
        $created = $this->signed('POST', '/api/stores/provision', $this->payload(), self::PROVISION_SECRET, 'wsh-local');
        $token = (string) $created->json('license_token');
        $store = PlatformStore::query()->where('slug', 'rahim')->firstOrFail();
        $store->plan->forceFill([
            'orders_per_month' => 2,
            'grace_days' => 3,
            'product_limit' => 1,
            'staff_limit' => 1,
        ])->save();

        $origin = 'https://rahim.wooeasylife.test';
        $this->usage($token, $origin, '/api/store/orders/commit')->assertOk()->assertJsonPath('code', 'ok');
        $this->usage($token, $origin, '/api/store/orders/commit')->assertOk();
        $this->usage($token, $origin, '/api/store/orders/commit')->assertOk()->assertJsonPath('code', 'grace');
        $this->assertSame('grace', $store->fresh()->status);

        Carbon::setTestNow(now()->addDays(3)->addMinute());
        try {
            $this->usage($token, $origin, '/api/store/orders/commit')
                ->assertStatus(429)
                ->assertJsonPath('code', 'orders_blocked');
            $this->assertSame('blocked', $store->fresh()->status);

            Carbon::setTestNow(now()->addMonth()->startOfMonth());
            $this->usage($token, $origin, '/api/store/orders/commit')->assertOk()->assertJsonPath('code', 'ok');
            $this->assertSame('active', $store->fresh()->status);
        } finally {
            Carbon::setTestNow();
        }

        $this->usage($token, $origin, '/api/store/products', ['op' => 'add'])->assertOk();
        $this->usage($token, $origin, '/api/store/products', ['op' => 'add'])->assertStatus(429)->assertJsonPath('code', 'product_limit');
        $this->usage($token, $origin, '/api/store/staff', ['op' => 'add'])->assertStatus(429)->assertJsonPath('code', 'staff_limit');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function signed(string $method, string $uri, array $payload, string $secret, string $caller, ?int $timestamp = null)
    {
        $body = json_encode($payload);
        $timestamp = (string) ($timestamp ?? time());
        $headers = [
            'X-Wsh-Caller' => $caller,
            'X-Wsh-Timestamp' => $timestamp,
            'X-Wsh-Signature' => StoreHmac::sign($secret, $caller, $timestamp, (string) $body),
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    private function consume(string $token, int $blogId, string $slug, ?int $timestamp = null)
    {
        return $this->signed('POST', '/api/stores/sso/consume', [
            'token' => $token,
            'blog_id' => $blogId,
            'slug' => $slug,
        ], self::SSO_SECRET, 'wsh-store', $timestamp);
    }

    private function fraud(string $token, string $origin)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Origin' => $origin,
        ])->postJson('/api/fraud-check', ['phone' => '01770989591']);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function usage(string $token, string $origin, string $uri, array $body = [])
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Origin' => $origin,
        ])->postJson($uri, $body);
    }

    private function payload(string $slug = 'rahim', string $email = 'rahim@example.com', string $phone = '01711111111'): array
    {
        return [
            'slug' => $slug,
            'title' => 'রহিমের স্টোর',
            'email' => $email,
            'phone' => $phone,
            'name' => 'Rahim',
            'plan' => 'free',
        ];
    }

    private function tokenFromUrl(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) ($query['token'] ?? '');
    }

    private function legacyToken(string $domain): string
    {
        $user = User::query()->create([
            'name' => 'Legacy merchant',
            'email' => 'legacy-'.uniqid().'@example.com',
            'phone' => '018'.random_int(10000000, 99999999),
            'password' => Hash::make('password'),
            'role' => 'user',
            'status' => true,
        ]);
        $plain = 'legacy-'.bin2hex(random_bytes(16));
        \App\Models\AccessToken::unguarded(function () use ($user, $plain, $domain) {
            \App\Models\AccessToken::query()->create([
                'tokenable_type' => User::class,
                'tokenable_id' => $user->id,
                'name' => 'Legacy',
                'token' => hash('sha256', $plain),
                'domain' => $domain,
                'status' => true,
            ]);
        });

        return $plain;
    }

    private function mockFraudReport(): void
    {
        $this->mock(FraudCheckCoordinator::class, function ($mock) {
            $mock->shouldReceive('checkSingle')->andReturn([
                'total_order' => 0,
                'confirmed' => 0,
                'frauds' => [],
                'cancel' => 0,
                'success_rate' => '0%',
                'courier' => [],
            ]);
        });
    }
}
