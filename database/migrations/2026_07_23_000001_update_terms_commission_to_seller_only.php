<?php

use App\Models\LegalDocument;
use Illuminate\Database\Migrations\Migration;

/**
 * Buyer commission is now 0%. Rewrite the Terms of Service "Platform commission"
 * point in every locale so the live document no longer mentions the old 2% buyer
 * service fee. This is a surgical string replace on the stored terms rows: only
 * the commission paragraph is touched, so any other admin edits made through the
 * legal editor are preserved. Runs on deploy (migrate) since the seeder uses
 * firstOrCreate and never rewrites existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        $replacements = [
            'az' => [
                'from' => 'Komissiya hər iki tərəfdən tutulur: satıcı 20% ödəyir (ödənişdən çıxılır), alıcı isə üstünə 2% xidmət haqqı ödəyir. Məsələn, 100 ₼-lıq satışda alıcı 102 ₼ ödəyir, təchizatçı 80 ₼ alır. Komissiya dərəcəsi dəyişdirilərsə, tətbiq vasitəsilə bildiriş veriləcək.',
                'to' => 'Komissiya yalnız satıcıdan tutulur: təchizatçı tamamlanan satışdan 20% ödəyir (ödənişdən çıxılır). Alıcı heç bir komissiya ödəmir. Məsələn, 100 ₼-lıq satışda alıcı 100 ₼ ödəyir, təchizatçı 80 ₼ alır. Komissiya dərəcəsi dəyişdirilərsə, tətbiq vasitəsilə bildiriş veriləcək.',
            ],
            'en' => [
                'from' => 'Commission is charged to both sides: the seller pays 20% (deducted from the payout) and the buyer pays a 2% service fee on top. For example, on a 100 ₼ sale the buyer pays 102 ₼ and the provider receives 80 ₼. If the commission rate changes, we will notify you in the app.',
                'to' => 'Commission is charged to the seller only: the provider pays 20% on completed sales (deducted from the payout). The buyer pays no commission. For example, on a 100 ₼ sale the buyer pays 100 ₼ and the provider receives 80 ₼. If the commission rate changes, we will notify you in the app.',
            ],
            'ru' => [
                'from' => 'Комиссия удерживается с обеих сторон: продавец платит 20% (вычитается из выплаты), а покупатель платит сервисный сбор 2% сверху. Например, при продаже на 100 ₼ покупатель платит 102 ₼, а поставщик получает 80 ₼. Об изменении ставки комиссии мы сообщим в приложении.',
                'to' => 'Комиссия удерживается только с продавца: поставщик платит 20% с завершённых продаж (вычитается из выплаты). Покупатель не платит комиссию. Например, при продаже на 100 ₼ покупатель платит 100 ₼, а поставщик получает 80 ₼. Об изменении ставки комиссии мы сообщим в приложении.',
            ],
        ];

        foreach ($replacements as $locale => $pair) {
            $doc = LegalDocument::query()
                ->where('slug', 'terms')
                ->where('locale', $locale)
                ->first();
            if (! $doc) {
                continue;
            }

            $doc->body = str_replace($pair['from'], $pair['to'], (string) $doc->body);

            $sections = $doc->sections ?? [];
            foreach ($sections as $i => $section) {
                if (isset($section['body'])) {
                    $sections[$i]['body'] = str_replace($pair['from'], $pair['to'], (string) $section['body']);
                }
            }
            $doc->sections = $sections;

            $doc->save();
        }
    }

    public function down(): void
    {
        // One-way content correction; the previous buyer-fee wording is not restored.
    }
};
