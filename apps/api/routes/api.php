<?php

use App\Http\Controllers\Api\V1\AccountEntitlementController;
use App\Http\Controllers\Api\V1\AppleWalletController;
use App\Http\Controllers\Api\V1\BillingCheckoutController;
use App\Http\Controllers\Api\V1\BillingFixtureWebhookController;
use App\Http\Controllers\Api\V1\BillingOverviewController;
use App\Http\Controllers\Api\V1\BillingPlansController;
use App\Http\Controllers\Api\V1\BillingPortalController;
use App\Http\Controllers\Api\V1\CardAnalyticsController;
use App\Http\Controllers\Api\V1\CardArchiveController;
use App\Http\Controllers\Api\V1\CardAssetController;
use App\Http\Controllers\Api\V1\CardController;
use App\Http\Controllers\Api\V1\CardLinkController;
use App\Http\Controllers\Api\V1\PublicCardAssetController;
use App\Http\Controllers\Api\V1\PublicCardController;
use App\Http\Controllers\Api\V1\PublicCardEventController;
use App\Http\Controllers\Api\V1\RetentionSelectionController;
use App\Http\Controllers\Api\V1\StripeTestWebhookController;
use App\Http\Controllers\Api\V1\WalletQrController;
use App\Http\Middleware\EnsureCurrentSession;
use App\Http\Middleware\ThrottleCardEvents;
use App\Http\Middleware\ValidateAnalyticsRequest;
use App\Services\Billing\StripeTestWebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Route::get('/user', function (Request $request) {
//     return $request->user();
// })->middleware('auth:sanctum');

Route::get('/v1/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'nought-one-api',
    ]);
});

Route::prefix('v1')->group(function () {
    Route::get('/me/entitlements', AccountEntitlementController::class)
        ->middleware(['auth:sanctum', EnsureCurrentSession::class]);
    Route::get('/me/billing', BillingOverviewController::class)
        ->middleware(['auth:sanctum', EnsureCurrentSession::class]);

    Route::middleware(['auth:sanctum', EnsureCurrentSession::class])->get('/me', function (Request $request) {
        return response()->json([
            'user' => $request->user()->only(
                'id',
                'name',
                'email',
                'email_verified_at'
            ),
        ]);
    });
});

Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::get('/billing/plans', BillingPlansController::class)
        ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
        ->name('billing.plans');

    if (app()->environment('local', 'testing') && config('billing.checkout_enabled') === true) {
        Route::post('/billing/checkout', BillingCheckoutController::class)
            ->middleware(['auth:sanctum', EnsureCurrentSession::class, 'throttle:10,1'])
            ->name('billing.checkout');
    }

    if (app()->environment('local', 'testing') && config('billing.portal_enabled') === true) {
        Route::post('/billing/portal', BillingPortalController::class)
            ->middleware(['auth:sanctum', EnsureCurrentSession::class, 'throttle:10,1'])
            ->name('billing.portal');
    }

    if (StripeTestWebhookVerifier::enabled()) {
        Route::post('/billing/stripe/webhook', StripeTestWebhookController::class)
            ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
            ->middleware('throttle:120,1')
            ->name('billing.stripe.webhook');
    }

    if (app()->environment('testing')) {
        Route::post('/billing/stripe/fixtures', BillingFixtureWebhookController::class)
            ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
            ->middleware('throttle:120,1')
            ->name('billing.stripe.fixtures');
    }

    Route::get('/public/wallet/qr/{slug?}', WalletQrController::class)
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
        ->name('public.wallet.qr');

    Route::post('/public/cards/{slug}/events', PublicCardEventController::class)
        ->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)
        ->middleware([ValidateAnalyticsRequest::class, ThrottleCardEvents::class])
        ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
        ->name('public.cards.events.store');

    Route::get('/public/cards/{slug}/assets/{asset}', PublicCardAssetController::class)->whereUuid('asset')->name('public.cards.assets.content');
    Route::get('/public/cards/{slug}', PublicCardController::class)->name('public.cards.show');

    Route::middleware(['auth:sanctum', EnsureCurrentSession::class])->group(function () {
        Route::get('/wallet/providers', [AppleWalletController::class, 'providers'])->name('wallet.providers');
        Route::get('/wallet/apple/form-token', [AppleWalletController::class, 'formToken'])->name('wallet.apple.form-token');
        Route::post('/cards/{card}/wallet/apple', [AppleWalletController::class, 'issue'])
            ->whereUuid('card')->middleware('throttle:apple-wallet')->name('cards.wallet.apple');

        Route::prefix('cards/{card}/assets')->whereUuid('card')->scopeBindings()->name('cards.assets.')->group(function () {
            Route::get('/', [CardAssetController::class, 'index'])->name('index');
            Route::post('/', [CardAssetController::class, 'store'])->name('store');
            Route::get('/{asset}/content', [CardAssetController::class, 'content'])->whereUuid('asset')->name('content');
            Route::delete('/{asset}', [CardAssetController::class, 'destroy'])->whereUuid('asset')->name('destroy');
        });

        Route::prefix('cards/{card}/links')->whereUuid('card')->scopeBindings()->name('cards.links.')->group(function () {
            Route::get('/', [CardLinkController::class, 'index'])->name('index');
            Route::post('/', [CardLinkController::class, 'store'])->name('store');
            Route::put('/order', [CardLinkController::class, 'reorder'])->name('order');
            Route::patch('/{link}', [CardLinkController::class, 'update'])->whereUuid('link')->name('update');
            Route::delete('/{link}', [CardLinkController::class, 'destroy'])->whereUuid('link')->name('destroy');
        });

        Route::get('/cards', [CardController::class, 'index'])->name('cards.index');
        Route::post('/cards', [CardController::class, 'store'])->name('cards.store');
        Route::post('/cards/swap', [CardArchiveController::class, 'swap'])->name('cards.swap');
        Route::get('/me/retention-selections', [RetentionSelectionController::class, 'show'])->name('retention-selections.show');
        Route::put('/me/retention-selections', [RetentionSelectionController::class, 'update'])->name('retention-selections.update');
        Route::put('/cards/{card}/archive', [CardArchiveController::class, 'store'])
            ->whereUuid('card')->missing(fn () => CardArchiveController::notFound())->name('cards.archive.store');
        Route::delete('/cards/{card}/archive', [CardArchiveController::class, 'destroy'])
            ->whereUuid('card')->missing(fn () => CardArchiveController::notFound())->name('cards.archive.destroy');
        Route::get('/cards/{card}/analytics', CardAnalyticsController::class)->whereUuid('card')->name('cards.analytics');
        Route::get('/cards/{card}', [CardController::class, 'show'])->whereUuid('card')->name('cards.show');
        Route::patch('/cards/{card}', [CardController::class, 'update'])->whereUuid('card')->name('cards.update');
        Route::delete('/cards/{card}', [CardController::class, 'destroy'])->whereUuid('card')->name('cards.destroy');
    });
});
