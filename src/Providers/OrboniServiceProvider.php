<?php

namespace Orboni\Bagisto\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Orboni\Bagisto\Console\CheckPayments;
use Orboni\Bagisto\Http\Middleware\KeepSavedSecrets;
use Orboni\Bagisto\Listeners\CloseOnCancel;

class OrboniServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/Config/payment-methods.php', 'payment_methods');
        $this->mergeConfigFrom(dirname(__DIR__).'/Config/system.php', 'core');
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Routes/web.php');
        $this->loadMigrationsFrom(dirname(__DIR__).'/Database/Migrations');
        $this->loadTranslationsFrom(dirname(__DIR__).'/Resources/lang', 'orboni');
        $this->loadViewsFrom(dirname(__DIR__).'/Resources/views', 'orboni');

        // In the web group, after the session: a refused secret goes back to the form with its sentence.
        $this->app->make(Router::class)->pushMiddlewareToGroup('web', KeepSavedSecrets::class);

        Event::listen('sales.order.cancel.after', [CloseOnCancel::class, 'handle']);

        if ($this->app->runningInConsole()) {
            $this->commands([CheckPayments::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('orboni:check')->everyTenMinutes()->withoutOverlapping(30);
        });
    }
}
