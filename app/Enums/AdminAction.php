<?php

namespace App\Enums;

/**
 * Everything an admin does that the action log records. Grouped by the part
 * before the dot (listing, user, support…), which is what the activity page
 * filters on. Clients turn these into sentences; the server stores none.
 */
enum AdminAction: string
{
    case ListingApproved = 'listing.approved';
    case ListingRejected = 'listing.rejected';
    case ListingAuctionRunsSet = 'listing.auction_runs_set';
    case ListingCreated = 'listing.created';
    case ListingEdited = 'listing.edited';
    case AuctionCancelled = 'auction.cancelled';
    case AuctionEventCreated = 'auction_event.created';
    case AuctionEventUpdated = 'auction_event.updated';
    case AuctionEventPublished = 'auction_event.published';
    case UserSuspended = 'user.suspended';
    case UserReactivated = 'user.reactivated';
    case UserRestored = 'user.restored';
    case OwnerApproved = 'user.owner_approved';
    case OwnerRejected = 'user.owner_rejected';
    case OperatorApproved = 'user.operator_approved';
    case OperatorRejected = 'user.operator_rejected';
    case DocumentViewed = 'user.document_viewed';
    case UserUpdated = 'user.updated';
    case EquipmentApproved = 'equipment.approved';
    case EquipmentRejected = 'equipment.rejected';
    case EquipmentUpdated = 'equipment.updated';
    case BookingStatusChanged = 'booking.status_changed';
    case PaymentReceived = 'payment.received';
    case TractorServiceUpdated = 'tractor_service.updated';
    case SupportReplied = 'support.replied';
    case SupportResolved = 'support.resolved';
    case ConversationReplied = 'conversation.replied';
    case BannerCreated = 'banner.created';
    case BannerUpdated = 'banner.updated';
    case BannerDeleted = 'banner.deleted';
    case LegalUpdated = 'legal.updated';
    case SettingsContactUpdated = 'settings.contact_updated';
    case SettingsTractorUpdated = 'settings.tractor_updated';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
