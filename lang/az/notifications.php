<?php

return [
    'tractor_account' => [
        'owner_approved' => ['title' => 'Traktor hesabın təsdiqləndi', 'body' => 'Bütün işlərə bax, yaxındakını qəbul et.'],
        'owner_rejected' => ['title' => 'Traktor hesabın təsdiqlənmədi', 'body' => 'Səbəb: :reason. Düzəlt və yenidən göndər.'],
        'operator_approved' => ['title' => 'Traktor hesabın təsdiqləndi', 'body' => 'Traktorunu əlavə et və yaxındakı işləri qəbul et.'],
        'operator_rejected' => ['title' => 'Sürücü hesabın təsdiqlənmədi', 'body' => 'Səbəb: :reason. Düzəlt və yenidən göndər.'],
        'equipment_approved' => ['title' => 'Traktorun təsdiqləndi', 'body' => ':name artıq iş götürə bilər.'],
        'equipment_rejected' => ['title' => 'Traktorun təsdiqlənmədi', 'body' => ':name. Səbəb: :reason. Düzəlt və yenidən göndər.'],
        'crew_added' => ['title' => ':company səni operator etdi', 'body' => 'Şirkətin traktorları Traktorlarım bölməsindədir. Yaxındakı işləri qəbul et.'],
    ],
    'tractor' => [
        'tractor_job_nearby' => ['title' => 'Yaxınlıqda iş var', 'body' => ':service, :ha ha. İlk qəbul edən götürür.'],
        'tractor_offer_received' => ['title' => 'Yeni təklif', 'body' => ':service, :ha ha: :price ₼/ha.'],
        'tractor_job_taken' => ['title' => 'Traktor tapıldı', 'body' => ':name işi götürdü: :service, :ha ha. İndi ödə.'],
        'tractor_job_taken_by_crew' => ['title' => 'Operator iş götürdü', 'body' => ':name işi götürdü: :service, :ha ha.'],
        'tractor_offer_accepted' => ['title' => 'Təklifin qəbul edildi', 'body' => ':service, :ha ha. İndi sürücü seç.'],
        'tractor_offer_accepted_self' => ['title' => 'Təklifin qəbul edildi', 'body' => ':service, :ha ha. İşi özün görürsən.'],
        'tractor_offer_declined' => ['title' => 'Təklif seçilmədi', 'body' => ':service, :ha ha: fermer başqa təklif seçdi.'],
        'tractor_dates_proposed' => ['title' => 'Yeni tarix təklifi', 'body' => ':service, :ha ha: :dates.'],
        'tractor_dates_agreed' => ['title' => 'Tarix razılaşdırıldı', 'body' => ':service, :ha ha: :dates.'],
        'tractor_operator_invited' => ['title' => 'Səni işə çağırırlar', 'body' => ':service, :ha ha, :dates. Qazancın :total ₼ (:rate ₼/ha).'],
        'tractor_operator_accepted' => ['title' => 'Sürücü razılaşdı', 'body' => ':service, :ha ha: :operator işi görəcək.'],
        'tractor_operator_declined' => ['title' => 'Sürücü imtina etdi', 'body' => ':service, :ha ha: başqa sürücü seç.'],
        'tractor_operator_assigned' => ['title' => 'Sürücü hazırdır', 'body' => ':service, :ha ha: indi ödəyə bilərsən.'],
        'tractor_invite_cancelled' => ['title' => 'Dəvət ləğv edildi', 'body' => ':service, :ha ha: dəvət ləğv edildi.'],
        'tractor_operator_withdrew' => ['title' => 'Sürücü işdən çıxdı', 'body' => ':service, :ha ha: yeni sürücü seç.'],
        'tractor_funded' => ['title' => 'Ödəniş edildi', 'body' => ':service, :ha ha: fermer ödədi. İş hazırdır.'],
        'tractor_started' => ['title' => 'İş başladı', 'body' => ':service, :ha ha: iş başladı.'],
        'tractor_done' => ['title' => 'İş bitdi, təsdiqlə', 'body' => ':service, :ha ha: :actual ha görüldü. Yoxla və təsdiqlə.'],
        'tractor_completed' => ['title' => 'İş tamamlandı', 'body' => ':service, :ha ha: :billed ₼ ödənildi. Rəy yaz.'],
        'tractor_completed_refund' => ['title' => 'İş tamamlandı', 'body' => ':service, :ha ha: :billed ₼ ödənildi, :refund ₼ geri qaytarıldı.'],
        'tractor_paid' => ['title' => 'Pulun göndərildi', 'body' => ':service, :ha ha: payın :amount ₼.'],
        'tractor_cancelled' => ['title' => 'İş ləğv edildi', 'body' => ':service, :ha ha: ləğv edildi.'],
        'tractor_owner_withdrew' => ['title' => 'Traktor sahibi imtina etdi', 'body' => ':service, :ha ha: iş yenidən açıqdır, başqa traktor sahibi götürə bilər. Pulun qaytarıldı.'],
        'tractor_unfunded_cancelled' => ['title' => 'İş ləğv edildi', 'body' => ':service, :ha ha: vaxtında ödənilmədiyi üçün ləğv edildi.'],
        'tractor_no_operator_cancelled' => ['title' => 'İş ləğv edildi', 'body' => ':service, :ha ha: sürücü tapılmadığı üçün ləğv edildi. Pul qaytarıldı.'],
        'tractor_no_offers' => ['title' => 'Hələ heç kim götürməyib', 'body' => ':service, :ha ha: tarixi genişləndirsən, traktor tapmaq asanlaşar.'],
        'tractor_job_expired' => ['title' => 'Sifarişin vaxtı keçdi', 'body' => ':service, :ha ha: heç kim götürmədi. Yenidən traktor çağır.'],
        'tractor_funding_due' => ['title' => 'Ödəniş vaxtı', 'body' => ':service, :ha ha: :date tarixinədək ödə.'],
        'tractor_needs_operator' => ['title' => 'Sürücü lazımdır', 'body' => ':service, :ha ha: iş yaxındır, sürücü seç.'],
        'tractor_invite_expired' => ['title' => 'Dəvətin vaxtı keçdi', 'body' => ':service, :ha ha: sürücü cavab vermədi. Başqasını seç.'],
        'tractor_starts_tomorrow' => ['title' => 'Sabah iş var', 'body' => ':service, :ha ha: sabah başlayır.'],
        'admin_status_changed' => ['title' => 'Sifarişin statusu dəyişdi', 'body' => ':service, :ha ha: :status. Qeyd: :note'],
        'tractor_completed_cash' => ['title' => 'İş tamamlandı', 'body' => ':service, :ha ha: traktor sahibinə :billed ₼ nağd ödə. Rəy yaz.'],
        'tractor_cash_due' => ['title' => 'İş tamamlandı', 'body' => ':service, :ha ha: fermerdən :billed ₼ nağd al. Fermachi komissiyası :commission ₼.'],
    ],
    // Stage names for admin_status_changed.
    'tractor_stage' => [
        'open' => 'Açıq',
        'ready' => 'Hazır',
        'in_progress' => 'İcrada',
        'completed' => 'Tamamlandı',
        'cancelled' => 'Ləğv edildi',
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
        'body' => ':reference: sizə yeni sifariş sorğusu gəldi.',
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
    'ai' => [
        'ai_trial_ending' => ['title' => 'Pulsuz həftə sabah bitir', 'body' => 'Köməkçi ilə davam etmək üçün Pro-ya keç. İlk ay :price ₼.'],
        'ai_trial_ended' => ['title' => 'Pulsuz həftə bitdi', 'body' => 'Köməkçi Pro ilə davam et. İlk ay :price ₼.'],
        'ai_pro_renewed' => ['title' => 'Köməkçi Pro yeniləndi', 'body' => 'Kartından :amount ₼ çıxıldı. Növbəti ay aktivdir.'],
        'ai_pro_payment_failed' => ['title' => 'Ödəniş alınmadı', 'body' => 'Kartdan :amount ₼ çıxmadı. Pro bir neçə gün açıqdır, kartı yoxla.'],
        'ai_pro_ended' => ['title' => 'Köməkçi Pro bitdi', 'body' => 'Yenidən qoşulmaq üçün Köməkçini aç.'],
    ],
];
