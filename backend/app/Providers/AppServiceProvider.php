<?php

namespace App\Providers;

use App\Support\TenantContext;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One company per request or job: a scoped instance is forgotten between queued jobs (R-08).
        $this->app->scoped(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // GET /up answers 200 only when MySQL and Redis both answer; a throw here makes it 500.
        Event::listen(DiagnosingHealth::class, function (): void {
            DB::select('select 1');
            Redis::connection()->ping();
        });
    }
}
