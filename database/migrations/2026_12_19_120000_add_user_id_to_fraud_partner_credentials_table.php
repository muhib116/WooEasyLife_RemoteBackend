<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a merchant add their own courier login to the shared fraud-check pool.
 * Admin rows keep user_id NULL and behave exactly as before.
 *
 * Each step checks itself first, so the migration can be run again safely if
 * an earlier run stopped part way.
 */
return new class extends Migration
{
    private const TABLE = 'fraud_partner_credentials';

    private const UNIQUE = 'fraud_partner_credentials_user_courier_unique';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, 'user_id')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->after('id');
            });
        }

        if (! Schema::hasIndex(self::TABLE, self::UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                // One row per merchant per courier. NULLs (admin rows) never clash.
                $table->unique(['user_id', 'courier'], self::UNIQUE);
            });
        }

        if (! $this->hasUserForeignKey()) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'user_id')) {
            return;
        }

        // Without user_id a merchant's row would look like an admin row, and the
        // admin page could then show that merchant's password. Remove them.
        DB::table(self::TABLE)->whereNotNull('user_id')->delete();

        if ($this->hasUserForeignKey()) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropForeign(['user_id']);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::UNIQUE);
            });
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn('user_id');
        });
    }

    private function hasUserForeignKey(): bool
    {
        foreach (Schema::getForeignKeys(self::TABLE) as $foreignKey) {
            if (($foreignKey['columns'] ?? []) === ['user_id']) {
                return true;
            }
        }

        return false;
    }
};
