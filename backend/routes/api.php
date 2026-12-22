<?php

use App\Http\Controllers\AddressController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CashierPreparationController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\CustomerOrderController;
use App\Http\Controllers\CustomerProfileController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\ManagerCoverageController;
use App\Http\Controllers\ManagerInventoryController;
use App\Http\Controllers\ManagerIngredientImportController;
use App\Http\Controllers\ManagerLocationController;
use App\Http\Controllers\ManagerOperationsController;
use App\Http\Controllers\ManagerProductCatalogController;
use App\Http\Controllers\ManagerReportsController;
use App\Http\Controllers\ManagerStaffController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrderLifecycleController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductImageController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\RefundController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'message' => 'API is running',
    ]);
});

Route::get('/products', [CatalogController::class, 'index']);
Route::get('/products/categories', [CatalogController::class, 'categories']);
Route::get('/products/images/{filename}', [ProductImageController::class, 'show'])
    ->where('filename', '[A-Za-z0-9.-]+');
Route::get('/products/{product}', [CatalogController::class, 'show'])->whereNumber('product');
Route::get('/delivery/barangays', [AddressController::class, 'barangays']);
Route::get('/payment-instructions/gcash', [PaymentController::class, 'instructions']);
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:6,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:6,1');

Route::middleware(['auth:sanctum', 'account.session'])->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::put('/account/password', [AuthController::class, 'updatePassword'])->name('account.password');
    Route::get('/account/profile', [CustomerProfileController::class, 'show']);
    Route::put('/account/profile', [CustomerProfileController::class, 'update']);
    Route::get('/orders', [CustomerOrderController::class, 'index']);
    Route::get('/orders/{order}', [CustomerOrderController::class, 'show']);
    Route::post('/orders/{order}/reorder', [CustomerOrderController::class, 'reorder']);
    Route::get('/manager/overview', [ManagerOperationsController::class, 'overview']);
    Route::get('/manager/orders', [ManagerOperationsController::class, 'orders']);
    Route::put('/manager/orders/{order}/assignment', [ManagerOperationsController::class, 'reassignOrder'])
        ->whereNumber('order');
    Route::get('/manager/refunds', [ManagerOperationsController::class, 'refunds']);
    Route::get('/manager/reports', [ManagerReportsController::class, 'index']);
    Route::get('/manager/reports/export', [ManagerReportsController::class, 'export']);
    Route::get('/manager/settings', [ManagerOperationsController::class, 'settings']);
    Route::put('/manager/settings/minimum-order', [ManagerOperationsController::class, 'updateMinimumOrder']);
    Route::put('/manager/settings/gcash-instructions', [ManagerOperationsController::class, 'updateGcashInstructions']);
    Route::get('/manager/locations', [ManagerLocationController::class, 'index']);
    Route::post('/manager/locations', [ManagerLocationController::class, 'storeLocation']);
    Route::put('/manager/locations/{location}', [ManagerLocationController::class, 'updateLocation'])->whereNumber('location');
    Route::post('/manager/mobile-carts', [ManagerLocationController::class, 'storeMobileCart']);
    Route::put('/manager/mobile-carts/{mobileCart}', [ManagerLocationController::class, 'updateMobileCart'])->whereNumber('mobileCart');
    Route::post('/manager/deployments', [ManagerLocationController::class, 'storeDeployment']);
    Route::put('/manager/deployments/{deployment}', [ManagerLocationController::class, 'updateDeployment'])->whereNumber('deployment');
    Route::post('/manager/deployments/{deployment}/{action}', [ManagerLocationController::class, 'changeDeploymentStatus'])
        ->whereNumber('deployment')
        ->whereIn('action', ['activate', 'cancel', 'close']);
    Route::get('/manager/inventory', [ManagerInventoryController::class, 'index']);
    Route::post('/manager/inventory/receipts', [ManagerInventoryController::class, 'receive']);
    Route::post('/manager/inventory/transfers', [ManagerInventoryController::class, 'transfer']);
    Route::post('/manager/inventory/adjustments', [ManagerInventoryController::class, 'adjustCount']);
    Route::get('/manager/products', [ManagerProductCatalogController::class, 'index']);
    Route::get('/manager/products/export', [ManagerProductCatalogController::class, 'export']);
    Route::post('/manager/products/import', [ManagerProductCatalogController::class, 'import']);
    Route::post('/manager/products', [ManagerProductCatalogController::class, 'store']);
    Route::put('/manager/products/{product}', [ManagerProductCatalogController::class, 'update'])
        ->whereNumber('product');
    Route::delete('/manager/products/{product}', [ManagerProductCatalogController::class, 'destroy'])
        ->whereNumber('product');
    Route::post('/manager/product-categories', [ManagerProductCatalogController::class, 'storeCategory']);
    Route::post('/manager/ingredients', [ManagerProductCatalogController::class, 'storeIngredient']);
    Route::get('/manager/ingredients/export', [ManagerIngredientImportController::class, 'export']);
    Route::post('/manager/ingredients/import', [ManagerIngredientImportController::class, 'import']);
    Route::get('/manager/staff', [ManagerStaffController::class, 'index']);
    Route::post('/manager/staff', [ManagerStaffController::class, 'store']);
    Route::put('/manager/staff/{employee}/role', [ManagerStaffController::class, 'updateRole'])
        ->whereNumber('employee');
    Route::post('/manager/staff/{employee}/deactivate', [ManagerStaffController::class, 'deactivate'])
        ->whereNumber('employee');
    Route::post('/manager/staff/{employee}/locations', [ManagerStaffController::class, 'assignLocation'])->whereNumber('employee');
    Route::delete('/manager/staff/{employee}/locations/{location}', [ManagerStaffController::class, 'revokeLocation'])
        ->whereNumber('employee')
        ->whereNumber('location');
    Route::get('/manager/delivery-zones', [ManagerCoverageController::class, 'index']);
    Route::post('/manager/delivery-zones', [ManagerCoverageController::class, 'storeZone']);
    Route::put('/manager/delivery-zones/{zone}', [ManagerCoverageController::class, 'updateZone'])
        ->whereNumber('zone');
    Route::post('/manager/barangays', [ManagerCoverageController::class, 'storeBarangay']);
    Route::put('/manager/barangays/{barangay}', [ManagerCoverageController::class, 'updateBarangay'])
        ->whereNumber('barangay');
    Route::get('/cashier/preparation-orders', [CashierPreparationController::class, 'orders']);
    Route::get('/cart', [CartController::class, 'show']);
    Route::post('/cart/items', [CartController::class, 'storeItem']);
    Route::patch('/cart/items/{cartItem}', [CartController::class, 'updateItem']);
    Route::delete('/cart/items/{cartItem}', [CartController::class, 'destroyItem']);
    Route::get('/addresses', [AddressController::class, 'index']);
    Route::post('/addresses/geocode', [AddressController::class, 'geocode']);
    Route::post('/addresses', [AddressController::class, 'store']);
    Route::put('/addresses/{address}', [AddressController::class, 'update']);
    Route::patch('/addresses/{address}/default', [AddressController::class, 'setDefault']);
    Route::post('/checkout/quote', [CheckoutController::class, 'quote']);
    Route::post('/checkout', [CheckoutController::class, 'store']);
    Route::get('/pos/locations', [PosController::class, 'locations']);
    Route::get('/pos/customers', [PosController::class, 'customers']);
    Route::get('/pos/dashboard', [PosController::class, 'dashboard']);
    Route::get('/pos/orders', [PosController::class, 'orders']);
    Route::post('/pos/orders', [PosController::class, 'store']);
    Route::post('/pos/orders/{order}/cancel-payment', [PosController::class, 'cancelPendingGcash']);
    Route::post('/pos/orders/{order}/gcash-attempt', [PaymentController::class, 'submitPosGcash']);
    Route::post('/manager/pos/orders/{order}/void', [PosController::class, 'voidCashOrder']);
    Route::post('/manager/pos/orders/{order}/cash-returns', [PosController::class, 'recordCashReturn']);
    Route::get('/orders/{order}/receipt', [ReceiptController::class, 'download']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::patch('/orders/{order}/status', [OrderLifecycleController::class, 'updateStatus']);
    Route::post('/orders/{order}/cancel', [OrderLifecycleController::class, 'cancelAsCustomer']);
    Route::post('/manager/orders/{order}/cancel', [OrderLifecycleController::class, 'cancelAsManager']);
    Route::put('/manager/settings/gcash-deadline', [OrderLifecycleController::class, 'configureGcashDeadline']);
    Route::post('/manager/orders/{order}/refunds', [RefundController::class, 'request']);
    Route::post('/manager/refunds/{refund}/approve', [RefundController::class, 'approve']);
    Route::post('/manager/refunds/{refund}/reject', [RefundController::class, 'reject']);
    Route::post('/manager/refunds/{refund}/processing', [RefundController::class, 'startProcessing']);
    Route::post('/manager/refunds/{refund}/complete', [RefundController::class, 'complete']);
    Route::post('/manager/refunds/{refund}/fail', [RefundController::class, 'fail']);
    Route::post('/orders/{order}/delivery-attempts', [DeliveryController::class, 'assignContractor']);
    Route::post('/delivery-attempts/{deliveryAttempt}/pickup', [DeliveryController::class, 'recordPickup']);
    Route::post('/delivery-attempts/{deliveryAttempt}/outcome', [DeliveryController::class, 'recordOutcome']);
    Route::post('/orders/{order}/delivery-verifications', [DeliveryController::class, 'verifyReceipt']);
    Route::post('/delivery-verifications/{deliveryVerification}/review', [DeliveryController::class, 'reviewProof']);
    Route::post('/orders/{order}/gcash-attempt', [PaymentController::class, 'submitGcash']);
    Route::post('/payment-attempts/{paymentAttempt}/approve', [PaymentController::class, 'approveGcash']);
    Route::post('/payment-attempts/{paymentAttempt}/reject', [PaymentController::class, 'rejectGcash']);
    Route::get('/payment-attempts/{paymentAttempt}/evidence', [PaymentController::class, 'downloadGcashEvidence']);
    Route::post('/orders/{order}/cod-confirm', [PaymentController::class, 'confirmCod']);
});
