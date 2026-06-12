<?php

namespace App\Notifications\Concerns;

/**
 * Builds notification copy in the recipient's preferred language, so the stored
 * title/body (shown in-app and sent as a push) match the user's app locale.
 */
trait LocalizesNotification
{
    /** Recipient's locale, falling back to the app default when unknown. */
    protected function localeFor(object $notifiable): string
    {
        $locale = $notifiable->locale ?? null;

        return in_array($locale, ['az', 'en', 'ru'], true)
            ? $locale
            : (string) config('app.fallback_locale', 'en');
    }

    /**
     * Translate a `notifications.*` key in the recipient's locale.
     *
     * @param  array<string, mixed>  $replace
     */
    protected function lang(string $key, object $notifiable, array $replace = []): string
    {
        return (string) __("notifications.$key", $replace, $this->localeFor($notifiable));
    }
}
