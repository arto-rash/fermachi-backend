<?php

namespace App\Services\Auction;

use RuntimeException;

/**
 * A bid or seller action the engine refuses. Rendered as a 422 with a
 * machine-readable `reason` (plus any extra fields such as `min_next_bid`) so
 * the clients can re-render the bid box instead of showing a raw sentence.
 */
class AuctionRejected extends RuntimeException
{
    /** @param  array<string, mixed>  $extra */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function notLive(): self
    {
        return new self('auction_not_live', __('messages.auction_not_live'));
    }

    public static function ended(): self
    {
        return new self('auction_ended', __('messages.auction_ended'));
    }

    public static function sellerCannotBid(): self
    {
        return new self('seller_cannot_bid', __('messages.seller_cannot_bid'));
    }

    public static function tooLow(int $minNextBid): self
    {
        return new self('bid_too_low', __('messages.bid_too_low', ['min' => $minNextBid]), ['min_next_bid' => $minNextBid]);
    }

    public static function maxNotHigher(int $currentMax): self
    {
        return new self('max_not_higher', __('messages.max_not_higher', ['max' => $currentMax]), ['current_max' => $currentMax]);
    }

    public static function noBuyNow(): self
    {
        return new self('no_buy_now', __('messages.auction_no_buy_now'));
    }

    public static function buyNowGone(): self
    {
        return new self('buy_now_gone', __('messages.auction_buy_now_gone'));
    }

    public static function simaRequired(): self
    {
        return new self('sima_required', __('messages.sima_required'));
    }

    /** The lot has used up the times it may go to auction. */
    public static function runLimitReached(int $used, int $allowed): self
    {
        return new self(
            'auction_run_limit',
            __('messages.auction_run_limit', ['max' => $allowed]),
            ['runs_used' => $used, 'runs_allowed' => $allowed],
        );
    }

    public static function wrongState(): self
    {
        return new self('auction_wrong_state', __('messages.auction_wrong_state'));
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return ['message' => $this->getMessage(), 'code' => $this->reason] + $this->extra;
    }
}
