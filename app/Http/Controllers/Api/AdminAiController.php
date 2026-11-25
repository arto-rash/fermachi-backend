<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\AiMessage;
use App\Models\AiSubscription;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Köməkçi in the admin panel: who started the free week, who pays, how much
 * they ask, and what Pro has brought in. Read-only; chats stay private.
 */
class AdminAiController extends Controller
{
    /** Subscription states that still give Pro until the paid period ends. */
    private const PRO_STATES = [AiSubscription::ACTIVE, AiSubscription::PAST_DUE, AiSubscription::CANCELED];

    public function summary(): JsonResponse
    {
        $now = now();
        $questions = fn ($since) => AiMessage::query()->where('role', 'user')->where('created_at', '>=', $since)
            ->whereHas('conversation', fn ($c) => $c->whereNotIn('user_id', User::testIds()))->count();
        $subs = fn () => AiSubscription::query()->whereNotIn('user_id', User::testIds());
        $revenue = fn ($since = null) => (float) $this->proPayments()
            ->where('status', PaymentStatus::Completed->value)
            ->when($since, fn ($q) => $q->where('processed_at', '>=', $since))
            ->sum(DB::raw('amount - COALESCE(refunded_amount, 0)'));

        return response()->json(['data' => [
            'users' => $this->aiUsers()->count(),
            'trials' => [
                'started' => User::real()->whereNotNull('ai_trial_started_at')->count(),
                'last_7_days' => User::real()->where('ai_trial_started_at', '>=', $now->copy()->subDays(7))->count(),
                'active' => $this->withAccess(User::query()->real(), 'trial')->count(),
            ],
            'pro' => [
                'active' => $this->withAccess(User::query()->real(), 'pro')->count(),
                'cancelling' => $subs()->where('status', AiSubscription::CANCELED)->where('current_period_end', '>', $now)->count(),
                'past_due' => $subs()->where('status', AiSubscription::PAST_DUE)->count(),
                'ended' => $subs()->where(fn ($q) => $q->where('status', AiSubscription::EXPIRED)
                    ->orWhere(fn ($w) => $w->where('status', AiSubscription::CANCELED)->where('current_period_end', '<=', $now)))->count(),
            ],
            'revenue' => [
                'total' => $revenue(),
                'this_month' => $revenue($now->copy()->timezone('Asia/Baku')->startOfMonth()),
            ],
            'questions' => [
                'last_7_days' => $questions($now->copy()->subDays(7)),
                'last_30_days' => $questions($now->copy()->subDays(30)),
            ],
            'recent_payments' => PaymentResource::collection(
                $this->proPayments()->with('payer')->latest('id')->take(5)->get()
            )->resolve(),
        ]]);
    }

    /** Everyone who has used Köməkçi: a chat, a free week or a subscription. */
    public function users(Request $request): AnonymousResourceCollection
    {
        $userQuestions = fn (string $extra = '') => 'select %s from ai_messages m join ai_conversations c on c.id = m.ai_conversation_id '
            ."where c.user_id = users.id and m.role = 'user'".$extra;
        $query = $this->aiUsers()
            ->with('aiSubscription')
            ->select('users.*')
            ->selectRaw('('.sprintf($userQuestions(), 'count(*)').') as questions_total')
            ->selectRaw('('.sprintf($userQuestions(' and m.created_at >= ?'), 'count(*)').') as questions_7d', [now()->subDays(7)])
            ->selectRaw('('.sprintf($userQuestions(), 'max(m.created_at)').') as last_question_at')
            ->selectRaw("(select coalesce(sum(p.amount - coalesce(p.refunded_amount, 0)), 0) from payments p where p.payer_id = users.id and p.status = ? and p.metadata->>'purpose' = 'ai_subscription') as paid", [PaymentStatus::Completed->value]);

        if (in_array($request->input('access'), ['trial', 'pro', 'none'], true)) {
            $this->withAccess($query, $request->input('access'));
        }
        if ($request->filled('q')) {
            $like = '%'.$request->string('q').'%';
            $query->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('phone', 'ilike', $like));
        }

        $sorts = ['last_question_at', 'questions_total', 'ai_trial_started_at', 'paid'];
        $sort = in_array($request->input('sort'), $sorts, true) ? $request->input('sort') : 'last_question_at';
        $dir = $request->input('dir') === 'asc' ? 'asc' : 'desc';
        $query->orderByRaw("$sort $dir nulls last")->orderBy('users.id', 'desc');

        $page = $query->paginate(min(100, max(1, (int) $request->input('per_page', 25))));

        return JsonResource::collection($page->through(function (User $u) {
            $sub = $u->aiSubscription;

            return [
                'id' => $u->id,
                'name' => $u->name,
                'phone' => $u->phone,
                'access' => $this->accessOf($u),
                'trial_started_at' => $u->ai_trial_started_at?->toIso8601String(),
                'until' => $u->ai_premium_until?->toIso8601String(),
                'subscription' => $sub ? [
                    'status' => $sub->status,
                    'masked_pan' => $sub->masked_pan,
                    'renews' => $sub->status === AiSubscription::ACTIVE && ! $sub->cancel_at_period_end,
                    'period_end' => $sub->current_period_end?->toIso8601String(),
                ] : null,
                'questions_total' => (int) $u->questions_total,
                'questions_7d' => (int) $u->questions_7d,
                'last_question_at' => $u->last_question_at ? Carbon::parse($u->last_question_at)->toIso8601String() : null,
                'paid' => (float) $u->paid,
            ];
        }));
    }

    private function aiUsers(): Builder
    {
        return User::query()->withTrashed()->real()->where(fn ($w) => $w
            ->whereNotNull('ai_trial_started_at')
            ->orWhereHas('aiConversations')
            ->orWhereHas('aiSubscription'));
    }

    /** Pro payments (first month and renewals), never tractor payments. */
    private function proPayments()
    {
        return Payment::query()->real()->where('metadata->purpose', 'ai_subscription');
    }

    /** Same rule as AiPlan::access(), as a query. */
    private function withAccess(Builder $query, string $access): Builder
    {
        $hasPro = fn ($q) => $q->whereIn('status', self::PRO_STATES);

        return match ($access) {
            'pro' => $query->where('ai_premium_until', '>', now())->whereHas('aiSubscription', $hasPro),
            'trial' => $query->where('ai_premium_until', '>', now())->whereDoesntHave('aiSubscription', $hasPro),
            default => $query->where(fn ($w) => $w->whereNull('ai_premium_until')->orWhere('ai_premium_until', '<=', now())),
        };
    }

    private function accessOf(User $u): string
    {
        if (! $u->ai_premium_until?->isFuture()) {
            return 'none';
        }

        return $u->aiSubscription && in_array($u->aiSubscription->status, self::PRO_STATES, true) ? 'pro' : 'trial';
    }
}
