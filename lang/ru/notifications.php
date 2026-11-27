<?php

return [
    'tractor_account' => [
        'owner_approved' => ['title' => 'Аккаунт владельца трактора подтверждён', 'body' => 'Смотрите все работы и принимайте те, что рядом.'],
        'owner_rejected' => ['title' => 'Аккаунт владельца трактора не подтверждён', 'body' => 'Причина: :reason. Исправьте и отправьте снова.'],
        'operator_approved' => ['title' => 'Аккаунт владельца трактора подтверждён', 'body' => 'Добавьте трактор и принимайте работы рядом.'],
        'operator_rejected' => ['title' => 'Аккаунт тракториста не подтверждён', 'body' => 'Причина: :reason. Исправьте и отправьте снова.'],
        'equipment_approved' => ['title' => 'Трактор подтверждён', 'body' => ':name теперь может брать работы.'],
        'equipment_rejected' => ['title' => 'Трактор не подтверждён', 'body' => ':name. Причина: :reason. Исправьте и отправьте снова.'],
        'crew_added' => ['title' => ':company добавила вас оператором', 'body' => 'Её тракторы в разделе «Мои тракторы». Принимайте работы рядом.'],
    ],
    'tractor' => [
        'tractor_job_nearby' => ['title' => 'Работа для трактора рядом', 'body' => ':service, :ha га. Кто первым примет, тот и берёт.'],
        'tractor_offer_received' => ['title' => 'Новое предложение', 'body' => 'Предложение по :service, :ha га: :price ₼/га.'],
        'tractor_job_taken' => ['title' => 'Трактор найден', 'body' => 'Заказ :service, :ha га принят: :name. Оплатите, чтобы подтвердить.'],
        'tractor_job_taken_by_crew' => ['title' => 'Оператор взял работу', 'body' => ':name взял работу: :service, :ha га.'],
        'tractor_offer_accepted' => ['title' => 'Ваше предложение принято', 'body' => ':service, :ha га. Теперь найдите тракториста.'],
        'tractor_offer_accepted_self' => ['title' => 'Ваше предложение принято', 'body' => ':service, :ha га. Работу выполняете сами.'],
        'tractor_offer_declined' => ['title' => 'Предложение не принято', 'body' => 'Фермер выбрал другое предложение по :service, :ha га.'],
        'tractor_dates_proposed' => ['title' => 'Предложены новые даты', 'body' => 'Новые даты по :service, :ha га: :dates.'],
        'tractor_dates_agreed' => ['title' => 'Даты согласованы', 'body' => ':service, :ha га: :dates.'],
        'tractor_operator_invited' => ['title' => 'Приглашение на работу', 'body' => ':service, :ha га, :dates. Оплата :rate ₼/га (:total ₼).'],
        'tractor_operator_accepted' => ['title' => 'Тракторист согласился', 'body' => ':service, :ha га: работу выполнит :operator.'],
        'tractor_operator_declined' => ['title' => 'Тракторист отказался', 'body' => ':service, :ha га: пригласите другого тракториста.'],
        'tractor_operator_assigned' => ['title' => 'Тракторист назначен', 'body' => ':service, :ha га: тракторист назначен. Можно оплатить.'],
        'tractor_invite_cancelled' => ['title' => 'Приглашение отменено', 'body' => 'Приглашение на :service, :ha га отменено.'],
        'tractor_operator_withdrew' => ['title' => 'Тракторист отказался от работы', 'body' => ':service, :ha га: пригласите нового тракториста.'],
        'tractor_funded' => ['title' => 'Оплачено', 'body' => ':service, :ha га: фермер оплатил. Работа готова.'],
        'tractor_started' => ['title' => 'Работа началась', 'body' => ':service, :ha га: работа началась.'],
        'tractor_done' => ['title' => 'Работа сделана, подтвердите', 'body' => ':service, :ha га: обработано :actual га. Проверьте и подтвердите.'],
        'tractor_completed' => ['title' => 'Работа завершена', 'body' => ':service, :ha га: оплачено :billed ₼. Оставьте отзыв.'],
        'tractor_completed_refund' => ['title' => 'Работа завершена', 'body' => ':service, :ha га: оплачено :billed ₼, возвращено :refund ₼.'],
        'tractor_paid' => ['title' => 'Выплата отправлена', 'body' => 'Ваша доля за :service, :ha га: :amount ₼.'],
        'tractor_cancelled' => ['title' => 'Работа отменена', 'body' => ':service, :ha га отменена.'],
        'tractor_owner_withdrew' => ['title' => 'Владелец отказался', 'body' => ':service, :ha га снова открыта, её может взять другой владелец. Деньги возвращены.'],
        'tractor_unfunded_cancelled' => ['title' => 'Работа отменена', 'body' => ':service, :ha га отменена: не оплачена вовремя.'],
        'tractor_no_operator_cancelled' => ['title' => 'Работа отменена', 'body' => ':service, :ha га отменена: тракторист не найден. Оплата возвращена.'],
        'tractor_no_offers' => ['title' => 'Заказ пока никто не взял', 'body' => ':service, :ha га: с более широкими датами трактор найти проще.'],
        'tractor_job_expired' => ['title' => 'Заказ истёк', 'body' => 'Заказ :service, :ha га никто не взял. Разместите заново.'],
        'tractor_funding_due' => ['title' => 'Пора оплатить', 'body' => 'Оплатите :service, :ha га до :date.'],
        'tractor_needs_operator' => ['title' => 'Нужен тракторист', 'body' => ':service, :ha га скоро: пригласите тракториста.'],
        'tractor_invite_expired' => ['title' => 'Приглашение истекло', 'body' => ':service, :ha га: тракторист не ответил. Пригласите другого.'],
        'tractor_starts_tomorrow' => ['title' => 'Работа завтра', 'body' => ':service, :ha га: начинается завтра.'],
        'admin_status_changed' => ['title' => 'Статус заказа изменён', 'body' => ':service, :ha га: :status. Примечание: :note'],
        'tractor_completed_cash' => ['title' => 'Работа завершена', 'body' => ':service, :ha га: заплатите владельцу :billed ₼ наличными. Оставьте отзыв.'],
        'tractor_cash_due' => ['title' => 'Работа завершена', 'body' => ':service, :ha га: получите у фермера :billed ₼ наличными. Комиссия Fermachi :commission ₼.'],
    ],
    // Stage names for admin_status_changed.
    'tractor_stage' => [
        'open' => 'Открыт',
        'ready' => 'Готов',
        'in_progress' => 'В работе',
        'completed' => 'Завершён',
        'cancelled' => 'Отменён',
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
        'body' => ':reference: у вас новый запрос на заказ.',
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
    'ai' => [
        'ai_trial_ending' => ['title' => 'Бесплатная неделя заканчивается завтра', 'body' => 'Перейдите на Pro, чтобы продолжить с помощником. Первый месяц :price ₼.'],
        'ai_trial_ended' => ['title' => 'Бесплатная неделя закончилась', 'body' => 'Продолжите с Помощником Pro. Первый месяц :price ₼.'],
        'ai_pro_renewed' => ['title' => 'Помощник Pro продлён', 'body' => 'С карты списано :amount ₼. Следующий месяц активен.'],
        'ai_pro_payment_failed' => ['title' => 'Оплата не прошла', 'body' => 'Не удалось списать :amount ₼. Pro работает ещё несколько дней, проверьте карту.'],
        'ai_pro_ended' => ['title' => 'Помощник Pro закончился', 'body' => 'Откройте помощника, чтобы подключиться снова.'],
    ],
];
