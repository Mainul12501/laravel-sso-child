<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Parent-issued super_admin bypasses all local Spatie permission checks.
        Gate::before(function ($user, $ability) {
            if (in_array('super_admin', $user->global_roles ?? [], true)) {
                return true;
            }

            return null;
        });
    }
}
