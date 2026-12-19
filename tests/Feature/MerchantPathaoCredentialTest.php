<?php

use App\Models\FraudPartnerCredential;
use App\Models\User;
use App\Services\FraudCheck\FraudPartnerCredentialResolver;
use App\Services\FraudCheck\PathaoFraudChecker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Hash;

const MPC_LOGIN_URL = 'https://merchant.pathao.com/api/v1/login';
const MPC_SUCCESS_URL = 'https://merchant.pathao.com/api/v1/user/success';
const MPC_ISSUE_TOKEN_URL = 'https://api-hermes.pathao.com/aladdin/api/v1/issue-token';

function mpcUser(string $role = 'user', array $extra = []): User
{
    return User::create(array_merge([
        'name' => ucfirst($role).' '.uniqid(),
        'email' => $role.'-'.uniqid().'@example.com',
        'phone' => '017'.random_int(10000000, 99999999),
        'password' => Hash::make('password'),
        'role' => $role,
        'status' => true,
    ], $extra));
}

function mpcNoEnvPathao(): void
{
    Cache::flush();
    config()->set('fraud-checker-bd-courier.pathao.user', null);
    config()->set('fraud-checker-bd-courier.pathao.password', null);
    config()->set('pathao-courier.pathao_client_id', null);
    config()->set('pathao-courier.pathao_client_secret', null);
    config()->set('pathao-courier.pathao_secret_token', null);
}

function mpcAdminRow(string $identifier, int $priority = 100): FraudPartnerCredential
{
    return FraudPartnerCredential::query()->create([
        'courier' => 'pathao',
        'label' => 'Admin',
        'identifier' => $identifier,
        'secret' => 'admin-pass',
        'is_active' => true,
        'priority' => $priority,
    ]);
}

function mpcMerchantRow(User $merchant, string $identifier, array $extra = []): FraudPartnerCredential
{
    $row = new FraudPartnerCredential;
    $row->user_id = $merchant->id;
    $row->courier = 'pathao';
    $row->label = 'Merchant: '.$merchant->name;
    $row->identifier = $identifier;
    $row->secret = 'merchant-pass';
    $row->is_active = $extra['is_active'] ?? true;
    $row->priority = $extra['priority'] ?? 100;
    $row->save();

    return $row;
}

function mpcSave(User $user, array $data = [])
{
    return test()->actingAs($user)->putJson(route('portal.profile.pathao-credential.update'), array_merge([
        'identifier' => 'Shop@Pathao.test',
        'password' => 'right-password',
    ], $data));
}

/* ---------- The shared pool ---------- */

it('adds the user_id column without touching admin rows', function () {
    expect(Schema::hasColumn('fraud_partner_credentials', 'user_id'))->toBeTrue();

    $admin = mpcAdminRow('admin@pathao.test');

    expect($admin->fresh()->user_id)->toBeNull()
        ->and($admin->fresh()->isMerchantOwned())->toBeFalse();
});

it('gives admin candidates exactly the same shape as before when no merchant row exists', function () {
    mpcNoEnvPathao();
    $row = mpcAdminRow('admin@pathao.test');

    $candidates = app(FraudPartnerCredentialResolver::class)->candidates('pathao');

    expect($candidates)->toBe([[
        'id' => $row->id,
        'courier' => 'pathao',
        'identifier' => 'admin@pathao.test',
        'password' => 'admin-pass',
        'label' => 'Admin',
        'source' => 'database',
    ]]);
});

it('lists every merchant row after the admin rows, in the same pool', function () {
    mpcNoEnvPathao();
    $adminA = mpcAdminRow('admin-a@pathao.test', 10);
    $adminB = mpcAdminRow('admin-b@pathao.test', 100);
    $one = mpcMerchantRow(mpcUser(), 'one@pathao.test');
    $two = mpcMerchantRow(mpcUser(), 'two@pathao.test');

    $candidates = app(FraudPartnerCredentialResolver::class)->candidates('pathao');

    expect(array_column($candidates, 'identifier'))->toBe([
        'admin-a@pathao.test',
        'admin-b@pathao.test',
        'one@pathao.test',
        'two@pathao.test',
    ])
        ->and($candidates[0])->not->toHaveKey('merchant_user_id')
        ->and($candidates[2]['merchant_user_id'])->toBe((int) $one->user_id)
        ->and($candidates[3]['merchant_user_id'])->toBe((int) $two->user_id);
});

it('skips a merchant row when the merchant is deleted, blocked or the admin paused it', function () {
    mpcNoEnvPathao();
    $deleted = mpcUser();
    $blocked = mpcUser();
    $paused = mpcUser();
    $ok = mpcUser();

    mpcMerchantRow($deleted, 'deleted@pathao.test');
    mpcMerchantRow($blocked, 'blocked@pathao.test');
    mpcMerchantRow($paused, 'paused@pathao.test', ['is_active' => false]);
    mpcMerchantRow($ok, 'ok@pathao.test');

    $deleted->delete(); // soft delete, as the profile "Delete Account" does
    $blocked->update(['status' => false]);

    $identifiers = array_column(app(FraudPartnerCredentialResolver::class)->candidates('pathao'), 'identifier');

    expect($identifiers)->toBe(['ok@pathao.test']);
});

it('uses a merchant login in a real Pathao check', function () {
    mpcNoEnvPathao();
    mpcMerchantRow(mpcUser(), 'shop@pathao.test');

    Http::preventStrayRequests();
    Http::fake([
        MPC_LOGIN_URL => Http::response(['access_token' => 'shop-token'], 200),
        MPC_SUCCESS_URL => Http::response(['data' => [
            'total_delivery' => 11,
            'successful_delivery' => 7,
            'failed_delivery' => 4,
        ]], 200),
    ]);

    $report = app(PathaoFraudChecker::class)->check('01770989591');

    expect($report['total_order'])->toBe(11)
        ->and($report['confirmed'])->toBe(7);
});

it('never sends a merchant login to the Hermes issue-token route', function () {
    mpcNoEnvPathao();
    config()->set('pathao-courier.pathao_client_id', 'client');
    config()->set('pathao-courier.pathao_client_secret', 'secret');
    mpcMerchantRow(mpcUser(), 'shop@pathao.test');

    Http::preventStrayRequests();
    Http::fake([
        MPC_LOGIN_URL => Http::response(['message' => 'nope'], 401),
        MPC_ISSUE_TOKEN_URL => Http::response(['access_token' => 'hermes'], 200),
        MPC_SUCCESS_URL => Http::response(['message' => 'Unauthenticated'], 401),
    ]);

    app(PathaoFraudChecker::class)->check('01770989591');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'issue-token'));
});

/* ---------- Merchant portal ---------- */

it('shows the Pathao card only to the store owner', function () {
    $owner = mpcUser('user');
    $staff = mpcUser('merchant_staff', ['merchant_user_id' => $owner->id]);

    expect(\App\Http\Controllers\Portal\PathaoCredentialController::presentFor($owner))->toBe(['saved' => false])
        ->and(\App\Http\Controllers\Portal\PathaoCredentialController::presentFor($staff))->toBeNull();
});

it('lets the owner save a login that Pathao accepts', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();

    Http::preventStrayRequests();
    Http::fake([MPC_LOGIN_URL => Http::response(['access_token' => 'fresh-token'], 200)]);

    mpcSave($owner)->assertRedirect();

    $row = FraudPartnerCredential::query()->where('user_id', $owner->id)->sole();
    $resolver = app(FraudPartnerCredentialResolver::class);

    expect($row->courier)->toBe('pathao')
        ->and($row->identifier)->toBe('shop@pathao.test')
        ->and($row->is_active)->toBeTrue()
        ->and($row->priority)->toBe(100)
        ->and($row->password)->toBe('right-password')
        ->and($row->getAttributes()['secret'])->not->toBe('right-password')
        ->and(Crypt::decryptString($row->getAttributes()['secret']))->toBe('right-password')
        ->and(Cache::get($resolver->sessionCacheKey('pathao', 'shop@pathao.test')))->toBe('fresh-token');
});

it('does not save a login Pathao rejects', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();

    Http::preventStrayRequests();
    Http::fake([MPC_LOGIN_URL => Http::response(['message' => 'Invalid credentials'], 401)]);

    mpcSave($owner, ['password' => 'wrong'])->assertStatus(422)->assertJsonValidationErrors('password');

    expect(FraudPartnerCredential::query()->count())->toBe(0);
});

it('does not save when Pathao cannot be reached, and says to try later', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();

    Http::preventStrayRequests();
    Http::fake([MPC_LOGIN_URL => Http::response('down', 503)]);

    mpcSave($owner)->assertStatus(422)->assertJsonValidationErrors('identifier');

    expect(FraudPartnerCredential::query()->count())->toBe(0);
});

it('refuses a Pathao account that is already in the pool without asking Pathao', function () {
    mpcNoEnvPathao();
    mpcAdminRow('shop@pathao.test');
    $owner = mpcUser();

    Http::preventStrayRequests();

    mpcSave($owner)->assertStatus(422)->assertJsonValidationErrors('identifier');

    expect(FraudPartnerCredential::query()->whereNotNull('user_id')->count())->toBe(0);
});

it('does not let staff save or remove the store login', function () {
    $this->seed(\Database\Seeders\RolePermissionSeeder::class);
    $owner = mpcUser();
    $role = \App\Models\Role::query()->where('scope', 'merchant')->where('slug', 'merchant-viewer')->firstOrFail();

    app(\App\Services\MerchantEmployeeService::class)->create($owner, [
        'name' => 'Staff',
        'email' => 'staff-'.uniqid().'@example.com',
        'role_id' => $role->id,
        'status' => true,
        'grant_portal_access' => true,
        'portal_password' => 'password123',
    ]);

    $staff = User::query()->where('role', 'merchant_staff')->latest('id')->firstOrFail();
    $staff->forceFill(['must_change_password' => false])->save();

    // Staff really can use the portal, so the refusal below is the owner check.
    $this->actingAs($staff)->get(route('portal.profile'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('pathaoCredential', null));

    mpcMerchantRow($owner, 'shop@pathao.test');

    Http::preventStrayRequests();

    mpcSave($staff)->assertForbidden();
    $this->actingAs($staff)->deleteJson(route('portal.profile.pathao-credential.destroy'))->assertForbidden();

    expect(FraudPartnerCredential::query()->where('user_id', $owner->id)->exists())->toBeTrue();
});

it('keeps the admin pause and priority when the merchant updates the login', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();
    mpcMerchantRow($owner, 'old@pathao.test', ['is_active' => false, 'priority' => 500]);
    Cache::put(app(FraudPartnerCredentialResolver::class)->sessionCacheKey('pathao', 'old@pathao.test'), 'old-token');

    Http::preventStrayRequests();
    Http::fake([MPC_LOGIN_URL => Http::response(['access_token' => 'new-token'], 200)]);

    mpcSave($owner, ['identifier' => 'new@pathao.test', 'password' => 'new-pass'])->assertRedirect();

    $row = FraudPartnerCredential::query()->where('user_id', $owner->id)->sole();

    expect(FraudPartnerCredential::query()->count())->toBe(1)
        ->and($row->identifier)->toBe('new@pathao.test')
        ->and($row->password)->toBe('new-pass')
        ->and($row->is_active)->toBeFalse()
        ->and($row->priority)->toBe(500)
        ->and(Cache::has(app(FraudPartnerCredentialResolver::class)->sessionCacheKey('pathao', 'old@pathao.test')))->toBeFalse();
});

it('removes only the owner\'s own row', function () {
    $owner = mpcUser();
    $other = mpcUser();
    mpcMerchantRow($owner, 'mine@pathao.test');
    mpcMerchantRow($other, 'theirs@pathao.test');
    $admin = mpcAdminRow('admin@pathao.test');

    $this->actingAs($owner)->deleteJson(route('portal.profile.pathao-credential.destroy'))->assertRedirect();

    expect(FraudPartnerCredential::query()->where('user_id', $owner->id)->exists())->toBeFalse()
        ->and(FraudPartnerCredential::query()->where('user_id', $other->id)->exists())->toBeTrue()
        ->and($admin->fresh())->not->toBeNull();
});

it('limits saves to five an hour per user', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();

    Http::fake([MPC_LOGIN_URL => Http::response(['message' => 'Invalid'], 401)]);

    foreach (range(1, 5) as $attempt) {
        mpcSave($owner, ['password' => 'guess-'.$attempt])->assertStatus(422);
    }

    mpcSave($owner, ['password' => 'guess-6'])->assertStatus(429);
});

/* ---------- Admin side ---------- */

it('never shows a merchant password to the admin and keeps the login read-only', function () {
    $admin = mpcUser('admin');
    $merchant = mpcUser();
    $row = mpcMerchantRow($merchant, 'shop@pathao.test');

    $this->actingAs($admin)->getJson(route('frauds.credentials.secret', $row->id))->assertForbidden();

    $this->actingAs($admin)->putJson(route('frauds.credentials.update', $row->id), [
        'courier' => 'steadfast',
        'identifier' => 'hijack@pathao.test',
        'secret' => 'hijack-pass',
        'label' => 'Renamed',
        'priority' => 300,
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('credential.merchant.id', $merchant->id);

    $fresh = $row->fresh();

    expect($fresh->courier)->toBe('pathao')
        ->and($fresh->identifier)->toBe('shop@pathao.test')
        ->and($fresh->password)->toBe('merchant-pass')
        ->and($fresh->label)->toBe('Renamed')
        ->and($fresh->priority)->toBe(300)
        ->and($fresh->is_active)->toBeFalse();
});

it('shows merchant rows with the merchant name on the admin credentials page', function () {
    $admin = mpcUser('admin');
    $merchant = mpcUser('user', ['name' => 'Pritilata Store']);
    mpcMerchantRow($merchant, 'shop@pathao.test');
    mpcAdminRow('admin@pathao.test', 10);

    $this->actingAs($admin)->get(route('frauds.credentials'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('FraudCheck/Credentials')
            ->where('credentials.0.merchant', null)
            ->where('credentials.1.merchant.name', 'Pritilata Store')
            ->where('credentials.1.merchant.available', true));
});

/* ---------- Production hardening ---------- */

it('accepts a Bangladeshi mobile number as the Pathao login and stores it in local form', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();

    Http::preventStrayRequests();
    Http::fake([MPC_LOGIN_URL => Http::response(['access_token' => 't'], 200)]);

    mpcSave($owner, ['identifier' => '+880 1712-345678'])->assertRedirect();

    expect(FraudPartnerCredential::query()->where('user_id', $owner->id)->value('identifier'))->toBe('01712345678');
    Http::assertSent(fn ($request) => $request['username'] === '01712345678');
});

it('rejects a login that is neither an email nor a mobile number without asking Pathao', function () {
    mpcNoEnvPathao();
    Http::preventStrayRequests();

    mpcSave(mpcUser(), ['identifier' => 'not a login'])->assertStatus(422)->assertJsonValidationErrors('identifier');

    expect(FraudPartnerCredential::query()->count())->toBe(0);
});

it('says try later, not wrong password, while that exact login is resting', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();
    app(\App\Services\FraudCheck\CourierLoginGuard::class)->rest('pathao', [
        'identifier' => 'shop@pathao.test',
        'password' => 'right-password',
    ], 300);

    Http::preventStrayRequests();

    mpcSave($owner)->assertStatus(422)->assertJsonValidationErrors('identifier');
});

it('does not hang on a slow Pathao: one try, no retries', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();

    $calls = 0;
    Http::fake([MPC_LOGIN_URL => function () use (&$calls) {
        $calls++;

        throw new \Illuminate\Http\Client\ConnectionException('timed out');
    }]);

    mpcSave($owner)->assertStatus(422)->assertJsonValidationErrors('identifier');

    expect($calls)->toBe(1);
    expect(FraudPartnerCredential::query()->count())->toBe(0);
});

it('turns a double-click race on the unique index into a normal message, not a 500', function () {
    mpcNoEnvPathao();
    $owner = mpcUser();
    $other = mpcUser();

    Http::fake([MPC_LOGIN_URL => function () use ($other) {
        // Another store saves the same login while Pathao is answering us.
        mpcMerchantRow($other, 'shop@pathao.test');

        return Http::response(['access_token' => 't'], 200);
    }]);

    mpcSave($owner)->assertStatus(422)->assertJsonValidationErrors('identifier');

    expect(FraudPartnerCredential::query()->where('user_id', $owner->id)->exists())->toBeFalse();
});

it('lets a merchant be force-deleted even with a saved login (the row goes with them)', function () {
    $owner = mpcUser();
    mpcMerchantRow($owner, 'shop@pathao.test');

    $owner->forceDelete();

    expect(FraudPartnerCredential::query()->count())->toBe(0);
});

it('can run the migration again after a partial run and roll it back', function () {
    $migration = require database_path('migrations/2026_12_19_120000_add_user_id_to_fraud_partner_credentials_table.php');
    $admin = mpcAdminRow('admin@pathao.test');

    mpcMerchantRow(mpcUser(), 'shop@pathao.test');

    $migration->up(); // already applied: nothing to do, no error

    $migration->down();
    // A merchant row must not survive as an "admin" row after a rollback.
    expect(FraudPartnerCredential::query()->pluck('identifier')->all())->toBe(['admin@pathao.test']);

    expect(Schema::hasColumn('fraud_partner_credentials', 'user_id'))->toBeFalse()
        ->and($admin->fresh())->not->toBeNull();

    // Partial state: only the column exists, as if a run stopped part way.
    Schema::table('fraud_partner_credentials', fn ($table) => $table->unsignedBigInteger('user_id')->nullable()->after('id'));
    $migration->up();

    expect(Schema::hasIndex('fraud_partner_credentials', 'fraud_partner_credentials_user_courier_unique'))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('fraud_partner_credentials'))->pluck('columns')->all())->toContain(['user_id'])
        ->and($admin->fresh()->user_id)->toBeNull();
});
