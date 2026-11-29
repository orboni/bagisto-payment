<?php

namespace Orboni\Bagisto\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Orboni\Bagisto\Console\CheckPayments;
use Orboni\Bagisto\Http\Middleware\KeepSavedSecrets;
use Orboni\Bagisto\Listeners\CloseOnCancel;
use Orboni\Bagisto\Settings;
use Orboni\OrboniClient;

class OrboniServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__).'/Config/payment-methods.php', 'payment_methods');
        $this->mergeConfigFrom(dirname(__DIR__).'/Config/system.php', 'core');

        // Made anew each time, from the settings as they are then.
        $this->app->bind(OrboniClient::class, static fn () => Settings::makeClient());
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(dirname(__DIR__).'/Routes/web.php');
        $this->loadMigrationsFrom(dirname(__DIR__).'/Database/Migrations');
        $this->loadTranslationsFrom(dirname(__DIR__).'/Resources/lang', 'orboni');
        $this->loadViewsFrom(dirname(__DIR__).'/Resources/views', 'orboni');

        // Added to the route that saves the admin's settings when a request
        // matches it, so that it is there with the routes cached too. Last of
        // the route's own: the admin is signed in by then, and a refused
        // secret goes back to the form with its sentence.
        Event::listen(RouteMatched::class, static function (RouteMatched $event): void {
            if ($event->route->getName() === KeepSavedSecrets::ROUTE && ! in_array(KeepSavedSecrets::class, $event->route->middleware(), true)) {
                $event->route->middleware(KeepSavedSecrets::class);
            }
        });

        Event::listen('sales.order.cancel.after', [CloseOnCancel::class, 'handle']);

        if ($this->app->runningInConsole()) {
            $this->commands([CheckPayments::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('orboni:check')->everyTenMinutes()->withoutOverlapping(30);
        });
    }
}
