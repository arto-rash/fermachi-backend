<?php

namespace App\Support;

use App\Enums\AdminAction;
use App\Models\AdminActionLog;
use App\Models\User;

/**
 * Writes the admin action log. Called explicitly from the controller that did
 * the work, not from model observers: an observer can't tell an admin's
 * decision from a seller's edit or a scheduled sweep, and never sees the
 * reason the admin typed.
 *
 * `label` is a snapshot of the subject's title or name, so the log still reads
 * after the subject is renamed or deleted.
 */
class AdminAudit
{
    public const LISTING = 'listing';

    public const USER = 'user';

    public const AUCTION = 'auction';

    public const AUCTION_EVENT = 'auction_event';

    public const SUPPORT_THREAD = 'support_thread';

    public const CONVERSATION = 'conversation';

    public const BANNER = 'banner';

    public const LEGAL = 'legal';

    public const SETTINGS = 'settings';

    public const TRACTOR_SERVICE = 'tractor_service';

    public const EQUIPMENT = 'equipment';

    public const BOOKING = 'booking';

    public const PAYMENT = 'payment';

    public const SUBJECT_TYPES = [
        self::LISTING, self::USER, self::AUCTION, self::AUCTION_EVENT, self::SUPPORT_THREAD,
        self::CONVERSATION, self::BANNER, self::LEGAL, self::SETTINGS, self::TRACTOR_SERVICE,
        self::EQUIPMENT, self::BOOKING, self::PAYMENT,
    ];

    /** @param array<string, mixed> $meta */
    public static function record(
        User $actor,
        AdminAction $action,
        string $subjectType,
        ?int $subjectId,
        ?string $label = null,
        array $meta = [],
    ): AdminActionLog {
        if ($label !== null && $label !== '') {
            $meta = ['label' => mb_substr($label, 0, 160)] + $meta;
        }

        return AdminActionLog::create([
            'actor_id' => $actor->id,
            'action' => $action->value,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'meta' => $meta ?: null,
            'ip' => request()?->ip(),
        ]);
    }
}
