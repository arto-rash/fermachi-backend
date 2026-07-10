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
];
