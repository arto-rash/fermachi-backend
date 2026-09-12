<?php

// Notification copy, localized per recipient. Mirrors the mobile i18n
// `notifications.type*` strings so every surface reads identically.
return [
    'open_request' => [
        'title' => 'New request nearby',
        'body' => 'New request nearby: :category. Take a look and claim the work.',
        'body_generic' => 'A new request was posted near you.',
    ],
    'request_claimed' => [
        'title' => 'Your request was accepted',
        'body' => 'A provider took your request :reference. Agree on the price now.',
    ],
    'booking_requested' => [
        'title' => 'New booking request',
        'body' => ':reference — you have a new booking request.',
    ],
    'booking_accepted' => [
        'title' => 'Your booking was accepted',
        'body' => ':reference was accepted.',
    ],
    'price_proposed' => [
        'title' => 'New price proposal',
        'body' => 'Proposal for :reference: :price :currency. Agree or counter-offer.',
    ],
    'price_agreed' => [
        'title' => 'Price agreed',
        'body' => 'Price for :reference: :price :currency.',
    ],
    'booking_cancelled' => [
        'title' => 'Booking cancelled',
        'body' => ':reference was cancelled by the customer.',
        'body_with_fee' => ':reference was cancelled late by the customer. A cancellation fee of :fee :currency applies.',
    ],
    'booking_completed' => [
        'title' => 'Job completed',
        'body' => ':reference is complete. Amount due: :price :currency.',
        'body_no_price' => ':reference is complete.',
    ],
    'booking_withdrawn' => [
        'title' => 'Provider withdrew',
        'body' => 'The provider withdrew from :reference.',
        'body_reopened' => 'The provider withdrew from :reference. Your request is open again for other providers.',
    ],
    'booking_expired' => [
        'title' => 'Request expired',
        'body' => ':reference was not accepted before its scheduled time and has expired. You can post it again.',
    ],
    'listing_submitted' => [
        'title' => 'Listing awaiting approval',
        'body' => ':title by :provider is waiting for review.',
    ],
    'listing_approved' => [
        'title' => 'Listing approved',
        'body' => ':title is now live.',
        'body_with_note' => ':title is now live. :note',
    ],
    'listing_created_for_member' => [
        'title' => 'A listing was posted for you',
        'body' => 'Fermachi published ":title" under your name.',
    ],
    'listing_rejected' => [
        'title' => 'Listing rejected',
        'body' => ':title was rejected. Edit it and resubmit.',
        'body_with_reason' => ':title was rejected: :reason',
    ],
    'listing_photos_removed' => [
        'title' => 'Photos removed',
        'body' => ':count photo(s) were removed from ":title". Reason: :reason',
    ],
    'support_message' => [
        'title' => 'New support message',
        'body' => ':name: :snippet',
    ],
    'support_reply' => [
        'title' => 'Support replied',
        'body' => ':snippet',
    ],
    'support_resolved' => [
        'title' => 'Support session closed',
        'body' => 'Please rate it, and leave feedback if you like.',
    ],
    'auction_live' => [
        'title' => 'Your auction is live',
        'body' => 'The auction for ":title" has started. Ends: :ends_at.',
    ],
    'auction_outbid' => [
        'title' => 'You have been outbid',
        'body' => 'New bid on ":title": :price :currency. Raise your maximum.',
    ],
    'auction_ending_soon' => [
        'title' => 'Auction ending soon',
        'body' => '":title" ends in under an hour. Current bid: :price :currency.',
    ],
    'auction_won' => [
        'title' => 'You won the auction',
        'body' => '":title" is yours for :price :currency. Pay within :days days.',
    ],
    'auction_lost' => [
        'title' => 'Auction ended',
        'body' => '":title" sold to another bidder.',
    ],
    'auction_sold' => [
        'title' => 'Auction sold',
        'body' => '":title" sold for :price :currency. We will tell you when the buyer pays.',
    ],
    'auction_reserve_not_met' => [
        'title' => 'Reserve not met',
        'body' => '":title": the top bid is :price :currency. You can accept it within :hours hours.',
        'body_bidder' => '":title" did not reach its reserve. The seller may accept your bid within :hours hours.',
    ],
    'auction_unsold' => [
        'title' => 'Auction unsold',
        'body' => '":title" did not sell. You can relist it.',
        'body_bidder' => '":title" did not sell. The seller did not accept your bid.',
    ],
    'auction_payment_reminder' => [
        'title' => 'Payment reminder',
        'body' => ':hours hours left to pay for ":title".',
    ],
    'auction_unpaid' => [
        'title' => 'Order cancelled',
        'body' => '":title" was not paid in time, so the order was cancelled.',
        'body_seller' => 'The buyer did not pay for ":title". You can relist it.',
    ],
    'auction_cancelled' => [
        'title' => 'Auction cancelled',
        'body' => 'The auction for ":title" was cancelled.',
    ],
    'auction_bought_now' => [
        'title' => 'You bought the lot outright',
        'body' => '":title" is yours for :price :currency. Pay within :days days.',
    ],
];
