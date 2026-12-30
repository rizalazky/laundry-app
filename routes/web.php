<?php

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\RegisterOwnerController;
use App\Http\Controllers\Auth\UnifiedTenantLoginController;
use App\Http\Controllers\CourierTaskProofController;
use App\Http\Controllers\CustomerOrderTrackingController;
use App\Http\Controllers\CustomerOrderTrackingQrisController;
use App\Http\Controllers\OrderItemPhotoController;
use App\Http\Controllers\OrderPackageLabelController;
use App\Http\Controllers\OrderReceiptController;
use App\Http\Controllers\StartCustomerOrderTrackingQrisController;
use App\Http\Controllers\TenantQrisCodeController;
use App\Http\Controllers\TransferPaymentProofController;
use App\Models\Plan;
use Illuminate\Support\Facades\Route;

Route::post('/track/{token}/qris', StartCustomerOrderTrackingQrisController::class)
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:5,1')
    ->name('customer.orders.track.qris.start');

Route::get('/track/{token}/qris', CustomerOrderTrackingQrisController::class)
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:30,1')
    ->name('customer.orders.track.qris');

Route::get('/track/{token}', CustomerOrderTrackingController::class)
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:30,1')
    ->name('customer.orders.track');

Route::get('/', function () {
    // Query yang sama dengan Billing::getViewData() agar harga di landing
    // selalu sama dengan harga di halaman billing.
    // rescue(): landing tidak boleh 500 hanya karena tabel plans belum
    // termigrasi (mis. ExampleTest tanpa RefreshDatabase) atau database
    // sedang tidak tersedia; tampilkan fallback kosong.
    $plans = rescue(
        fn () => Plan::query()
            ->where('is_active', true)
            ->with('features')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(),
        collect(),
        report: false,
    );

    return view('welcome', ['plans' => $plans]);
})->name('home');

Route::middleware(['throttle:5,1'])->group(function (): void {
    Route::get('/login', [UnifiedTenantLoginController::class, 'create'])
        ->name('login');

    Route::post('/login', [UnifiedTenantLoginController::class, 'store'])
        ->name('login.store');
});

Route::middleware(['guest', 'throttle:5,1'])->group(function (): void {
    Route::get('/register', [RegisterOwnerController::class, 'create'])
        ->name('register');

    Route::post('/register', [RegisterOwnerController::class, 'store'])
        ->name('register.store');
});

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [UnifiedTenantLoginController::class, 'logout'])
        ->name('logout');

    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])
        ->name('verification.notice');

    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/order-item-photos/{photo}', [OrderItemPhotoController::class, 'show'])
        ->name('orders.item-photos.show');

    Route::delete('/order-item-photos/{photo}', [OrderItemPhotoController::class, 'destroy'])
        ->name('orders.item-photos.destroy');

    Route::get('/courier-tasks/{task}/proof', [CourierTaskProofController::class, 'show'])
        ->name('courier-tasks.proof.show');
});

Route::get('/owner/transfer-payment-submissions/{submission}/proof', TransferPaymentProofController::class)
    ->middleware('auth')
    ->name('owner.transfer-payment-proofs.show');

Route::get('/receipts/{order}', OrderReceiptController::class)
    ->middleware('auth')
    ->name('orders.receipt');

Route::get('/gateway-payment-attempts/{attempt}/qris', TenantQrisCodeController::class)
    ->whereNumber('attempt')
    ->middleware('auth')
    ->name('payments.midtrans.qris');

Route::middleware('auth')->group(function (): void {
    Route::get('/order-item-photos/{photo}', [OrderItemPhotoController::class, 'show'])
        ->name('orders.item-photos.show');

    Route::delete('/order-item-photos/{photo}', [OrderItemPhotoController::class, 'destroy'])
        ->name('orders.item-photos.destroy');
});
Route::get('/receipts/{order}/packages/{package}/label', OrderPackageLabelController::class)
    ->whereNumber('package')
    ->middleware('auth')
    ->name('orders.packages.label');
