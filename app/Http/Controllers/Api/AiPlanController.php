<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Services\Ai\AiPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Köməkçi
 *
 * The member's Köməkçi access: start the free week, pay for Pro (United's
 * hosted page; the return page confirms it like any card payment), stop or
 * resume renewal.
 */
class AiPlanController extends Controller
{
    public function __construct(private readonly AiPlan $plan) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->plan->summary($request->user()->fresh()->load('aiSubscription'))]);
    }

    public function trial(Request $request): JsonResponse
    {
        $this->plan->startTrial($request->user());

        return response()->json(['data' => $this->plan->summary($request->user()->fresh()->load('aiSubscription'))]);
    }

    /** Returns the payment; open `checkout_url` (absent when already paid). */
    public function subscribe(Request $request): JsonResponse
    {
        return PaymentResource::make($this->plan->checkout($request->user()))->response()->setStatusCode(201);
    }

    public function cancel(Request $request): JsonResponse
    {
        $this->plan->cancel($request->user()->load('aiSubscription'));

        return response()->json(['data' => $this->plan->summary($request->user()->fresh()->load('aiSubscription'))]);
    }

    public function resume(Request $request): JsonResponse
    {
        $this->plan->resume($request->user()->load('aiSubscription'));

        return response()->json(['data' => $this->plan->summary($request->user()->fresh()->load('aiSubscription'))]);
    }
}
