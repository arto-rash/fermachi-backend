<?php

return [
    'open_request' => [
        'title' => 'Новая заявка рядом',
        'body' => 'Новая заявка рядом: :category. Посмотрите и возьмите работу.',
        'body_generic' => 'Рядом размещена новая заявка.',
    ],
    'request_claimed' => [
        'title' => 'Вашу заявку приняли',
        'body' => 'Поставщик взял вашу заявку :reference. Согласуйте цену.',
    ],
    'booking_requested' => [
        'title' => 'Новый запрос на заказ',
        'body' => ':reference — у вас новый запрос на заказ.',
    ],
    'booking_accepted' => [
        'title' => 'Ваш заказ принят',
        'body' => ':reference принят.',
    ],
    'price_proposed' => [
        'title' => 'Новое предложение цены',
        'body' => 'Предложение по :reference: :price :currency. Согласитесь или предложите свою.',
    ],
    'price_agreed' => [
        'title' => 'Цена согласована',
        'body' => 'Цена по :reference: :price :currency.',
    ],
    'booking_cancelled' => [
        'title' => 'Заказ отменён',
        'body' => ':reference отменён заказчиком.',
        'body_with_fee' => ':reference отменён заказчиком с опозданием. Применяется сбор за отмену :fee :currency.',
    ],
    'booking_completed' => [
        'title' => 'Работа завершена',
        'body' => ':reference завершён. К оплате: :price :currency.',
        'body_no_price' => ':reference завершён.',
    ],
    'booking_withdrawn' => [
        'title' => 'Поставщик отказался',
        'body' => 'Поставщик отказался от заказа :reference.',
        'body_reopened' => 'Поставщик отказался от заявки :reference. Ваша заявка снова открыта для других поставщиков.',
    ],
    'booking_expired' => [
        'title' => 'Срок заявки истёк',
        'body' => ':reference не был принят до назначенного времени и истёк. Вы можете разместить заявку снова.',
    ],
    'listing_submitted' => [
        'title' => 'Объявление на проверке',
        'body' => '":title" от :provider ожидает проверки.',
    ],
    'listing_approved' => [
        'title' => 'Объявление одобрено',
        'body' => '":title" теперь опубликовано.',
        'body_with_note' => '":title" теперь опубликовано. :note',
    ],
    'listing_created_for_member' => [
        'title' => 'Объявление размещено от вашего имени',
        'body' => 'Fermachi опубликовал ":title" от вашего имени.',
    ],
    'listing_rejected' => [
        'title' => 'Объявление отклонено',
        'body' => '":title" отклонено. Измените и отправьте снова.',
        'body_with_reason' => '":title" отклонено: :reason',
    ],
    'listing_photos_removed' => [
        'title' => 'Фото удалены',
        'body' => 'Из объявления ":title" удалено фото (:count). Причина: :reason',
    ],
    'support_message' => [
        'title' => 'Новое сообщение в поддержку',
        'body' => ':name: :snippet',
    ],
    'support_reply' => [
        'title' => 'Поддержка ответила',
        'body' => ':snippet',
    ],
    'support_resolved' => [
        'title' => 'Сессия поддержки закрыта',
        'body' => 'Оцените её и при желании оставьте отзыв.',
    ],
    'auction_live' => [
        'title' => 'Ваш аукцион начался',
        'body' => 'Аукцион ":title" начался. Завершение: :ends_at.',
    ],
    'auction_outbid' => [
        'title' => 'Вашу ставку перебили',
        'body' => 'Новая ставка на ":title": :price :currency. Повысьте максимум.',
    ],
    'auction_ending_soon' => [
        'title' => 'Аукцион скоро завершится',
        'body' => '":title" завершится менее чем через час. Текущая ставка: :price :currency.',
    ],
    'auction_won' => [
        'title' => 'Вы выиграли аукцион',
        'body' => '":title" ваш за :price :currency. Оплатите в течение :days дней.',
    ],
    'auction_lost' => [
        'title' => 'Аукцион завершён',
        'body' => '":title" продан другому участнику.',
    ],
    'auction_sold' => [
        'title' => 'Лот продан',
        'body' => '":title" продан за :price :currency. Сообщим, когда покупатель оплатит.',
    ],
    'auction_reserve_not_met' => [
        'title' => 'Резервная цена не достигнута',
        'body' => '":title": максимальная ставка :price :currency. Вы можете принять её в течение :hours часов.',
        'body_bidder' => '":title" не достиг резервной цены. Продавец может принять вашу ставку в течение :hours часов.',
    ],
    'auction_unsold' => [
        'title' => 'Лот не продан',
        'body' => '":title" не продан. Вы можете выставить его снова.',
        'body_bidder' => '":title" не продан. Продавец не принял вашу ставку.',
    ],
    'auction_payment_reminder' => [
        'title' => 'Напоминание об оплате',
        'body' => 'На оплату ":title" осталось :hours ч.',
    ],
    'auction_unpaid' => [
        'title' => 'Заказ отменён',
        'body' => '":title" не был оплачен вовремя, заказ отменён.',
        'body_seller' => 'Покупатель не оплатил ":title". Вы можете выставить лот снова.',
    ],
    'auction_cancelled' => [
        'title' => 'Аукцион отменён',
        'body' => 'Аукцион ":title" отменён.',
    ],
    'auction_bought_now' => [
        'title' => 'Вы купили лот сразу',
        'body' => '":title" ваш за :price :currency. Оплатите в течение :days дней.',
    ],
];
