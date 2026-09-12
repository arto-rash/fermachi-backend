<?php

return [
    'open_request' => [
        'title' => 'Yaxınlıqda yeni sorğu',
        'body' => 'Yaxınlıqda yeni sorğu: :category. Baxın və işi götürün.',
        'body_generic' => 'Yaxınlıqda yeni sorğu yerləşdirildi.',
    ],
    'request_claimed' => [
        'title' => 'Sorğunuz qəbul edildi',
        'body' => ':reference sorğunuzu bir təchizatçı götürdü. İndi qiyməti razılaşdırın.',
    ],
    'booking_requested' => [
        'title' => 'Yeni sifariş sorğusu',
        'body' => ':reference — sizə yeni sifariş sorğusu gəldi.',
    ],
    'booking_accepted' => [
        'title' => 'Sifarişiniz qəbul edildi',
        'body' => ':reference qəbul edildi.',
    ],
    'price_proposed' => [
        'title' => 'Yeni qiymət təklifi',
        'body' => ':reference üçün təklif: :price :currency. Razılaşın və ya qarşı təklif verin.',
    ],
    'price_agreed' => [
        'title' => 'Qiymət razılaşdırıldı',
        'body' => ':reference üçün qiymət: :price :currency.',
    ],
    'booking_cancelled' => [
        'title' => 'Sifariş ləğv edildi',
        'body' => ':reference müştəri tərəfindən ləğv edildi.',
        'body_with_fee' => ':reference müştəri tərəfindən gec ləğv edildi. :fee :currency ləğvetmə haqqı tətbiq olunur.',
    ],
    'booking_completed' => [
        'title' => 'İş tamamlandı',
        'body' => ':reference tamamlandı. Ödəniləcək məbləğ: :price :currency.',
        'body_no_price' => ':reference tamamlandı.',
    ],
    'booking_withdrawn' => [
        'title' => 'Təchizatçı imtina etdi',
        'body' => 'Təchizatçı :reference sifarişindən imtina etdi.',
        'body_reopened' => 'Təchizatçı :reference sorğusundan imtina etdi. Sorğunuz yenidən digər təchizatçılara açıqdır.',
    ],
    'booking_expired' => [
        'title' => 'Sorğunun vaxtı keçdi',
        'body' => ':reference planlaşdırılan vaxtadək qəbul edilmədi və qüvvədən düşdü. Yenidən yerləşdirə bilərsiniz.',
    ],
    'listing_submitted' => [
        'title' => 'Təsdiq gözləyən elan',
        'body' => ':provider tərəfindən ":title" yoxlanılmağı gözləyir.',
    ],
    'listing_approved' => [
        'title' => 'Elan təsdiqləndi',
        'body' => '":title" artıq yayımdadır.',
        'body_with_note' => '":title" artıq yayımdadır. :note',
    ],
    'listing_created_for_member' => [
        'title' => 'Sizin adınıza elan yerləşdirildi',
        'body' => 'Fermachi ":title" elanını sizin adınıza yayımladı.',
    ],
    'listing_rejected' => [
        'title' => 'Elan rədd edildi',
        'body' => '":title" rədd edildi. Düzəliş edib yenidən göndərin.',
        'body_with_reason' => '":title" rədd edildi: :reason',
    ],
    'listing_photos_removed' => [
        'title' => 'Şəkillər silindi',
        'body' => '":title" elanından :count şəkil silindi. Səbəb: :reason',
    ],
    'support_message' => [
        'title' => 'Yeni dəstək mesajı',
        'body' => ':name: :snippet',
    ],
    'support_reply' => [
        'title' => 'Dəstək cavab verdi',
        'body' => ':snippet',
    ],
    'support_resolved' => [
        'title' => 'Dəstək sessiyası bağlandı',
        'body' => 'Sessiyanı qiymətləndirin, istəsəniz rəy yazın.',
    ],
    'auction_live' => [
        'title' => 'Hərracınız başladı',
        'body' => '":title" hərracı başladı. Bitir: :ends_at.',
    ],
    'auction_outbid' => [
        'title' => 'Təklifiniz keçildi',
        'body' => '":title" üçün yeni təklif: :price :currency. Maksimumu artırın.',
    ],
    'auction_ending_soon' => [
        'title' => 'Hərrac tezliklə bitir',
        'body' => '":title" bir saatdan az müddətdə bitir. Cari təklif: :price :currency.',
    ],
    'auction_won' => [
        'title' => 'Hərracı qazandınız',
        'body' => '":title" sizindir: :price :currency. :days gün ərzində ödəyin.',
    ],
    'auction_lost' => [
        'title' => 'Hərrac bitdi',
        'body' => '":title" başqa təklifçiyə satıldı.',
    ],
    'auction_sold' => [
        'title' => 'Hərrac satıldı',
        'body' => '":title" :price :currency-ə satıldı. Alıcı ödəyəndə xəbər verəcəyik.',
    ],
    'auction_reserve_not_met' => [
        'title' => 'Rezerv qiymətə çatılmadı',
        'body' => '":title": ən yüksək təklif :price :currency. :hours saat ərzində qəbul edə bilərsiniz.',
        'body_bidder' => '":title" rezervə çatmadı. Satıcı :hours saat ərzində təklifinizi qəbul edə bilər.',
    ],
    'auction_unsold' => [
        'title' => 'Hərrac satılmadı',
        'body' => '":title" satılmadı. Yenidən hərraca çıxara bilərsiniz.',
        'body_bidder' => '":title" satılmadı. Satıcı təklifinizi qəbul etmədi.',
    ],
    'auction_payment_reminder' => [
        'title' => 'Ödəniş xatırlatması',
        'body' => '":title" üçün ödənişə :hours saat qalıb.',
    ],
    'auction_unpaid' => [
        'title' => 'Sifariş ləğv edildi',
        'body' => '":title" vaxtında ödənilmədi, sifariş ləğv edildi.',
        'body_seller' => '":title" alıcı tərəfindən ödənilmədi. Yenidən hərraca çıxara bilərsiniz.',
    ],
    'auction_cancelled' => [
        'title' => 'Hərrac ləğv edildi',
        'body' => '":title" hərracı ləğv edildi.',
    ],
    'auction_bought_now' => [
        'title' => 'Lotu dərhal aldınız',
        'body' => '":title" :price :currency-ə sizindir. :days gün ərzində ödəyin.',
    ],
];
