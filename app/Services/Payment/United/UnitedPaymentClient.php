<?php

namespace App\Services\Payment\United;

use App\Exceptions\PaymentGatewayException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for the United Payment (Azerbaijan) VPOS API.
 *
 * Auth is a JWT from POST /auth/, sent as `x-auth-token` on every call and cached
 * between requests. A 401 triggers exactly one re-auth + retry, so an expired
 * token self-heals without every caller worrying about it.
 */
class UnitedPaymentClient
{
    private const TOKEN_CACHE_KEY = 'united_payment.token';

    /** JWTs last ~1h; refresh a little early. */
    private const TOKEN_TTL = 3000;

    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $email,
        private readonly ?string $password,
        private readonly ?string $partnerId,
        private readonly int $timeout = 30,
    ) {}

    public function partnerId(): ?string
    {
        return $this->partnerId;
    }

    /** A bearer token, cached across requests. `$fresh` forces a re-login. */
    public function token(bool $fresh = false): string
    {
        if ($fresh) {
            Cache::forget(self::TOKEN_CACHE_KEY);
        }

        return Cache::remember(self::TOKEN_CACHE_KEY, self::TOKEN_TTL, function () {
            if (! $this->email || ! $this->password) {
                throw new PaymentGatewayException('United Payment credentials are not configured (PAYMENT_EMAIL / PAYMENT_PASSWORD).');
            }

            $res = Http::baseUrl($this->baseUrl)->timeout($this->timeout)->acceptJson()
                ->post('/auth/', ['email' => $this->email, 'password' => $this->password]);

            $token = $res->json('token');
            if (! $res->successful() || ! $token) {
                throw new PaymentGatewayException('United Payment auth failed: '.$res->status().' '.$res->body());
            }

            return (string) $token;
        });
    }

    // --- Transactions -----------------------------------------------------

    public function checkout(array $body): array
    {
        return $this->result($this->post('/transactions/checkout', $body), 'checkout');
    }

    public function statusByTrxId(int|string $transactionId): array
    {
        return $this->result(
            $this->post('/transactions/transaction-status-by-trx-id', ['transactionId' => $transactionId]),
            'transaction-status',
        );
    }

    public function refund(int|string $transactionId, float $amount): array
    {
        return $this->result(
            $this->post('/transactions/refund', ['transactionId' => $transactionId, 'amount' => (string) $amount]),
            'refund',
        );
    }

    // --- Apple / Google Pay (token payments, non-decrypted) ---------------

    public function tokenOrderCreate(array $body): array
    {
        return $this->result($this->post('/TokenPayments/Order/Create', $body), 'token-order-create');
    }

    public function applePayValidation(int|string $orderId, ?string $partnerId = null): array
    {
        return $this->result(
            $this->get("/TokenPayments/Order/{$orderId}/ApplePay/Validation", ['partnerId' => $partnerId ?? $this->partnerId]),
            'apple-pay-validation',
        );
    }

    public function applePayComplete(int|string $orderId, array $body): array
    {
        return $this->result($this->post("/TokenPayments/Order/{$orderId}/ApplePay/Complete", $body), 'apple-pay-complete');
    }

    public function googlePayComplete(int|string $orderId, array $body): array
    {
        return $this->result($this->post("/TokenPayments/Order/{$orderId}/GooglePay/Complete", $body), 'google-pay-complete');
    }

    // --- Plumbing ---------------------------------------------------------

    private function http(bool $fresh = false): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)->timeout($this->timeout)->acceptJson()
            ->withHeaders(['x-auth-token' => $this->token($fresh)]);
    }

    /** POST with one automatic re-auth + retry on 401. */
    private function post(string $path, array $body): Response
    {
        $res = $this->http()->post($path, $body);

        return $res->status() === 401 ? $this->http(fresh: true)->post($path, $body) : $res;
    }

    private function get(string $path, array $query = []): Response
    {
        $res = $this->http()->get($path, $query);

        return $res->status() === 401 ? $this->http(fresh: true)->get($path, $query) : $res;
    }

    private function result(Response $res, string $context): array
    {
        if (! $res->successful()) {
            throw new PaymentGatewayException("United Payment {$context} failed: ".$res->status().' '.$res->body());
        }

        $json = $res->json();

        // A few endpoints answer with a bare string (e.g. pay-by-link URL); wrap it.
        return is_array($json) ? $json : ['raw' => $json ?? $res->body()];
    }
}
