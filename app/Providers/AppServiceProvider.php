<?php

namespace App\Providers;

use App\Database\PatientMySqlConnector;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton('db.connector.mysql', PatientMySqlConnector::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The same spelling as the app's own imports, or the browser asks for a file twice.
        Vite::createAssetPathsUsing(fn (string $path) => '/'.$path);
    }
}
