<?php

namespace App\Services\TapAz;

use App\Enums\ApprovalStatus;
use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Models\Category;
use Illuminate\Support\Str;

/**
 * Map one tap.az classified onto a Fermachi listing.
 *
 * tap.az categories are broad, so the title decides the leaf. "Bağ və bostan"
 * alone holds fertiliser, seed, irrigation and 170 brush cutters; filing all of
 * it under one slug would make every branch useless. Category is the fallback,
 * not the rule.
 *
 * Unlike Tapagro there is no API here: rows come from a reviewed CSV, so this
 * maps a flat record rather than a nested payload.
 */
class TapAzMapper
{
    /** @var array<string, array{id: int, type: string}>|null */
    private ?array $categories = null;

    /** tap.az category path → the Fermachi slug to fall back on. */
    private const CATEGORY_MAP = [
        'neqliyyat/aqrotexnika' => 'machinery-for-sale',
        'neqliyyat/yuk-masinlari-ve-qosqular' => 'trailers',
        'xidmetler/biznes-avadanligi' => 'equipment-for-sale',
        'xidmetler/avadanliqin-icaresi' => 'equipment-for-sale',
        'heyvanlar/heyvanlar-ucun-mehsullar' => 'feed',
        'ev-ve-bag-ucun/bitkiler' => 'seedlings',
        'ev-ve-bag-ucun/bag-bostan' => 'equipment-for-sale',
        'ev-ve-bag-ucun/erzaq' => 'seed',
    ];

    /**
     * Title patterns → slug, in priority order. First match wins, so the more
     * specific noun must come first: "Yonca toxumu" is seed, not fodder.
     */
    private const TITLE_MAP = [
        'seed' => 'toxum|toxmu|tumu',
        'seedlings' => 'ting\b|tingi|tinglər|şitil|calaq|fidan',
        'plant-protection' => 'dərman|pestisid|herbisid|fungisid|insektisid|zəhər|bordo',
        'fertilizer' => 'gübrə|peyin|torf|humus|kompost|biohumus',
        'irrigation-systems' => 'suvarma|nasos|pompa|damcı|damlama|şlanq|su çən|yağmurlama|sprinkler|hidrant|boru',
        'machinery-for-sale' => 'otbiçən|ot biçən|biçən|trimmer|kultivator|motoblok|kotan|frez|'
            .'dırmıq|kərki|qayçı|mühərrik|traktor|kombayn|mala\b|pres|səpən|çiləyici|şumlayan',
        'feed' => 'arpa|buğda|taxıl|yonca|darı|saman|küləş|yem',
    ];

    /**
     * Map a CSV record onto a listing row.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>|null  null when nothing sensible fits
     */
    public function map(array $r, ?string $storeId): ?array
    {
        $title = $this->trim($r['title'] ?? null);
        $url = $this->trim($r['url'] ?? null);

        if ($title === null || $url === null) {
            return null;
        }

        $category = $this->resolve($title, (string) ($r['category'] ?? ''));
        if ($category === null) {
            return null;
        }

        $price = $r['price'] ?? null;
        $photo = $this->trim($r['photo'] ?? null);
        if ($photo !== null && ! str_starts_with($photo, 'https://')) {
            $photo = null;
        }

        return [
            'source' => ListingSource::TapAz->value,
            // The ad id: stable, and the last path segment of the URL.
            'external_id' => (string) Str::afterLast(rtrim($url, '/'), '/'),
            // Deliberately null. These listings do not link back out; the seller
            // is reached through the contact reveal instead.
            'external_url' => null,
            'external_store_name' => null,
            'external_store_id' => $storeId,
            'provider_id' => null,
            'category_id' => $category['id'],
            'type' => $category['type'],
            'title' => Str::limit($title, 250, ''),
            'description' => null,
            'status' => ListingStatus::Available->value,
            'approval_status' => ApprovalStatus::Approved->value,
            'price' => is_numeric($price) && (float) $price > 0 ? (float) $price : null,
            'price_unit' => null,
            'currency' => 'AZN',
            'unit' => null,
            // Hotlinked, not mirrored: no storage cost, the image stays current
            // with the ad, and nothing of theirs is re-hosted here. Ads whose
            // photo we never captured fall back to the tinted placeholder the
            // clients already draw.
            'photo_url' => self::variant($photo, 'medium'),
            'photos' => $photo === null ? [] : [self::variant($photo, 'medium')],
            'attributes' => array_filter(['region' => $this->trim($r['region'] ?? null)]),
            'synced_at' => now(),
        ];
    }

    /**
     * Their CDN serves the same photo at four sizes, and they are not
     * equivalent: `large` and `full` are stamped with a tap.az watermark in the
     * corner, while `thumbnail` and `medium` are not. So `medium` it is, at
     * ~220px. It is softer than we would like on a dense screen, but it is the
     * biggest copy they publish clean, and a rival's logo on our own cards
     * costs more than the sharpness does.
     *
     * Nothing is stripped or edited here: this only picks between the sizes
     * they already serve.
     */
    private static function variant(?string $url, string $size): ?string
    {
        return $url === null ? null : str_replace('/thumbnail/', "/{$size}/", $url);
    }

    /** @return array{id: int, type: string}|null */
    private function resolve(string $title, string $category): ?array
    {
        foreach (self::TITLE_MAP as $slug => $pattern) {
            if (preg_match("/{$pattern}/iu", $title)) {
                return $this->categories()[$slug] ?? null;
            }
        }

        $fallback = self::CATEGORY_MAP[$category] ?? null;

        return $fallback ? ($this->categories()[$fallback] ?? null) : null;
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

    private function trim(mixed $v): ?string
    {
        $v = is_string($v) ? trim($v) : null;

        return ($v === null || $v === '') ? null : $v;
    }
}
