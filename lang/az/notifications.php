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
];
