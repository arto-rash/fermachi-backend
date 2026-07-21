<?php

namespace App\Providers;

use App\Listeners\PushDatabaseNotification;
use App\Models\Booking;
use App\Models\Conversation;
use App\Models\Farm;
use App\Models\Listing;
use App\Policies\BookingPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\FarmPolicy;
use App\Policies\ListingPolicy;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\StubPaymentGateway;
use App\Services\Payment\United\UnitedPaymentClient;
use App\Services\Payment\UnitedPaymentGateway;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\AtlSmsDriver;
use App\Services\Sms\LogSmsDriver;
use App\Services\Sms\SmsDriver;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(UnitedPaymentClient::class, function () {
            return new UnitedPaymentClient(
                baseUrl: rtrim((string) config('united_payment.base_url'), '/'),
                email: config('united_payment.email'),
                password: config('united_payment.password'),
                partnerId: config('united_payment.partner_id'),
                timeout: (int) config('united_payment.timeout', 30),
            );
        });

        $this->app->bind(PaymentGateway::class, function ($app) {
            return match (config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub'))) {
                'united' => new UnitedPaymentGateway($app->make(UnitedPaymentClient::class)),
                default => new StubPaymentGateway,
            };
        });

        // Singletons: ArraySmsDriver is only useful to tests if they inspect the
        // same instance the app sent through.
        $this->app->singleton(SmsDriver::class, function () {
            return match (config('sms.driver', 'log')) {
                'atl' => new AtlSmsDriver(
                    endpoint: config('sms.atl.endpoint'),
                    login: config('sms.atl.login'),
                    password: config('sms.atl.password'),
                    sender: config('sms.atl.sender'),
                    timeout: (int) config('sms.atl.timeout', 8),
                ),
                'array' => new ArraySmsDriver,
                default => new LogSmsDriver,
            };
        });
    }

    public function boot(): void
    {
        Gate::policy(Farm::class, FarmPolicy::class);
        Gate::policy(Listing::class, ListingPolicy::class);
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(Conversation::class, ConversationPolicy::class);

        // Broadcast + Expo-push every database notification in real time.
        Event::listen(NotificationSent::class, PushDatabaseNotification::class);
    }
}
