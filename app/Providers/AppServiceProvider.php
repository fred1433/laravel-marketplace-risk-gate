<?php

namespace App\Providers;

use App\Inbound\InboundPlanGateway;
use App\Inbound\SimulatedInboundGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Demo only: there is no real marketplace adapter and no credentials in this repository.
        $this->app->singleton(InboundPlanGateway::class, SimulatedInboundGateway::class);
    }

    public function boot(): void
    {
        config(['pricing.season_floor_percent.FW25' => 60]);
    }
}
