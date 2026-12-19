<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        \App\Http\Middleware\TrackRouteHit::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\PartitionPanelSession::class,
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            // Cache/fraud runtime overrides load once in AppServiceProvider::boot (avoid per-request DB).
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\ClearMerchantFromAdminLogin::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\SetReferrerPolicy::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \App\Http\Middleware\ForceJsonResponse::class,
            // Cache/fraud runtime overrides load once in AppServiceProvider::boot (avoid per-request DB).
            \App\Http\Middleware\ApiThrottleUnlessPluginUpdate::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Illuminate\Http\Middleware\HandleCors::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used instead of class names to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'throttle.named' => \App\Http\Middleware\NamedThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'check.token' => \App\Http\Middleware\CustomAuthMiddleware::class,
        'check.tokenDomain' => \App\Http\Middleware\ValidateTokenDomain::class,
        'auth.packageRenewal' => \App\Http\Middleware\AuthenticatePackageRenewal::class,
        'check.fraudWhitelist' => \App\Http\Middleware\ValidateWhitelistedFraudDomain::class,
        'store.hmac' => \App\Http\Middleware\VerifyStoreHmac::class,
        'auth.active' => \App\Http\Middleware\EnsureActiveAuthenticatedUser::class,
        'permission' => \App\Http\Middleware\EnsurePermission::class,
        'platform.admin' => \App\Http\Middleware\EnsurePlatformAdmin::class,
        'merchant.portal' => \App\Http\Middleware\EnsureMerchantPortalAccess::class,
        'courier.history' => \App\Http\Middleware\EnsureCourierHistoryEnabled::class,
        'password.changed' => \App\Http\Middleware\EnsurePasswordIsChanged::class,
        'plugin.upload' => \App\Http\Middleware\EnsurePluginUploadApiKey::class,
    ];
}
