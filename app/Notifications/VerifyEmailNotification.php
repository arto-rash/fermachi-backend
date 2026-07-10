<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * Sends the "confirm your email" message a new member receives right after
 * registering. Queued (off the request thread) and localized to the member's
 * own app language (az / en / ru) so an Azerbaijani signup gets Azerbaijani copy.
 *
 * The button links to the API's signed `verification.verify` route; that
 * endpoint marks the address verified and redirects to the web app's
 * /verify-email result page (see VerifyEmailController).
 */
class VerifyEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public $backoff = 15;

    /** How long the confirmation link stays valid. Mirror in emails.*.verify.expiry copy. */
    private const EXPIRE_HOURS = 24;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = $this->localeFor($notifiable);
        $url = $this->verificationUrl($notifiable);

        return (new MailMessage)
            ->subject(__('emails.verify.subject', [], $locale))
            ->view('emails.verify', [
                'preheader' => __('emails.verify.preheader', [], $locale),
                'heading' => __('emails.verify.heading', ['name' => $notifiable->name], $locale),
                'intro' => __('emails.verify.intro', [], $locale),
                'button' => __('emails.verify.button', [], $locale),
                'fallback' => __('emails.verify.fallback', [], $locale),
                'expiry' => __('emails.verify.expiry', [], $locale),
                'ignore' => __('emails.verify.ignore', [], $locale),
                'signoff' => __('emails.verify.signoff', [], $locale),
                'url' => $url,
            ]);
    }

    /** Signed, time-limited link to the API verify endpoint. */
    protected function verificationUrl(object $notifiable): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addHours(self::EXPIRE_HOURS),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
        );
    }

    /** Recipient's app language, falling back to the app default when unknown. */
    protected function localeFor(object $notifiable): string
    {
        $locale = $notifiable->locale ?? null;

        return in_array($locale, ['az', 'en', 'ru'], true)
            ? $locale
            : (string) config('app.fallback_locale', 'en');
    }
}
