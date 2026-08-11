<?php

namespace App\Services\Tapagro;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Read-only client for tapagro.az's public catalogue API.
 *
 * Their Nuxt storefront is backed by a Spring Boot API whose `/public/ecommerce`
 * routes need no auth. Two things bite:
 *
 * - `Accept-Language` is REQUIRED and takes a three-letter code (AZE/ENG/RUS).
 *   Omit it, or send `az`, and every route answers 400 "Header [Accept-Language]
 *   missing" regardless of the path.
 * - Paging is Spring Data: `?page=0&size=100` in, `{content, totalPages,
 *   totalElements}` out. `size=100` is honoured.
 *
 * We identify ourselves in the User-Agent so their operators can see who is
 * calling and reach us. robots.txt allows the crawl; that's not a licence to be
 * rude about it, hence the small page count and the retry/backoff.
 */
class TapagroClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $language,
        private readonly int $timeout,
        private readonly string $userAgent,
        private readonly ?string $proxy = null,
    ) {}

    /**
     * Protected so tests can assert how the request is configured (notably the
     * proxy) without reaching the network.
     */
    protected function http(): PendingRequest
    {
        $request = Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->acceptJson()
            ->withHeaders([
                'Accept-Language' => $this->language,
                'User-Agent' => $this->userAgent,
            ])
            // 429/5xx are transient on their side; three tries with a widening
            // gap costs us nothing and avoids hammering them on a blip.
            ->retry(3, 1000, throw: false);

        // Tapagro doesn't answer every network. Routing through a host they do
        // accept is the difference between a working nightly sync and a daily
        // connection timeout.
        if ($this->proxy !== null) {
            $request->withOptions(['proxy' => $this->proxy]);
        }

        return $request;
    }

    /**
     * One cheap request, for `tapagro:sync --check`. Returns what happened
     * rather than throwing, so the command can report it plainly.
     *
     * @return array{ok: bool, detail: string}
     */
    public function check(): array
    {
        try {
            $res = $this->http()->get('/public/ecommerce/products', ['page' => 0, 'size' => 1]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }

        if (! $res->successful()) {
            return ['ok' => false, 'detail' => "HTTP {$res->status()}: ".mb_substr((string) $res->body(), 0, 200)];
        }

        $total = (int) ($res->json()['totalElements'] ?? 0);

        return ['ok' => true, 'detail' => "reachable, {$total} products upstream"];
    }

    /**
     * One page of the main product catalogue.
     *
     * @return array{content: array<int, array<string, mixed>>, totalPages: int, totalElements: int}
     */
    public function products(int $page, int $size): array
    {
        $res = $this->http()->get('/public/ecommerce/products', [
            'page' => $page,
            'size' => $size,
        ])->throw();

        return $this->page($res->json());
    }

    /**
     * One page of the separate "farmer products" feed (produce sold by farmers
     * directly). Different, smaller shape than the main catalogue.
     *
     * @return array{content: array<int, array<string, mixed>>, totalPages: int, totalElements: int}
     */
    public function farmerProducts(int $page, int $size): array
    {
        $res = $this->http()->get('/public/ecommerce/farmer-products', [
            'page' => $page,
            'size' => $size,
        ])->throw();

        return $this->page($res->json());
    }

    /**
     * Full record for one product: description, measurement unit, specs, extra
     * photos and the seller's details. Null when the product has gone away.
     *
     * @return array<string, mixed>|null
     */
    public function product(string|int $id): ?array
    {
        $res = $this->http()->get("/public/ecommerce/products/{$id}");

        if ($res->status() === 404) {
            return null;
        }

        return $res->throw()->json();
    }

    /**
     * One page of sellers. The list carries no contact details; those come from
     * `store()` per seller, which is still only ~467 requests against 17.7k
     * products.
     *
     * @return array{content: array<int, array<string, mixed>>, totalPages: int, totalElements: int}
     */
    public function stores(int $page, int $size): array
    {
        $res = $this->http()->get('/public/ecommerce/stores', [
            'page' => $page,
            'size' => $size,
        ])->throw();

        return $this->page($res->json());
    }

    /**
     * One seller with contact details: phone, email, website, addresses and the
     * cities they deliver to. Null when the seller has gone.
     *
     * @return array<string, mixed>|null
     */
    public function store(string|int $id): ?array
    {
        $res = $this->http()->get("/public/ecommerce/stores/{$id}");

        if ($res->status() === 404) {
            return null;
        }

        return $res->throw()->json();
    }

    /**
     * Contact details for a farmer product, which sits outside the store model
     * and answers with its own shape (`emailAddress`, not `email`).
     *
     * @return array<string, mixed>|null
     */
    public function farmerProductContact(string|int $id): ?array
    {
        $res = $this->http()->get("/public/ecommerce/farmer-products/{$id}/contact-details");

        if ($res->status() === 404) {
            return null;
        }

        return $res->throw()->json();
    }

    /**
     * Their six top-level categories.
     *
     * @return array<int, array<string, mixed>>
     */
    public function baseCategories(): array
    {
        return $this->http()->get('/public/ecommerce/products/base-categories')->throw()->json() ?? [];
    }

    /**
     * Absolute URL for a file path the API hands back (e.g. a thumbnail).
     * Callers must skip products with no image: the thumbnail route answers
     * HTTP 500, not 404, when the product has none.
     */
    public function fileUrl(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }

    /**
     * @param  mixed  $body
     * @return array{content: array<int, array<string, mixed>>, totalPages: int, totalElements: int}
     */
    private function page(mixed $body): array
    {
        return [
            'content' => is_array($body['content'] ?? null) ? $body['content'] : [],
            'totalPages' => (int) ($body['totalPages'] ?? 0),
            'totalElements' => (int) ($body['totalElements'] ?? 0),
        ];
    }
}
