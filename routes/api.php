<?php

use App\Http\Controllers\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Admin\GrnController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\Customer\OrderController as CustomerOrderController;
use App\Http\Controllers\Customer\ReviewController as CustomerReviewController;
use App\Http\Controllers\Customer\WishlistController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\SubCategoryController;
use App\Http\Controllers\SupplierController;
use Illuminate\Support\Facades\Route;

//test
/*
|--------------------------------------------------------------------------
| Admin portal  (/api/admin/*)  — Sanctum token + role A
|--------------------------------------------------------------------------
*/
Route::prefix('admin')->group(function () {
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:auth');

    Route::middleware(['auth:sanctum', 'role:A'])->group(function () {
        // Account
        Route::post('/logout', [AdminAuthController::class, 'logout']);
        Route::get('/profile', [AdminAuthController::class, 'profile']);
        Route::get('/check-auth', [AdminAuthController::class, 'checkAuth']);
        Route::post('/check-auth', [AdminAuthController::class, 'checkAuth']);
        Route::post('/register', [AdminAuthController::class, 'register']); // create another admin
        Route::get('/users', [AdminAuthController::class, 'admins']);

        // Dashboard & notifications
        Route::get('/dashboard', [ReportController::class, 'dashboard']);
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead']);

        // Suppliers
        Route::get('/suppliers', [SupplierController::class, 'index']);
        Route::post('/supplier/create', [SupplierController::class, 'create']);
        Route::put('/supplier/update/{id}', [SupplierController::class, 'update']);
        Route::delete('/supplier/delete/{id}', [SupplierController::class, 'destroy']);
        Route::get('/supplier/{id}', [SupplierController::class, 'show']);
        Route::post('/supplier/update-status/{id}', [SupplierController::class, 'updateSupplierStatus']);

        // Catalogue
        Route::get('/categories', [CategoryController::class, 'index']);
        Route::post('/category/create', [CategoryController::class, 'store']);
        Route::get('/category/{id}', [CategoryController::class, 'show']);
        Route::post('/category/update/{id}', [CategoryController::class, 'update']);
        Route::delete('/category/delete/{id}', [CategoryController::class, 'destroy']);

        Route::get('/sub-categories', [SubCategoryController::class, 'index']);
        Route::post('/sub-category/create', [SubCategoryController::class, 'store']);
        Route::get('/sub-category/{id}', [SubCategoryController::class, 'show']);
        Route::post('/sub-category/update/{id}', [SubCategoryController::class, 'update']);
        Route::delete('/sub-category/delete/{id}', [SubCategoryController::class, 'destroy']);

        Route::get('/brands', [BrandController::class, 'index']);
        Route::post('/brand/create', [BrandController::class, 'store']);
        Route::get('/brand/{id}', [BrandController::class, 'show']);
        Route::post('/brand/update/{id}', [BrandController::class, 'update']);
        Route::delete('/brand/delete/{id}', [BrandController::class, 'destroy']);

        Route::get('/items', [ItemController::class, 'index']);
        Route::get('/item/{id}', [ItemController::class, 'show']);
        Route::post('/item/create', [ItemController::class, 'create']);
        Route::post('/item/update/{id}', [ItemController::class, 'update']);
        Route::delete('/item/delete/{id}', [ItemController::class, 'destroy']);
        Route::post('/item/update-status/{id}', [ItemController::class, 'updateStatus']);

        // Inventory automation
        Route::get('/inventory', [InventoryController::class, 'index']);
        Route::get('/inventory/movements', [InventoryController::class, 'movements']);
        Route::get('/inventory/alerts', [InventoryController::class, 'alerts']);
        Route::post('/inventory/alerts/{id}/resolve', [InventoryController::class, 'resolveAlert']);
        Route::post('/inventory/adjust', [InventoryController::class, 'adjust']);
        Route::post('/inventory/run-checks', [InventoryController::class, 'runChecks']);
        Route::post('/inventory/reconcile', [InventoryController::class, 'reconcile']);
        Route::get('/inventory/{itemId}/batches', [InventoryController::class, 'batches']);

        // Goods Received Notes
        Route::get('/grns', [GrnController::class, 'index']);
        Route::post('/grn/create', [GrnController::class, 'store']);
        Route::get('/grn/{id}', [GrnController::class, 'show']);

        // Orders
        Route::get('/orders', [AdminOrderController::class, 'index']);
        Route::get('/order/{id}', [AdminOrderController::class, 'show']);
        Route::post('/order/{id}/status', [AdminOrderController::class, 'updateStatus']);

        // Customers, reviews, wishlists
        Route::get('/customers', [AdminCustomerController::class, 'index']);
        Route::get('/customer/{id}', [AdminCustomerController::class, 'show']);
        Route::post('/customer/{id}/toggle-status', [AdminCustomerController::class, 'toggleStatus']);
        Route::get('/reviews', [AdminReviewController::class, 'index']);
        Route::post('/review/{id}/toggle', [AdminReviewController::class, 'toggle']);
        Route::delete('/review/{id}', [AdminReviewController::class, 'destroy']);
        Route::get('/wishlists', [AdminReviewController::class, 'wishlistInsights']);

        // Reports
        Route::get('/reports/sales', [ReportController::class, 'sales']);
        Route::get('/reports/sales/export', [ReportController::class, 'salesExport']);
        Route::get('/reports/stock', [ReportController::class, 'stock']);
        Route::get('/reports/stock/export', [ReportController::class, 'stockExport']);
        Route::get('/reports/suppliers', [ReportController::class, 'suppliers']);
        Route::get('/reports/suppliers/export', [ReportController::class, 'suppliersExport']);
    });
});

/*
|--------------------------------------------------------------------------
| Public catalogue  (/api/shop/*)
|--------------------------------------------------------------------------
*/
Route::prefix('shop')->group(function () {
    Route::get('/items', [ShopController::class, 'getItems']);
    Route::get('/categories', [ShopController::class, 'getCategories']);
    Route::get('/brands', [ShopController::class, 'getBrands']);
    Route::get('/item/{id}', [ShopController::class, 'getItemDetails']);
    Route::get('/item/{id}/reviews', [ShopController::class, 'getItemReviews']);
    Route::post('/cart/validate', [ShopController::class, 'validateCart']);
});

/*
|--------------------------------------------------------------------------
| Customer portal  (/api/customer/*)  — Sanctum token + role C
|--------------------------------------------------------------------------
*/
Route::prefix('customer')->group(function () {
    Route::post('/register', [CustomerAuthController::class, 'register'])->middleware('throttle:auth');
    Route::post('/login', [CustomerAuthController::class, 'login'])->middleware('throttle:auth');
    Route::get('/email/verify/{id}/{hash}', [CustomerAuthController::class, 'verifyEmail'])
        ->middleware(['signed', 'throttle:6,1'])->name('customer.verification.verify');

    Route::middleware(['auth:sanctum', 'role:C'])->group(function () {
        Route::get('/profile', [CustomerAuthController::class, 'profile']);
        Route::put('/profile', [CustomerAuthController::class, 'updateProfile']);
        Route::post('/change-password', [CustomerAuthController::class, 'changePassword']);
        Route::post('/email/resend', [CustomerAuthController::class, 'resendVerification'])->middleware('throttle:3,1');
        Route::post('/logout', [CustomerAuthController::class, 'logout']);

        Route::get('/orders', [CustomerOrderController::class, 'index']);
        Route::post('/orders', [CustomerOrderController::class, 'store'])->middleware('throttle:checkout');
        Route::get('/orders/{orderNumber}', [CustomerOrderController::class, 'show']);
        Route::post('/orders/{orderNumber}/cancel', [CustomerOrderController::class, 'cancel']);

        Route::get('/wishlist', [WishlistController::class, 'index']);
        Route::post('/wishlist', [WishlistController::class, 'store']);
        Route::delete('/wishlist/{itemId}', [WishlistController::class, 'destroy']);

        Route::get('/items/{itemId}/review-eligibility', [CustomerReviewController::class, 'eligibility']);
        Route::post('/items/{itemId}/reviews', [CustomerReviewController::class, 'store']);
    });
});
