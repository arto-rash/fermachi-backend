<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\Conversation;
use App\Models\Farm;
use App\Models\Tractor;
use App\Policies\BookingPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\FarmPolicy;
use App\Policies\TractorPolicy;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\StubPaymentGateway;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PaymentGateway::class, function () {
            return match (config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub'))) {
                default => new StubPaymentGateway,
            };
        });
    }

    public function boot(): void
    {
        Gate::policy(Farm::class, FarmPolicy::class);
        Gate::policy(Tractor::class, TractorPolicy::class);
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(Conversation::class, ConversationPolicy::class);
    }
}
