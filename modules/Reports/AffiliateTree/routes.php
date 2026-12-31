<?php

use Illuminate\Support\Facades\Route;
use Modules\Reports\AffiliateTree\Http\Admin\AffiliateTreeController;

Route::middleware(['web', 'admin.permission:manage_affiliates'])->group(function () {
    Route::get('admin/affiliate-tree', [AffiliateTreeController::class, 'index'])->name('admin.affiliate-tree.index');
});
