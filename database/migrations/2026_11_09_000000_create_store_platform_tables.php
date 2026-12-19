<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive store product line. Does not alter package_hubs, user_packages,
 * websites, or personal_access_tokens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_plans', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->unsignedInteger('product_limit')->nullable();
            $table->unsignedInteger('orders_per_month')->nullable();
            $table->unsignedInteger('staff_limit')->nullable();
            $table->unsignedInteger('fraud_checks_per_month')->nullable();
            $table->unsignedSmallInteger('grace_days')->default(3);
            $table->boolean('custom_domain')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $now = now();
        foreach (config('store_platform.plans') as $slug => $plan) {
            DB::table('store_plans')->insert([
                'slug' => $slug,
                'name' => $plan['name'],
                'product_limit' => $plan['product_limit'],
                'orders_per_month' => $plan['orders_per_month'],
                'staff_limit' => $plan['staff_limit'],
                'fraud_checks_per_month' => $plan['fraud_checks_per_month'],
                'grace_days' => $plan['grace_days'],
                'custom_domain' => $plan['custom_domain'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Schema::create('platform_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('store_plan_id')->constrained('store_plans');
            $table->unsignedBigInteger('website_id')->nullable()->index();
            $table->unsignedBigInteger('access_token_id')->nullable()->unique();
            $table->string('slug')->unique();
            $table->string('title');
            $table->string('domain')->unique();
            $table->unsignedBigInteger('blog_id')->nullable();
            $table->string('wp_user_login')->nullable();
            $table->string('owner_name');
            $table->string('owner_email');
            $table->string('owner_phone', 16);
            $table->string('status', 20)->default('pending')->index();
            $table->char('usage_month', 7)->nullable();
            $table->unsignedInteger('orders_count')->default(0);
            $table->unsignedInteger('fraud_count')->default(0);
            $table->unsignedInteger('product_count')->default(0);
            $table->unsignedInteger('staff_count')->default(0);
            $table->timestamp('grace_started_at')->nullable();
            $table->timestamp('provisioned_at')->nullable();
            $table->json('provision_result')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('store_sso_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('platform_store_id')->constrained('platform_stores')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->unsignedBigInteger('blog_id');
            $table->string('slug');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_sso_tokens');
        Schema::dropIfExists('platform_stores');
        Schema::dropIfExists('store_plans');
    }
};
