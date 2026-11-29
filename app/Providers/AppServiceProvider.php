<?php

namespace App\Providers;

use App\Auth\FileUserStore;
use App\Models\InternshipRegistration;
use App\Models\StaffRegistration;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(FileUserStore::class, function ($app): FileUserStore {
            return new FileUserStore($app['config']['auth.legacy_users_file']);
        });
    }

    public function boot(): void
    {
        Relation::morphMap([
            'staff' => StaffRegistration::class,
            'internship' => InternshipRegistration::class,
        ]);
    }
}
