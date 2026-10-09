<?php

return [
    'tractor_account' => [
        'owner_approved' => ['title' => 'Traktor hesabınız təsdiqləndi', 'body' => 'Yaxın işlərə baxın və təklif göndərin.'],
        'owner_rejected' => ['title' => 'Traktor hesabınız təsdiqlənmədi', 'body' => 'Səbəb: :reason. Düzəldib yenidən göndərin.'],
        'operator_approved' => ['title' => 'Operator hesabınız təsdiqləndi', 'body' => 'İndi iş dəvətlərini qəbul edə bilərsiniz.'],
        'operator_rejected' => ['title' => 'Operator hesabınız təsdiqlənmədi', 'body' => 'Səbəb: :reason. Düzəldib yenidən göndərin.'],
    ],
    'tractor' => [
        'tractor_job_nearby' => ['title' => 'Yaxınlıqda traktor işi', 'body' => ':service, :ha ha. Təklif göndərin.'],
        'tractor_offer_received' => ['title' => 'Yeni təklif', 'body' => ':reference üçün təklif: :price ₼/ha.'],
        'tractor_offer_accepted' => ['title' => 'Təklifiniz qəbul edildi', 'body' => ':reference: :service, :ha ha. İndi operator tapın.'],
        'tractor_offer_accepted_self' => ['title' => 'Təklifiniz qəbul edildi', 'body' => ':reference: :service, :ha ha. İşi özünüz görürsünüz.'],
        'tractor_offer_declined' => ['title' => 'Təklif qəbul edilmədi', 'body' => ':reference üçün fermer başqa təklif seçdi.'],
        'tractor_dates_proposed' => ['title' => 'Yeni tarix təklifi', 'body' => ':reference üçün yeni tarix: :dates.'],
        'tractor_dates_agreed' => ['title' => 'Tarix razılaşdırıldı', 'body' => ':reference: :dates.'],
        'tractor_operator_invited' => ['title' => 'Sürmək üçün dəvət', 'body' => ':reference: :service, :ha ha, :dates. Haqq :rate ₼/ha (:total ₼).'],
        'tractor_operator_accepted' => ['title' => 'Operator razılaşdı', 'body' => ':reference: :operator işi sürəcək.'],
        'tractor_operator_declined' => ['title' => 'Operator imtina etdi', 'body' => ':reference: başqa operator dəvət edin.'],
        'tractor_operator_assigned' => ['title' => 'Operator təyin edildi', 'body' => ':reference: operator hazırdır. İndi ödəniş edə bilərsiniz.'],
        'tractor_invite_cancelled' => ['title' => 'Dəvət ləğv edildi', 'body' => ':reference üçün dəvət ləğv edildi.'],
        'tractor_operator_withdrew' => ['title' => 'Operator işdən çıxdı', 'body' => ':reference: yeni operator dəvət edin.'],
        'tractor_funded' => ['title' => 'Ödəniş edildi', 'body' => ':reference: fermer ödədi. İş hazırdır.'],
        'tractor_started' => ['title' => 'İş başladı', 'body' => ':reference: :service işi başladı.'],
        'tractor_done' => ['title' => 'İş bitdi, təsdiq edin', 'body' => ':reference: :actual ha görüldü. Yoxlayın və təsdiq edin.'],
        'tractor_completed' => ['title' => 'İş tamamlandı', 'body' => ':reference: :billed ₼ ödənildi. Rəy yazın.'],
        'tractor_completed_refund' => ['title' => 'İş tamamlandı', 'body' => ':reference: :billed ₼ ödənildi, :refund ₼ geri qaytarıldı.'],
        'tractor_paid' => ['title' => 'Ödəniş göndərildi', 'body' => ':reference üçün payınız: :amount ₼.'],
        'tractor_cancelled' => ['title' => 'İş ləğv edildi', 'body' => ':reference ləğv edildi.'],
        'tractor_owner_withdrew' => ['title' => 'Texnika sahibi imtina etdi', 'body' => ':reference yenidən açıqdır. Yeni təkliflər gələcək, pulunuz qaytarıldı.'],
        'tractor_unfunded_cancelled' => ['title' => 'İş ləğv edildi', 'body' => ':reference vaxtında ödənilmədiyi üçün ləğv edildi.'],
        'tractor_no_operator_cancelled' => ['title' => 'İş ləğv edildi', 'body' => ':reference operator tapılmadığı üçün ləğv edildi. Ödəniş qaytarıldı.'],
        'tractor_no_offers' => ['title' => 'Hələ təklif yoxdur', 'body' => ':reference: qiymət aralığını və ya tarixi genişləndirin.'],
        'tractor_job_expired' => ['title' => 'Sifarişin vaxtı keçdi', 'body' => ':reference üçün təklif seçilmədi. Yenidən sifariş verin.'],
        'tractor_funding_due' => ['title' => 'Ödəniş vaxtı', 'body' => ':reference üçün :date tarixinədək ödəyin.'],
        'tractor_needs_operator' => ['title' => 'Operator lazımdır', 'body' => ':reference: iş yaxındır, operator dəvət edin.'],
        'tractor_invite_expired' => ['title' => 'Dəvətin vaxtı keçdi', 'body' => ':reference: operator cavab vermədi. Başqasını dəvət edin.'],
        'tractor_starts_tomorrow' => ['title' => 'Sabah iş var', 'body' => ':reference: :service sabah başlayır.'],
    ],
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
