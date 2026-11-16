<?php

namespace App\Services\Ai;

use App\Actions\Bookings\CancelBooking;
use App\Actions\TractorJobs\CreateTractorJob;
use App\Enums\BookingKind;
use App\Models\AiAction;
use App\Models\Booking;
use App\Models\TractorService;
use App\Models\User;
use App\Support\Cities;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * What Köməkçi can look up and prepare for a farmer. Everything reads through
 * the same models and rules as the screens; nothing here changes a job. An
 * order or a cancellation becomes an AiAction draft, shown as a card, that
 * runs only when the user taps Təsdiqlə (AiActionController).
 *
 * Each call may add cards, collected in $cards and saved on the reply.
 */
class AgentTools
{
    /** @var list<array<string, mixed>> */
    public array $cards = [];

    public function __construct(
        private readonly User $user,
        private readonly CreateTractorJob $create,
        private readonly CancelBooking $cancel,
    ) {}

    /** OpenAI-style tool definitions sent to the model. */
    public static function definitions(): array
    {
        $fn = fn (string $name, string $desc, array $props = [], array $required = []) => [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $desc,
                'parameters' => ['type' => 'object', 'properties' => (object) $props, 'required' => $required],
            ],
        ];

        return [
            $fn('list_services', 'The tractor works Fermachi offers, with their slug, name and price per hectare (AZN). Call before quoting a price or drafting an order.'),
            $fn('list_my_farms', "The user's saved farms (fields): id, name, region, hectares."),
            $fn('list_my_jobs', "The user's tractor jobs, newest first: id, work, stage, hectares, dates, total.", [
                'include_finished' => ['type' => 'boolean', 'description' => 'Also completed and cancelled jobs. Default false.'],
            ]),
            $fn('get_job', 'One tractor job in detail, shown to the user as a status card. Use when the user asks about a specific job or "my order".', [
                'job_id' => ['type' => 'integer'],
            ], ['job_id']),
            $fn('draft_order', 'Prepare a tractor job order and show it as a card with a confirm button. This does NOT place the order; it is placed only when the user taps the button. Dates are YYYY-MM-DD in Baku time. One day: window_start = window_end.', [
                'service_slug' => ['type' => 'string', 'description' => 'slug from list_services'],
                'farm_id' => ['type' => 'integer', 'description' => 'from list_my_farms; omit if the user has no farm or did not say which'],
                'hectares' => ['type' => 'number', 'description' => 'omit to use the farm size'],
                'window_start' => ['type' => 'string'],
                'window_end' => ['type' => 'string'],
                'notes' => ['type' => 'string', 'description' => 'anything the driver should know, in the user\'s words'],
            ], ['service_slug', 'window_start', 'window_end']),
            $fn('offer_choices', 'Show the user tappable answer buttons. Use it EVERY time you ask the user to pick or answer briefly (which farm, which work, which day, how many hectares, yes/no) instead of listing options in text. Each option is what the user would send by tapping it, in their language, short (max 40 characters), in words people recognise: a job as its work and date ("Şum, 17 noyabr"), never an id or reference code. 2 to 6 options.', [
                'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 2, 'maxItems' => 6],
            ], ['options']),
            $fn('draft_cancel', 'Prepare cancelling one of the user\'s jobs, showing any late-cancellation fee, as a card with a confirm button. This does NOT cancel; the user must tap the button.', [
                'job_id' => ['type' => 'integer'],
            ], ['job_id']),
        ];
    }

    /** Run one tool call; the result goes back to the model as JSON. */
    public function call(string $name, array $args): array
    {
        try {
            return match ($name) {
                'list_services' => $this->listServices(),
                'list_my_farms' => $this->listFarms(),
                'list_my_jobs' => $this->listJobs((bool) ($args['include_finished'] ?? false)),
                'get_job' => $this->getJob((int) ($args['job_id'] ?? 0)),
                'draft_order' => $this->draftOrder($args),
                'draft_cancel' => $this->draftCancel((int) ($args['job_id'] ?? 0)),
                'offer_choices' => $this->offerChoices((array) ($args['options'] ?? [])),
                default => ['error' => 'unknown_tool'],
            };
        } catch (ValidationException $e) {
            return ['error' => 'invalid', 'messages' => collect($e->errors())->flatten()->values()->all()];
        }
    }

    private function listServices(): array
    {
        $month = (int) now('Asia/Baku')->month;

        return ['services' => TractorService::query()->active()->with('category')->orderBy('sort_order')->get()
            ->map(fn (TractorService $s) => [
                'slug' => $s->category?->slug,
                'name' => $s->category?->name,
                'price_per_ha' => $s->reference_price_per_ha !== null ? (float) $s->reference_price_per_ha : null,
                'in_season' => in_array($month, $s->season_months ?? [], true),
            ])->values()->all()];
    }

    private function listFarms(): array
    {
        return ['farms' => $this->user->farms()->latest()->take(20)->get()
            ->map(fn ($f) => [
                'id' => $f->id,
                'name' => $f->name,
                'region' => $f->region ? (Cities::name($f->region, 'az') ?? $f->region) : null,
                'hectares' => $f->size_hectares !== null ? (float) $f->size_hectares : null,
            ])->values()->all()];
    }

    private function listJobs(bool $all): array
    {
        $q = Booking::query()->forUser($this->user)->where('kind', BookingKind::TractorJob->value)
            ->with(['category', 'operator', 'farm'])->latest('id')->take(15);
        if (! $all) {
            $q->whereNotIn('status', ['completed', 'cancelled', 'declined']);
        }

        return ['jobs' => $q->get()->map(fn (Booking $b) => $this->summary($b))->values()->all()];
    }

    private function getJob(int $id): array
    {
        $job = $this->findJob($id);
        if (! $job) {
            return ['error' => 'not_found'];
        }
        $summary = $this->summary($job);
        $this->cards[] = ['type' => 'job'] + $summary;

        return $summary + ['note' => 'A status card with this job is shown to the user.'];
    }

    private function draftOrder(array $args): array
    {
        $service = TractorService::query()->active()->with('category')
            ->whereHas('category', fn ($q) => $q->where('slug', (string) ($args['service_slug'] ?? '')))->first();
        if (! $service) {
            return ['error' => 'unknown_service', 'hint' => 'Call list_services and use one of its slugs.'];
        }

        $farmId = isset($args['farm_id']) ? (int) $args['farm_id'] : null;
        $input = array_filter([
            'category_id' => $service->category_id,
            'farm_id' => $farmId,
            'hectares' => isset($args['hectares']) ? (float) $args['hectares'] : null,
            'window_start' => $args['window_start'] ?? null,
            'window_end' => $args['window_end'] ?? ($args['window_start'] ?? null),
            'notes' => isset($args['notes']) ? mb_substr((string) $args['notes'], 0, 2000) : null,
        ], fn ($v) => $v !== null);

        // Without a farm the place must be picked on the map: the card still
        // shows, its button opens the order form with everything else filled.
        $needsPlace = $farmId === null;
        $check = $needsPlace ? $input + ['location_lat' => 40.4, 'location_lng' => 49.8] : $input;
        $v = $this->create->validate($this->user, $check);

        $card = [
            'type' => 'order',
            'service' => ['slug' => $service->category?->slug, 'name' => $service->category?->name],
            'farm' => $v['farm'] ? ['id' => $v['farm']->id, 'name' => $v['farm']->name] : null,
            'hectares' => $v['hectares'],
            'window_start' => $v['start']->toDateString(),
            'window_end' => $v['end']->toDateString(),
            'price_per_ha' => $v['price_per_ha'],
            'total' => $v['price_per_ha'] !== null ? round($v['price_per_ha'] * $v['hectares'], 2) : null,
            'notes' => $input['notes'] ?? null,
            'needs_place' => $needsPlace,
        ];
        if (! $needsPlace) {
            $action = AiAction::create([
                'user_id' => $this->user->id,
                'type' => 'order',
                'payload' => $input,
                'status' => AiAction::PENDING,
                'expires_at' => now()->addHours(AiAction::TTL_HOURS),
            ]);
            $card['action_id'] = $action->id;
        }
        $this->cards[] = $card;

        return [
            'shown_to_user' => $card,
            'note' => $needsPlace
                ? 'Card shown. No farm was given, so the user picks the place on the map from the card. Nothing is ordered yet.'
                : 'Card shown with a confirm button. Nothing is ordered until the user taps it.',
        ];
    }

    private function offerChoices(array $options): array
    {
        $options = array_values(array_unique(array_filter(array_map(
            fn ($o) => mb_substr(trim((string) $o), 0, 60),
            $options,
        ), fn ($o) => $o !== '')));
        if (count($options) < 2) {
            return ['error' => 'need_two_options'];
        }
        $this->cards[] = ['type' => 'choices', 'options' => array_slice($options, 0, 6)];

        return ['note' => 'Buttons shown under your reply. Ask your question in one short sentence; do not repeat the options in text.'];
    }

    private function draftCancel(int $id): array
    {
        $job = $this->findJob($id);
        if (! $job) {
            return ['error' => 'not_found'];
        }
        $decision = Gate::forUser($this->user)->inspect('cancel', $job);
        if ($decision->denied()) {
            return ['error' => 'cannot_cancel', 'reason' => $decision->message()];
        }
        $fee = $this->cancel->fee($job);
        $action = AiAction::create([
            'user_id' => $this->user->id,
            'type' => 'cancel',
            'payload' => ['booking_id' => $job->id],
            'status' => AiAction::PENDING,
            'expires_at' => now()->addHours(AiAction::TTL_HOURS),
        ]);
        $card = ['type' => 'cancel', 'action_id' => $action->id, 'fee' => $fee] + $this->summary($job);
        $this->cards[] = $card;

        return ['shown_to_user' => $card, 'note' => 'Card shown with a confirm button. The job is not cancelled until the user taps it.'];
    }

    private function findJob(int $id): ?Booking
    {
        return Booking::query()->forUser($this->user)->where('kind', BookingKind::TractorJob->value)
            ->with(['category', 'operator', 'farm', 'equipment'])->find($id);
    }

    /** What the model and the cards know about a job. No phone numbers. */
    private function summary(Booking $b): array
    {
        $ha = (float) $b->estimated_hectares;
        $deadline = $b->cancellationDeadline();

        return [
            'id' => $b->id,
            'reference' => $b->reference,
            'service' => ['slug' => $b->category?->slug, 'name' => $b->category?->name],
            'stage' => $b->tractorStage(),
            'farm' => $b->farm ? ['id' => $b->farm->id, 'name' => $b->farm->name] : null,
            'place' => $b->location_address,
            'hectares' => $ha,
            'window_start' => $b->window_start?->toDateString(),
            'window_end' => $b->window_end?->toDateString(),
            'start_date' => $b->start_date?->toDateString(),
            'end_date' => $b->end_date?->toDateString(),
            'price_per_ha' => $b->offered_price_per_ha !== null ? (float) $b->offered_price_per_ha : null,
            'total' => $b->agreed_price !== null ? (float) $b->agreed_price
                : ($b->offered_price_per_ha !== null ? round($ha * (float) $b->offered_price_per_ha, 2) : null),
            'operator' => $b->operator?->name,
            'tractor' => $b->equipment ? trim(($b->equipment->make ?? '').' '.($b->equipment->model ?? '')) ?: null : null,
            'free_cancel_until' => $deadline?->toIso8601String(),
        ];
    }
}
