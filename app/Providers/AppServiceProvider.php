<?php

namespace App\Providers;

use App\Listeners\PushDatabaseNotification;
use App\Models\Auction;
use App\Models\Booking;
use App\Models\Conversation;
use App\Models\Farm;
use App\Models\Listing;
use App\Policies\AuctionPolicy;
use App\Policies\BookingPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\FarmPolicy;
use App\Policies\ListingPolicy;
use App\Services\Payment\OfflinePaymentGateway;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\RoutingPaymentGateway;
use App\Services\Payment\StubPaymentGateway;
use App\Services\Payment\United\UnitedPaymentClient;
use App\Services\Payment\UnitedPaymentGateway;
use App\Services\Sima\SimaVerifier;
use App\Services\Sima\StubSimaVerifier;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\AtlSmsDriver;
use App\Services\Sms\LogSmsDriver;
use App\Services\Sms\SmsDriver;
use App\Services\Tapagro\TapagroClient;
use App\Services\Weather\NullWeatherProvider;
use App\Services\Weather\OpenWeatherProvider;
use App\Services\Weather\WeatherProvider;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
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
            $online = match (config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub'))) {
                'united' => new UnitedPaymentGateway($app->make(UnitedPaymentClient::class)),
                default => new StubPaymentGateway,
            };

            // Cash and bank transfers are bookkeeping, never the card rail.
            return new RoutingPaymentGateway($online, new OfflinePaymentGateway);
        });

        $this->app->singleton(TapagroClient::class, function () {
            return new TapagroClient(
                baseUrl: rtrim((string) config('marketplace.tapagro.base_url'), '/'),
                language: (string) config('marketplace.tapagro.language', 'AZE'),
                timeout: (int) config('marketplace.tapagro.timeout', 30),
                userAgent: (string) config('marketplace.tapagro.user_agent'),
                proxy: config('marketplace.tapagro.proxy'),
            );
        });

        // Identity check behind bidding. Only the stub exists today; the live
        // provider slots in here once the SIMA agreement is signed.
        $this->app->bind(SimaVerifier::class, function () {
            return match (config('sima.driver', 'stub')) {
                default => new StubSimaVerifier,
            };
        });

        // Where the forecast comes from. `null` when no key is configured, so an
        // unconfigured environment quietly has no weather card rather than
        // logging a failure on every page view.
        $this->app->bind(WeatherProvider::class, function () {
            $key = (string) config('weather.openweather.api_key');

            return match (true) {
                config('weather.driver') === 'openweather' && $key !== '' => new OpenWeatherProvider(
                    apiKey: $key,
                    baseUrl: rtrim((string) config('weather.openweather.base_url'), '/'),
                    timeout: (int) config('weather.openweather.timeout', 8),
                ),
                default => new NullWeatherProvider,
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
        // Every model below is bound by its numeric primary key. Without a
        // pattern, a client that builds a URL from an undefined id ("NaN",
        // "undefined") reaches Postgres and 500s on the bigint cast; with one
        // the route simply does not match and the caller gets a clean 404.
        // Left out on purpose: `event` (a sale resolves by slug or id), `id`
        // (notification UUIDs), `orderId` (a United Payment reference), `slug`.
        foreach (['auction', 'banner', 'booking', 'category', 'conversation',
            'listing', 'payment', 'thread', 'user'] as $numeric) {
            Route::pattern($numeric, '[0-9]+');
        }

        Gate::policy(Farm::class, FarmPolicy::class);
        Gate::policy(Listing::class, ListingPolicy::class);
        Gate::policy(Booking::class, BookingPolicy::class);
        Gate::policy(Conversation::class, ConversationPolicy::class);
        Gate::policy(Auction::class, AuctionPolicy::class);

        // Broadcast + push every database notification in real time.
        Event::listen(NotificationSent::class, PushDatabaseNotification::class);
    }
}
