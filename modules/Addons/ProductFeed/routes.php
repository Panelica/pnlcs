<?php

use Illuminate\Support\Facades\Route;
use Modules\Addons\ProductFeed\Http\Controllers\ProductFeedController;

Route::middleware('throttle:60,1')
    ->get('feed/products.json', [ProductFeedController::class, 'products'])
    ->name('productfeed.products');
