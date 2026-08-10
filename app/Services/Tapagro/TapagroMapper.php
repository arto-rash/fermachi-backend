<?php

namespace App\Services\Tapagro;

use App\Enums\ApprovalStatus;
use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Enums\PriceUnit;
use App\Models\Category;
use Illuminate\Support\Str;

/**
 * Turns a tapagro.az product into a Fermachi listing row.
 *
 * Their taxonomy is two levels (base category → category, which the API calls
 * `subcategory`) plus a `productType`. We key off the category id, because it is
 * present on BOTH the list and the detail payload, and use productType only
 * where it resolves a genuine leaf of our own tree (a nitrogen fertiliser, a
 * wheat seed). Anything we cannot place is skipped and reported rather than
 * dumped into a catch-all: a wrong category is worse than a missing product.
 *
 * A listing's type is taken from the category we map onto, never guessed from
 * the product, so `type` and `category.type` can never disagree and break the
 * type filter. Nothing maps to `rental` - Tapagro sells machinery, it doesn't
 * hire it out.
 */
class TapagroMapper
{
    /**
     * Tapagro category id → Fermachi category slug.
     * Ids verified against /public/ecommerce/products/base-categories/{id}/categories.
     */
    public const CATEGORY_MAP = [
        // Gübrə və Pestisidlər
        1 => 'fertilizer',
        3 => 'plant-protection',
        // Toxum və Tinglər
        2 => 'seed',
        4 => 'seedlings',
        // Texnika və Avadanlıqlar (sold outright → goods, not rental)
        5 => 'equipment-for-sale',
        13 => 'machinery-for-sale',
        14 => 'trailers',
        15 => 'spare-parts',
        16 => 'irrigation-systems',
        23 => 'smart-farming',
        // Aqro xidmətlər
        6 => 'soil-testing',
        22 => 'agrotech-services',
        38 => 'water-analysis',
        39 => 'plant-analysis',
        41 => 'seed-analysis',
        67 => 'drone-survey',
        68 => 'satellite-monitoring',
        69 => 'geodesy',
        70 => 'proximal-sensing',
        71 => 'climate-data',
        76 => 'gps-services',
        78 => 'other-services',
        // Fermer məhsulları (the separate farmer-products feed)
        7 => 'produce-fruit',
        8 => 'produce-vegetable',
        9 => 'produce',
        19 => 'produce',
        35 => 'produce-vegetable',
        36 => 'produce',
        37 => 'produce',
        64 => 'livestock',
        65 => 'produce',
        72 => 'produce-grain',
        79 => 'machinery-for-sale',
        83 => 'feed',
        // Damazlıq heyvanlar
        54 => 'livestock-cattle',
        55 => 'livestock-sheep',
        73 => 'livestock',
    ];

    /**
     * "{categoryId}:{productTypeId}" → a finer Fermachi slug. Scoped by category
     * because Tapagro's productType ids are not unique across categories (7 is
     * "Buğda" under seeds and "Meyvələr" is category 7).
     */
    public const PRODUCT_TYPE_MAP = [
        '1:401' => 'fertilizer-ammonium-nitrate',
        '1:402' => 'fertilizer-urea',
        '1:403' => 'fertilizer-nitroammophoska',
        '1:404' => 'fertilizer-ammophos',
        '1:406' => 'fertilizer-potassium-sulfate',
        '1:407' => 'fertilizer-micro',
        '2:7' => 'seed-wheat',
        '2:2' => 'seed-barley',
        '2:18' => 'seed-corn',
        '2:30' => 'seed-alfalfa',
    ];

    /**
     * Their measurement unit → our PriceUnit. Only the unambiguous ones; the
     * rest keep the raw unit string on the listing (`unit`) and leave
     * `price_unit` null rather than inventing a case the enum lacks.
     */
    public const PRICE_UNIT_MAP = [
        'kq' => PriceUnit::PerKg,
        'ha' => PriceUnit::PerHectare,
        'saat' => PriceUnit::PerHour,
        'gün' => PriceUnit::PerDay,
    ];

    /** @var array<string, array{id: int, type: string}>|null */
    private ?array $categories = null;

    public function __construct(private readonly TapagroClient $client) {}

    /**
     * Map one product from the main catalogue.
     *
     * @param  array<string, mixed>  $p  a `content[]` item, optionally merged with its detail record
     * @return array<string, mixed>|null  listing attributes, or null when the category can't be placed
     */
    public function mapProduct(array $p): ?array
    {
        $categoryId = (int) data_get($p, 'subcategory.id');
        $typeId = (int) data_get($p, 'productType.id');

        $category = $this->resolveCategory($categoryId, $typeId);
        if (! $category) {
            return null;
        }

        $id = (string) $p['id'];
        $unit = $this->trim(data_get($p, 'measurementUnitName'));

        return [
            'source' => ListingSource::Tapagro->value,
            'external_id' => $id,
            'external_url' => "https://tapagro.az/mehsullar/mehsul-etraflisi/{$id}",
            'external_store_name' => $this->trim(data_get($p, 'storeName') ?? data_get($p, 'store.name')),
            'provider_id' => null,
            'category_id' => $category['id'],
            'type' => $category['type'],
            'title' => Str::limit($this->trim($p['name']) ?? "Tapagro #{$id}", 250, ''),
            'description' => $this->plainText(data_get($p, 'description')),
            // Tapagro only publishes live products, and they moderate their own
            // sellers; routing 17k referral rows through our review queue would
            // bury the queue without adding anything.
            'status' => ListingStatus::Available->value,
            'approval_status' => ApprovalStatus::Approved->value,
            'price' => $this->price($p),
            'price_unit' => ($unit ? (self::PRICE_UNIT_MAP[mb_strtolower($unit)] ?? null) : null)?->value,
            'currency' => 'AZN',
            'unit' => $unit,
            'photo_url' => $this->photoUrl($p),
            'photos' => $this->photos($p),
            'attributes' => $this->attributes($p),
            'synced_at' => now(),
        ];
    }

    /**
     * Map one item from the separate farmer-products feed. Smaller shape: a flat
     * `price`, `fullName` instead of a store, and its own detail URL.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>|null
     */
    public function mapFarmerProduct(array $p): ?array
    {
        $categoryId = (int) data_get($p, 'subcategory.id');
        $category = $this->resolveCategory($categoryId, (int) data_get($p, 'productType.id'));
        if (! $category) {
            return null;
        }

        $id = (string) $p['id'];
        $price = data_get($p, 'price');

        return [
            'source' => ListingSource::Tapagro->value,
            // Namespaced so a farmer product and a catalogue product with the
            // same numeric id can't collide on the unique (source, external_id).
            'external_id' => "farmer-{$id}",
            'external_url' => "https://tapagro.az/fermerler/fermer-etraflisi/fermer-mehsulu-etraflisi/{$id}",
            'external_store_name' => $this->trim(data_get($p, 'fullName')),
            'provider_id' => null,
            'category_id' => $category['id'],
            'type' => $category['type'],
            'title' => Str::limit($this->trim($p['name']) ?? "Tapagro #{$id}", 250, ''),
            'description' => null,
            'status' => ListingStatus::Available->value,
            'approval_status' => ApprovalStatus::Approved->value,
            'price' => is_numeric($price) && (float) $price > 0 ? (float) $price : null,
            'price_unit' => null,
            'currency' => 'AZN',
            'unit' => null,
            'photo_url' => $this->photoUrl($p),
            'photos' => $this->photos($p),
            'attributes' => [],
            'synced_at' => now(),
        ];
    }

    /**
     * @return array{id: int, type: string}|null
     */
    private function resolveCategory(int $categoryId, int $productTypeId): ?array
    {
        $slug = self::PRODUCT_TYPE_MAP["{$categoryId}:{$productTypeId}"]
            ?? self::CATEGORY_MAP[$categoryId]
            ?? null;

        if ($slug === null) {
            return null;
        }

        return $this->categories()[$slug] ?? null;
    }

    /** @return array<string, array{id: int, type: string}> */
    private function categories(): array
    {
        return $this->categories ??= Category::query()
            ->get(['id', 'slug', 'type'])
            ->keyBy('slug')
            ->map(fn (Category $c) => ['id' => $c->id, 'type' => $c->type->value])
            ->all();
    }

    /** @param array<string, mixed> $p */
    private function price(array $p): ?float
    {
        // Null when the seller wants to negotiate (bargainMethod: AGREEMENT).
        // Our clients already render a missing price as "price on request".
        $price = data_get($p, 'price.discountedPrice') ?? data_get($p, 'price.initialPrice');

        return is_numeric($price) && (float) $price > 0 ? (float) $price : null;
    }

    /**
     * The thumbnail route answers HTTP 500 - not 404 - for a product with no
     * image, and a fifth of their catalogue has none. Only emit a URL when the
     * payload names a file, so the clients fall back to their own placeholder.
     *
     * @param  array<string, mixed>  $p
     */
    private function photoUrl(array $p): ?string
    {
        $path = $this->trim(data_get($p, 'thumbnailPath'));

        if ($path === null || $this->trim(data_get($p, 'thumbnailName')) === null) {
            return null;
        }

        return $this->client->fileUrl($path);
    }

    /**
     * Thumbnail first, then any extra photos the detail record carries.
     *
     * @param  array<string, mixed>  $p
     * @return array<int, string>
     */
    private function photos(array $p): array
    {
        $photos = [];
        if ($thumb = $this->photoUrl($p)) {
            $photos[] = $thumb;
        }
        foreach (data_get($p, 'productPhotos') ?? [] as $photo) {
            if ($path = $this->trim(data_get($photo, 'path'))) {
                $photos[] = $this->client->fileUrl($path);
            }
        }

        return array_values(array_unique($photos));
    }

    /**
     * Their structured specs, keyed by the stable `attributeName`. Only present
     * on the detail record.
     *
     * Both clients render this bag straight onto the listing page as
     * "key: value" chips, so it holds product facts a buyer would want and
     * nothing else. Bookkeeping (their store id, SELLABLE/OFFERABLE, the
     * product-type name that just restates the category) is deliberately left
     * out: it would read as debug output on a customer-facing screen.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function attributes(array $p): array
    {
        $out = [];

        foreach (data_get($p, 'attributeValues') ?? [] as $attr) {
            $key = $this->trim(data_get($attr, 'attributeName'));
            $value = $this->trim(data_get($attr, 'value'));
            if ($key !== null && $value !== null) {
                $out[mb_strtolower($key)] = $value;
            }
        }

        // Machinery carries the country as a spec; everything else has it as a
        // top-level field. Only fill the gap, never overwrite the richer spec.
        $country = $this->trim(data_get($p, 'sourceCountryName'));
        if ($country !== null && ! isset($out['production_country'])) {
            $out['production_country'] = $country;
        }

        return $out;
    }

    /**
     * Their descriptions are HTML fragments (`<p>…</p>`). Our clients render
     * descriptions as plain text, so flatten here and never store remote markup.
     */
    private function plainText(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $text = html_entity_decode(strip_tags(preg_replace('/<\/(p|div|br|li)>/i', ' ', $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return $text === '' ? null : Str::limit($text, 4000, '');
    }

    private function trim(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
