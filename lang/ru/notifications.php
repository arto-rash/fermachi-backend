<?php

return [
    'tractor_account' => [
        'owner_approved' => ['title' => 'Аккаунт владельца трактора подтверждён', 'body' => 'Смотрите работы рядом и отправляйте предложения.'],
        'owner_rejected' => ['title' => 'Аккаунт владельца трактора не подтверждён', 'body' => 'Причина: :reason. Исправьте и отправьте снова.'],
        'operator_approved' => ['title' => 'Аккаунт оператора подтверждён', 'body' => 'Теперь можно принимать приглашения на работу.'],
        'operator_rejected' => ['title' => 'Аккаунт оператора не подтверждён', 'body' => 'Причина: :reason. Исправьте и отправьте снова.'],
    ],
    'tractor' => [
        'tractor_job_nearby' => ['title' => 'Работа для трактора рядом', 'body' => ':service, :ha га. Отправьте предложение.'],
        'tractor_offer_received' => ['title' => 'Новое предложение', 'body' => 'Предложение по :reference: :price ₼/га.'],
        'tractor_offer_accepted' => ['title' => 'Ваше предложение принято', 'body' => ':reference: :service, :ha га. Теперь найдите оператора.'],
        'tractor_offer_accepted_self' => ['title' => 'Ваше предложение принято', 'body' => ':reference: :service, :ha га. Работу выполняете сами.'],
        'tractor_offer_declined' => ['title' => 'Предложение не принято', 'body' => 'Фермер выбрал другое предложение по :reference.'],
        'tractor_dates_proposed' => ['title' => 'Предложены новые даты', 'body' => 'Новые даты по :reference: :dates.'],
        'tractor_dates_agreed' => ['title' => 'Даты согласованы', 'body' => ':reference: :dates.'],
        'tractor_operator_invited' => ['title' => 'Приглашение на работу', 'body' => ':reference: :service, :ha га, :dates. Оплата :rate ₼/га (:total ₼).'],
        'tractor_operator_accepted' => ['title' => 'Оператор согласился', 'body' => ':reference: работу выполнит :operator.'],
        'tractor_operator_declined' => ['title' => 'Оператор отказался', 'body' => ':reference: пригласите другого оператора.'],
        'tractor_operator_assigned' => ['title' => 'Оператор назначен', 'body' => ':reference: оператор назначен. Можно оплатить.'],
        'tractor_invite_cancelled' => ['title' => 'Приглашение отменено', 'body' => 'Приглашение на :reference отменено.'],
        'tractor_operator_withdrew' => ['title' => 'Оператор отказался от работы', 'body' => ':reference: пригласите нового оператора.'],
        'tractor_funded' => ['title' => 'Оплачено', 'body' => ':reference: фермер оплатил. Работа готова.'],
        'tractor_started' => ['title' => 'Работа началась', 'body' => ':reference: :service началась.'],
        'tractor_done' => ['title' => 'Работа сделана, подтвердите', 'body' => ':reference: обработано :actual га. Проверьте и подтвердите.'],
        'tractor_completed' => ['title' => 'Работа завершена', 'body' => ':reference: оплачено :billed ₼. Оставьте отзыв.'],
        'tractor_completed_refund' => ['title' => 'Работа завершена', 'body' => ':reference: оплачено :billed ₼, возвращено :refund ₼.'],
        'tractor_paid' => ['title' => 'Выплата отправлена', 'body' => 'Ваша доля за :reference: :amount ₼.'],
        'tractor_cancelled' => ['title' => 'Работа отменена', 'body' => ':reference отменена.'],
        'tractor_owner_withdrew' => ['title' => 'Владелец отказался', 'body' => ':reference снова открыта. Придут новые предложения, деньги возвращены.'],
        'tractor_unfunded_cancelled' => ['title' => 'Работа отменена', 'body' => ':reference отменена: не оплачена вовремя.'],
        'tractor_no_operator_cancelled' => ['title' => 'Работа отменена', 'body' => ':reference отменена: оператор не найден. Оплата возвращена.'],
        'tractor_no_offers' => ['title' => 'Предложений пока нет', 'body' => ':reference: расширьте диапазон цены или даты.'],
        'tractor_job_expired' => ['title' => 'Заказ истёк', 'body' => 'По :reference не выбрано предложение. Разместите заново.'],
        'tractor_funding_due' => ['title' => 'Пора оплатить', 'body' => 'Оплатите :reference до :date.'],
        'tractor_needs_operator' => ['title' => 'Нужен оператор', 'body' => ':reference скоро: пригласите оператора.'],
        'tractor_invite_expired' => ['title' => 'Приглашение истекло', 'body' => ':reference: оператор не ответил. Пригласите другого.'],
        'tractor_starts_tomorrow' => ['title' => 'Работа завтра', 'body' => ':reference: :service начинается завтра.'],
    ],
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
