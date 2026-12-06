<?php
namespace App\Providers;
use Illuminate\Support\ServiceProvider;
class AppServiceProvider extends ServiceProvider {
    public function register(): void {
        $this->app->scoped(\App\Domain\Organizations\TenantContext::class);
    }
    public function boot(): void {}
}
