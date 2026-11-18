<?php

namespace Tests\Feature;

use App\Services\Payment\PaymentGateway;
use App\Services\Payment\UnitedPaymentGateway;
use Tests\TestCase;

/**
 * The card provider must come from a config key, not env(): production caches
 * its config, env() then returns null, and Pro was "paid" through the stub.
 */
class PaymentProviderConfigTest extends TestCase
{
    public function test_the_provider_is_a_config_key(): void
    {
        $config = require config_path('app.php');
        $this->assertArrayHasKey('payment_provider', $config);
    }

    public function test_united_is_used_when_configured(): void
    {
        config(['app.payment_provider' => 'united']);
        $gateway = app(PaymentGateway::class);

        $online = (fn () => $this->online)->call($gateway);
        $this->assertInstanceOf(UnitedPaymentGateway::class, $online);
    }

    public function test_the_stub_never_charges_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->expectException(\RuntimeException::class);

        (new \App\Services\Payment\StubPaymentGateway)->charge(new \App\Models\Payment(['amount' => 2.5]));
    }
}
