<?php

namespace Tests\Feature\Sms;

use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\Exceptions\NonAzerbaijaniRecipientException;
use App\Services\Sms\SmsDriver;
use App\Services\Sms\SmsGateway;
use App\Support\AzPhone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Fermachi must never send an SMS to a non-Azerbaijani number.
 *
 * This is the test that makes that a fact rather than a convention. It asserts
 * on the driver, not the exception: the point is not merely that a foreign
 * number errors, it is that nothing was handed to a transport, so no message
 * could have been billed or delivered.
 */
class AzRecipientGuardTest extends TestCase
{
    private ArraySmsDriver $driver;

    private SmsGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = new ArraySmsDriver;
        $this->app->instance(SmsDriver::class, $this->driver);
        $this->gateway = $this->app->make(SmsGateway::class);
    }

    /** @return array<string, array{string|null}> */
    public static function foreignNumbers(): array
    {
        return [
            'Turkey' => ['+905321234567'],
            'Russia' => ['+79161234567'],
            'Georgia' => ['+995322123456'],
            'UK' => ['+447700900123'],
            'US' => ['+12125551234'],
            'Iran' => ['+989121234567'],
        ];
    }

    #[DataProvider('foreignNumbers')]
    public function test_it_refuses_foreign_numbers_without_touching_the_driver(string $phone): void
    {
        $this->expectException(NonAzerbaijaniRecipientException::class);

        try {
            $this->gateway->send($phone, 'Fermachi tesdiq kodu: 123456');
        } finally {
            $this->assertSame(0, $this->driver->count(), "An SMS was handed to the driver for {$phone}.");
        }
    }

    /** @return array<string, array{string|null}> */
    public static function unsendableNumbers(): array
    {
        return [
            // A Baku landline. Right country, cannot receive an SMS, still costs.
            'AZ landline' => ['+994122123456'],
            'AZ unassigned prefix' => ['+994301234567'],
            'too short' => ['+99450123456'],
            'too long' => ['+9945012345678'],
            'letters' => ['not a phone'],
            'empty' => [''],
            'null' => [null],
            // The plus is not what makes it Azerbaijani.
            'foreign without plus' => ['905321234567'],
        ];
    }

    #[DataProvider('unsendableNumbers')]
    public function test_it_refuses_anything_that_is_not_an_az_mobile(?string $phone): void
    {
        $this->expectException(NonAzerbaijaniRecipientException::class);

        try {
            $this->gateway->send($phone, 'Fermachi tesdiq kodu: 123456');
        } finally {
            $this->assertSame(0, $this->driver->count());
        }
    }

    /** Every prefix a real Azerbaijani mobile can start with must get through. */
    public function test_it_accepts_every_azerbaijani_mobile_prefix(): void
    {
        foreach (config('sms.allowed_mobile_prefixes') as $prefix) {
            $this->gateway->send("+994{$prefix}1234567", 'Fermachi tesdiq kodu: 123456');
        }

        $this->assertCount(count(config('sms.allowed_mobile_prefixes')), $this->driver->sent);
    }

    /**
     * However the number was typed or stored, the driver sees one canonical
     * form. A gap here would mean the same member gets two different rows.
     */
    public function test_it_normalizes_every_local_shape_to_the_same_e164(): void
    {
        foreach (['+994501234567', '994501234567', '0501234567', '501234567', '+994 50 123 45 67', '(050) 123-45-67'] as $shape) {
            $this->gateway->send($shape, 'Fermachi tesdiq kodu: 123456');
        }

        $recipients = array_unique(array_column($this->driver->sent, 'to'));

        $this->assertSame(['+994501234567'], array_values($recipients));
    }

    public function test_msisdn_for_atl_drops_the_plus(): void
    {
        $this->assertSame('994501234567', AzPhone::toMsisdn('+994501234567'));
    }
}
