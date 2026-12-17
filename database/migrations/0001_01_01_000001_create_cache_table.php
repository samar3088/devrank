<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel's standard cache tables. `.env.example` uses CACHE_STORE=database,
 * but this migration was missing, so a fresh install failed on the first cache
 * call (Spatie's permission cache). Guarded so it is a no-op on databases that
 * already have the tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Already present on databases where the tables were created by hand:
        // leave them alone here AND on rollback (see down()).
        if (! Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration')->index();
            });
        }

        if (! Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration')->index();
            });
        }
    }

    public function down(): void
    {
        // Deliberately a no-op: this migration only fills a gap, and on an
        // existing database the cache tables may predate it. Dropping them on
        // rollback would break CACHE_STORE=database.
    }
};
