<?php

namespace Tests\Feature\Sms;

use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\AtlSmsDriver;
use App\Services\Sms\Exceptions\NonGsmTextException;
use App\Services\Sms\SmsDriver;
use App\Services\Sms\SmsGateway;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * SMS text stays inside GSM-7, which is a cost rule.
 *
 * One character outside the alphabet – any of ə ö ğ ç ş ü ı – forces the whole
 * message to UCS-2, cutting a paid segment from 160 characters to 70. These
 * tests are what stop that from being reintroduced by a well-meaning
 * translation later.
 */
class GsmTextTest extends TestCase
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

    public function test_it_transliterates_azerbaijani_letters_out_of_the_message(): void
    {
        $this->gateway->send('+994501234567', 'Şəkidə çıxış: təsdiq kodunuz ığ ÜÖĞ');

        $sent = $this->driver->last()['text'];

        $this->assertSame('Sekide cixis: tesdiq kodunuz ig UOG', $sent);

        foreach (['ə', 'ö', 'ğ', 'ç', 'ş', 'ü', 'ı', 'Ə', 'Ö', 'Ğ', 'Ç', 'Ş', 'Ü', 'İ'] as $char) {
            $this->assertStringNotContainsString($char, $sent);
        }
    }

    public function test_the_otp_message_is_already_ascii_and_fits_one_segment(): void
    {
        $this->gateway->send('+994501234567', 'Fermachi tesdiq kodu: 123456');

        $text = $this->driver->last()['text'];

        $this->assertSame('Fermachi tesdiq kodu: 123456', $text);
        // 160 is one paid GSM-7 segment. Well inside it, with room for the copy
        // to grow a little without silently becoming two units.
        $this->assertLessThanOrEqual(160, strlen($text));
    }

    public function test_it_refuses_text_it_cannot_reduce_to_ascii(): void
    {
        $this->expectException(NonGsmTextException::class);

        try {
            // Cyrillic has no ASCII equivalent, so sending this would quietly
            // double the price of the message.
            $this->gateway->send('+994501234567', 'Код подтверждения: 123456');
        } finally {
            $this->assertSame(0, $this->driver->count());
        }
    }

    public function test_the_atl_payload_always_declares_unicode_false(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'Sms sent successfully.', 'transId' => '159686209']),
        ]);

        $driver = new AtlSmsDriver(
            endpoint: 'https://click.atlsms.az/index.php',
            login: 'fermachiaz',
            password: 'secret',
            sender: 'Fermachi',
            timeout: 8,
        );

        $transId = $driver->send('+994501234567', 'Fermachi tesdiq kodu: 123456');

        $this->assertSame('159686209', $transId);

        Http::assertSent(function ($request) {
            $this->assertFalse($request['unicode'], 'unicode must never be true: it halves the characters per paid segment.');
            $this->assertSame('994501234567', $request['msisdn'], 'ATL wants the msisdn without a plus.');
            $this->assertSame('Fermachi', $request['sender']);
            $this->assertSame('NOW', $request['scheduled']);
            // The wire carries md5 of the password, never the password itself.
            $this->assertSame(md5('secret'), $request['key']);
            $this->assertSame('fermachiaz', $request['login']);

            return true;
        });
    }
}
