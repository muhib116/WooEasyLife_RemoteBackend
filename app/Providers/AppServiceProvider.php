<?php

namespace App\Providers;

use App\Services\BlogAi\BlogAiRuntimeConfig;
use App\Services\Store\StoreProvisioner;
use App\Services\Store\StubStoreProvisioner;
use App\Services\CacheRuntimeConfig;
use App\Services\FraudCheck\BulkFraudRuntimeSettings;
use App\Services\FraudCheck\CourierCallContext;
use App\Services\FraudCheck\CourierPace;
use App\Services\FraudCheck\FraudCheckQuotaSettings;
use App\Services\OrderIntelligence\FraudCheckRuntimeConfig;
use App\Services\SubscriptionNotificationRuntimeConfig;
use App\WiseAi\Knowledge\Search\KnowledgeSearchManager;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(KnowledgeSearchManager::class);
        $this->app->singleton(CourierCallContext::class);
        $this->app->singleton(CourierPace::class);
        $this->app->bind(StoreProvisioner::class, function ($app) {
            $driver = (string) config('store_platform.provision_driver');
            if ($driver !== 'stub') {
                throw new \RuntimeException('Store provision driver "'.$driver.'" is not available. Use stub until the VPS driver exists.');
            }

            return $app->make(StubStoreProvisioner::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // MySQL utf8mb4 index limit (1000 bytes on older MariaDB/MySQL)
        Schema::defaultStringLength(191);

        // Do not Vite::prefetch() sitewide. Prefetch dumps hundreds of admin/auth
        // chunk URLs into every marketing HTML response; Semrush then flags those
        // URLs as "broken JS/CSS" after each hashed deploy removes the prior build.

        try {
            $this->app->make(FraudCheckRuntimeConfig::class)->applyOverrides();
        } catch (\Throwable) {
            // Table may not exist yet during early migrate / install.
        }

        try {
            $this->app->make(FraudCheckQuotaSettings::class)->applyOverrides();
        } catch (\Throwable) {
            // Table may not exist yet during early migrate / install.
        }

        try {
            $this->app->make(BulkFraudRuntimeSettings::class)->applyOverrides();
        } catch (\Throwable) {
            // Table may not exist yet during early migrate / install.
        }

        try {
            $this->app->make(CacheRuntimeConfig::class)->applyOverrides();
        } catch (\Throwable) {
            // Table may not exist yet during early migrate / install.
        }

        try {
            $this->app->make(BlogAiRuntimeConfig::class)->applyOverrides();
        } catch (\Throwable) {
            // Table may not exist yet during early migrate / install.
        }

        try {
            $this->app->make(SubscriptionNotificationRuntimeConfig::class)->applyOverrides();
        } catch (\Throwable) {
            // Table may not exist yet during early migrate / install.
        }
    }
}
