<?php

// API/UI messages, not SMS copy. Azerbaijani letters are fine here; only text
// that goes through SmsGateway must be ASCII (see App\Support\SmsText).
return [
    'failed' => 'Telefon nömrəsi və ya şifrə yanlışdır.',
    'suspended' => 'Bu hesab dayandırılıb.',
    'logged_out' => 'Çıxış edildi.',
    'email_taken' => 'Bu e-poçt artıq istifadə olunur.',
    'phone_taken' => 'Bu telefon nömrəsi artıq qeydiyyatdan keçib.',
    'phone_invalid' => 'Azərbaycan mobil nömrəsi daxil edin.',
    'password' => 'Şifrə yanlışdır.',
    'throttle' => 'Həddindən çox cəhd. :seconds saniyə sonra yenidən yoxlayın.',
    'delete_blocked' => 'Aktiv sifarişiniz və ya bağlanmamış ödənişiniz var. Hesabı silmədən əvvəl onları tamamlayın.',
    'deleted_name' => 'Silinmiş hesab',
    'account_deleted' => 'Hesabınız silindi.',

    // One-time code
    'otp_invalid' => 'Kod yanlışdır.',
    'otp_expired' => 'Kodun vaxtı bitib. Yeni kod istəyin.',
    'otp_too_many' => 'Çox səhv cəhd. Yeni kod istəyin.',
    'otp_cooldown' => 'Yeni kodu :seconds saniyə sonra istəyə bilərsiniz.',
    'otp_daily_limit' => 'Bu nömrə üçün gündəlik kod limitinə çatdınız. Sabah yenidən cəhd edin.',
    'otp_token_invalid' => 'Nömrə təsdiqi keçərsizdir. Yenidən başlayın.',
    'sms_failed' => 'Kodu göndərmək alınmadı. Bir azdan yenidən cəhd edin.',
    'password_reset_done' => 'Şifrəniz yeniləndi.',
];
