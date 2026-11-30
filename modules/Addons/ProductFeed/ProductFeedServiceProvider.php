<?php

namespace Modules\Addons\ProductFeed;

use Illuminate\Support\ServiceProvider;

class ProductFeedServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes.php');
        $this->loadTranslationsFrom(__DIR__.'/lang', 'product-feed');
    }
}
