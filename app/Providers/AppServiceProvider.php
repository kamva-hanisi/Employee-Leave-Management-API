<?php

namespace App\Providers;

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
        \Illuminate\Auth\Notifications\ResetPassword::createUrlUsing(function ($user, string $token): string {
            $frontend = config('app.frontend_url') ?: config('app.url');

            return rtrim($frontend, '/').'/?'.http_build_query([
                'reset_token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);
        });
    }
}
