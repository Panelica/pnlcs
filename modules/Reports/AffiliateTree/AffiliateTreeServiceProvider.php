<?php

namespace Modules\Reports\AffiliateTree;

use Illuminate\Support\ServiceProvider;

class AffiliateTreeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes.php');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'affiliatetree');
    }

    public function register(): void
    {
        //
    }
}
