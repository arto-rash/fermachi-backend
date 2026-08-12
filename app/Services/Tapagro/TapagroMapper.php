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
        65 => 'produce',
        72 => 'produce-grain',
        79 => 'machinery-for-sale',
        83 => 'feed',
        // Live animals (64 Heyvanlar, 54/55/73 Damazlıq heyvanlar) are deliberately
        // absent: Fermachi does not carry livestock, so those rows must never map.
        // Animal *products* and feed are fine and stay above.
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

    /**
     * Countries that appear in their product names, so the parser can tell
     * "TÜRKİYƏ" (drop it from the title, keep it as a spec) from "BASF" or
     * "KORUMA KLOR ALKALI" (a brand, which belongs in the title's tail).
     * Taken from the values that actually occur in the catalogue.
     */
    private const COUNTRIES = [
        'TÜRKİYƏ', 'AZƏRBAYCAN', 'RUSİYA FEDERASİYASI', 'ALMANİYA', 'İSPANİYA', 'İSRAİL',
        'HOLLANDİYA', 'ÇİN XALQ RESP.', 'ÇİN', 'IORDANIYA', 'İORDANİYA', 'İSVEÇRƏ', 'İTALİYA',
        'BELÇİKA', 'POLŞA', 'HİNDİSTAN', 'FRANSA', 'FİNLANDİYA', 'GÜRCÜSTAN', 'ABŞ', 'UKRAYNA',
        'İNGİLTƏRƏ', 'BÖYÜK BRİTANİYA', 'YUNANISTAN', 'MACARISTAN', 'AVSTRİYA', 'DANİMARKA',
        'ÇEXİYA', 'SERBİYA', 'ÖZBƏKİSTAN', 'İRAN', 'MISIR', 'BREZİLİYA', 'ARGENTİNA', 'KANADA',
        'YAPONİYA', 'CƏNUBİ KOREYA', 'KOREYA', 'İSVEÇ', 'NORVEÇ', 'RUMINİYA', 'BOLQARISTAN',
        'SLOVAKİYA', 'SLOVENİYA', 'LİTVA', 'LATVİYA', 'ESTONİYA', 'BELARUS', 'QAZAXISTAN',
        'TÜRKMƏNİSTAN', 'PAKİSTAN', 'VYETNAM', 'TAYLAND', 'İNDONEZİYA', 'MALAYZİYA',
        'AVSTRALİYA', 'YENİ ZELANDİYA', 'MEKSİKA', 'ÇİLİ', 'PERU', 'KOLUMBİYA',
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
        $name = $this->parseName((string) ($p['name'] ?? ''));

        // The parsed title, not the raw name: the maker tail is full of numbers
        // that would read as an N-P-K grade.
        $category = $this->resolveCategory($categoryId, $typeId, $name['title']);
        if (! $category) {
            return null;
        }

        $id = (string) $p['id'];
        // The detail record's own unit wins when the name carries none.
        $unit = $name['unit'] ?? $this->trim(data_get($p, 'measurementUnitName'));
        $amount = $name['amount'] ?? (is_numeric(data_get($p, 'measurementValue')) ? (float) data_get($p, 'measurementValue') : null);

        return [
            'source' => ListingSource::Tapagro->value,
            'external_id' => $id,
            'external_url' => "https://tapagro.az/mehsullar/mehsul-etraflisi/{$id}",
            'external_store_name' => $this->trim(data_get($p, 'storeName') ?? data_get($p, 'store.name')),
            // Links the listing to the seller whose contact details the reveal
            // endpoint serves.
            'external_store_id' => $this->trim(data_get($p, 'storeId') ?? data_get($p, 'store.id')),
            'provider_id' => null,
            'category_id' => $category['id'],
            'type' => $category['type'],
            'title' => Str::limit($name['title'] !== '' ? $name['title'] : "Tapagro #{$id}", 250, ''),
            'description' => $this->plainText(data_get($p, 'description')),
            // Tapagro only publishes live products, and they moderate their own
            // sellers; routing 17k referral rows through our review queue would
            // bury the queue without adding anything.
            'status' => ListingStatus::Available->value,
            'approval_status' => ApprovalStatus::Approved->value,
            'price' => $this->price($p),
            // Left null on purpose: `unit` already carries what the price buys
            // ("0.25 litr"), and a PriceUnit would render a second, coarser
            // "per kg" beside it.
            'price_unit' => null,
            'currency' => 'AZN',
            'unit' => $this->priceUnitLabel($unit, $amount),
            'photo_url' => $this->photoUrl($p),
            'photos' => $this->photos($p),
            'attributes' => $this->attributes($p, $name),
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
     * Compound names that name their own nutrient, checked before the numeric
     * grade because "Potassium Nitrate 13-0-46" is a potassium fertiliser that
     * happens to carry nitrogen, not a complex.
     */
    private const FERTILIZER_NAMES = [
        'nitroammofoska' => 'fertilizer-nitroammophoska',
        'nitroammophoska' => 'fertilizer-nitroammophoska',
        'kalium nitrat' => 'fertilizer-potassium-nitrate',
        'potasyum nitrat' => 'fertilizer-potassium-nitrate',
        'potassium nitrate' => 'fertilizer-potassium-nitrate',
        'kalium sulfat' => 'fertilizer-potassium-sulfate',
        'potasyum sulfat' => 'fertilizer-potassium-sulfate',
        'potassium sulphate' => 'fertilizer-potassium-sulfate',
        'potassium sulfate' => 'fertilizer-potassium-sulfate',
        'kalium xlorid' => 'fertilizer-potassium-chloride',
        'potassium chloride' => 'fertilizer-potassium-chloride',
        'karbamid' => 'fertilizer-urea',
        'urea' => 'fertilizer-urea',
        'ammonium nitrat' => 'fertilizer-ammonium-nitrate',
        'ammonium nitrate' => 'fertilizer-ammonium-nitrate',
        'ammonium sulfat' => 'fertilizer-ammonium-sulfate',
        'ammonium sulphate' => 'fertilizer-ammonium-sulfate',
        'superfosfat' => 'fertilizer-superphosphate',
        'superphosphate' => 'fertilizer-superphosphate',
        'ammofos' => 'fertilizer-ammophos',
        'ammophos' => 'fertilizer-ammophos',
        'biohumus' => 'fertilizer-biohumus',
        'vermikompost' => 'fertilizer-biohumus',
        'humik' => 'fertilizer-organic',
        'humic' => 'fertilizer-organic',
        'leonardit' => 'fertilizer-organic',
    ];

    /**
     * Map one seller record onto a PartnerStore row.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    public function mapStore(array $s): array
    {
        $website = $this->trim(data_get($s, 'website'));
        // Sellers with no site sometimes type "yoxdur" ("none") into the field.
        if ($website !== null && in_array(mb_strtolower($website), ['yoxdur', 'yox', 'none', '-', 'n/a'], true)) {
            $website = null;
        }

        return [
            'source' => ListingSource::Tapagro->value,
            'external_id' => (string) $s['id'],
            'name' => $this->trim(data_get($s, 'name')) ?? 'Tapagro',
            'phones' => PhoneNormaliser::parse($this->trim(data_get($s, 'phoneNumber'))),
            'email' => $this->trim(data_get($s, 'email') ?? data_get($s, 'emailAddress')),
            'website' => $website,
            'address' => $this->trim(data_get($s, 'physicalAddress') ?? data_get($s, 'legalAddress')),
            'delivery_cities' => array_values(array_filter(array_map(
                fn ($c) => $this->trim(data_get($c, 'name')),
                data_get($s, 'deliveryCities') ?? [],
            ))),
            'logo_url' => ($path = $this->trim(data_get($s, 'logoPath'))) ? $this->client->fileUrl($path) : null,
            'synced_at' => now(),
        ];
    }

    /**
     * @return array{id: int, type: string}|null
     */
    private function resolveCategory(int $categoryId, int $productTypeId, ?string $title = null): ?array
    {
        $slug = self::PRODUCT_TYPE_MAP["{$categoryId}:{$productTypeId}"]
            ?? self::CATEGORY_MAP[$categoryId]
            ?? null;

        if ($slug === null) {
            return null;
        }

        // Only ever refine downward inside the branch we already resolved, so a
        // wrong guess can misplace a product by one level, never file a
        // fertiliser under pesticides.
        if ($slug === 'fertilizer' && $title !== null) {
            $slug = $this->refineFertilizer($title) ?? $slug;
        }

        return $this->categories()[$slug] ?? $this->categories()['fertilizer'] ?? null;
    }

    /**
     * Their productType for most fertilisers is the catch-all "Digər gübrələr",
     * which leaves 4.5k products sitting on the branch root. The names carry
     * real information, so use it: a named compound first, then the N-P-K grade.
     *
     * Pesticides get no equivalent treatment on purpose. Every one of them is
     * productType "Bütün pestisidlər" with no attributes and a description that
     * repeats the name, so nothing distinguishes a herbicide from a fungicide.
     * Guessing would be worse than leaving them on the parent.
     */
    private function refineFertilizer(string $title): ?string
    {
        $haystack = mb_strtolower($title);

        foreach (self::FERTILIZER_NAMES as $needle => $slug) {
            if (str_contains($haystack, $needle)) {
                return $slug;
            }
        }

        // An N-P-K grade: "16-16-16" is a complex, "30-0-0" is straight nitrogen.
        if (preg_match('/(?<n>\d{1,2})\s?-\s?(?<p>\d{1,2})\s?-\s?(?<k>\d{1,2})/', $title, $m) !== 1) {
            return null;
        }

        $nutrients = array_filter([
            'fertilizer-nitrogen' => (int) $m['n'],
            'fertilizer-phosphorus' => (int) $m['p'],
            'fertilizer-potassium' => (int) $m['k'],
        ]);

        return match (count($nutrients)) {
            0 => null,
            1 => array_key_first($nutrients),
            default => 'fertilizer-npk',
        };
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
     * @param  array{title: string, country: ?string, brand: ?string, unit: ?string, amount: ?float}|null  $name  parsed name parts
     * @return array<string, mixed>
     */
    private function attributes(array $p, ?array $name = null): array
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
        // top-level field, and for the rest it is only in the name. Fill the
        // gap in that order, never overwriting the richer spec.
        $country = $this->trim(data_get($p, 'sourceCountryName')) ?? ($name['country'] ?? null);
        if ($country !== null && ! isset($out['production_country'])) {
            $out['production_country'] = $country;
        }

        // The maker/grade lifted out of the title, so the detail page keeps
        // what the card drops.
        if (($name['brand'] ?? null) !== null) {
            $out['brand'] ??= $name['brand'];
        }

        if (($name['amount'] ?? null) !== null && ($name['unit'] ?? null) !== null) {
            $out['pack_size'] = rtrim(rtrim(number_format($name['amount'], 2, '.', ''), '0'), '.').' '.$name['unit'];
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

    /**
     * Their product names are a slash-joined record, not a title:
     *
     *   "Avirmec EC / TÜRKİYƏ / KORUMA KLOR ALKALI / litr / 0.25 litr"
     *    ^ name       ^ country  ^ brand             ^ unit  ^ pack size
     *
     * Rendered whole it wraps to four lines on a card and buries the product.
     * Split into its parts so the card can show "Avirmec EC" with "5 ₼ / 0.25
     * litr" beside the price, and the country/brand can live on the detail page.
     *
     * Measured over all 17,714 names: 96.6% end in "<number> <unit>", and the
     * bare-unit segment before it appears in only ~15%, so both are treated as
     * optional. A name with no slashes passes through untouched.
     *
     * @return array{title: string, country: ?string, brand: ?string, unit: ?string, amount: ?float}
     */
    public function parseName(string $raw): array
    {
        $parts = $this->splitTopLevel($raw);

        $out = ['title' => trim($raw), 'country' => null, 'brand' => null, 'unit' => null, 'amount' => null];

        // Names with no slashes still hyphenate the maker on, so they go through
        // the tail split before anything else can return early.
        if (count($parts) < 2) {
            [$out['title'], $tail] = $this->splitMakerTail(trim($raw));
            $out['brand'] = $tail;

            return $out;
        }

        // Trailing "0.25 litr" / "1.00 kq". The unit has to look like a unit and
        // not like the tail of a model number ("IF-14MA-13WF-3 26 L").
        $tail = end($parts);
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(\p{L}{1,12})$/u', $tail, $m) === 1) {
            $out['amount'] = (float) str_replace(',', '.', $m[1]);
            $out['unit'] = $m[2];
            array_pop($parts);

            // The unit often appears bare just before the quantity; drop the echo.
            if ($parts !== [] && mb_strtolower(end($parts)) === mb_strtolower($m[2])) {
                array_pop($parts);
            }
        }

        $head = array_shift($parts) ?: trim($raw);
        [$out['title'], $tail] = $this->splitMakerTail($head);
        if ($tail !== null) {
            $parts[] = $tail;
        }

        if ($parts !== [] && in_array(mb_strtoupper($parts[0]), self::COUNTRIES, true)) {
            $out['country'] = array_shift($parts);
        }

        // Whatever is left is the maker or a grade. Drop repeats and any stray
        // copy of the unit, or it reads as "R-1 · kq · Daxili · R-1" on the
        // detail page.
        $rest = array_values(array_unique(array_filter(
            $parts,
            fn ($p) => $p !== '' && ($out['unit'] === null || mb_strtolower($p) !== mb_strtolower($out['unit'])),
        )));
        $out['brand'] = $rest === [] ? null : implode(' · ', $rest);

        return $out;
    }

    /**
     * Byte offsets in `$s` that sit outside any bracket, as a lookup set.
     *
     * @return array<int, true>
     */
    private function topLevelOffsets(string $s): array
    {
        $out = [];
        $depth = 0;
        $offset = 0;

        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if ($depth === 0) {
                $out[$offset] = true;
            }
            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth = max(0, $depth - 1);
            }
            $offset += strlen($char);
        }

        return $out;
    }

    /**
     * Split on "/" but not inside brackets: NPK grades are written with the
     * same character, so "Ormiladrip (20/20/20) / kq / 1 kq" must yield the
     * grade whole rather than a title cut off at "Ormiladrip (20".
     *
     * @return array<int, string>
     */
    private function splitTopLevel(string $raw): array
    {
        $parts = [];
        $buffer = '';
        $depth = 0;

        foreach (preg_split('//u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if ($char === '(' || $char === '[') {
                $depth++;
            } elseif ($char === ')' || $char === ']') {
                $depth = max(0, $depth - 1);
            }

            if ($char === '/' && $depth === 0) {
                $parts[] = $buffer;
                $buffer = '';

                continue;
            }

            $buffer .= $char;
        }
        $parts[] = $buffer;

        return array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
    }

    /**
     * Roughly a third of their names append the maker with a hyphen rather than
     * a slash: «Bakir Gold 50 WP-"Modern İnsecticides Ltd"-Hindistan».
     *
     * Only cut where a product code cannot plausibly be: a dash with spaces on
     * both sides, or a dash running straight into a quote or a country name.
     * That leaves "Nitroammofoska 16-16-16" and "Nitro Blue-X" intact, which a
     * blanket dash split would have destroyed.
     *
     * @return array{0: string, 1: ?string}  title, and the tail we removed
     */
    private function splitMakerTail(string $title): array
    {
        $outside = $this->topLevelOffsets($title);

        $cut = null;
        // Only cut outside brackets: an NPK grade like "(20-20-20)" is full of
        // dashes, and cutting at one of them beheads the product name.
        $mark = function (?int $offset) use (&$cut, $outside) {
            if ($offset !== null && isset($outside[$offset])) {
                $cut = $cut === null ? $offset : min($cut, $offset);
            }
        };

        foreach (['/\s+[-–—]\s+/u', '/[-–—]\s*(?=["“«”])/u'] as $pattern) {
            if (preg_match_all($pattern, $title, $ms, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($ms[0] as [, $offset]) {
                    $mark($offset);
                }
            }
        }

        // Country tails are matched on normalised text rather than with /i:
        // Azerbaijani "İ" does not case-fold to "i", so a case-insensitive
        // regex silently never matches TÜRKİYƏ. The country must begin right
        // after the dash - merely appearing nearby matched things like the
        // "-20-20)" inside a grade.
        if (preg_match_all('/[-–—]/u', $title, $dashes, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($dashes[0] as [, $offset]) {
                $after = $this->fold(ltrim(mb_strcut($title, $offset + 1), " \t-–—"));
                foreach (self::COUNTRIES as $country) {
                    if ($after !== '' && str_starts_with($after, $this->fold($country))) {
                        $mark($offset);
                        break;
                    }
                }
            }
        }

        if ($cut === null) {
            return [$title, null];
        }

        $head = trim(mb_strcut($title, 0, $cut));
        // Never cut a name down to nothing: better a long title than a blank one.
        if (mb_strlen($head) < 3) {
            return [$title, null];
        }

        $tail = trim(preg_replace('/^[\s\-–—]+/u', '', mb_strcut($title, $cut)) ?? '');

        return [$head, $tail === '' ? null : $tail];
    }

    /**
     * What goes next to the price: "litr", or "0.25 litr" when the listed price
     * buys a pack rather than one unit. Saying "5 ₼ / litr" for a 0.25 litr
     * bottle would misprice it by 4x.
     */
    private function priceUnitLabel(?string $unit, ?float $amount): ?string
    {
        if ($unit === null) {
            return null;
        }

        if ($amount === null || abs($amount - 1.0) < 0.0001) {
            return $unit;
        }

        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.').' '.$unit;
    }

    /**
     * Upper-case with the Turkish/Azerbaijani dotted-i problem flattened, so
     * "Türkiyə", "TÜRKİYƏ" and "TÜRKIYƏ" all compare equal. PHP's case folding
     * maps İ (U+0130) to "i̇", not "i", which makes /i regexes miss silently.
     */
    private function fold(string $value): string
    {
        return str_replace(['İ', 'I', 'ı', 'i'], 'I', mb_strtoupper($value, 'UTF-8'));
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
