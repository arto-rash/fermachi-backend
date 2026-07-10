<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Billing
 *
 * A read-only history of the member's own charges (booking payments, premium and
 * subscription fees, cancellation fees). Sourced straight from Payment records.
 */
class BillingController extends Controller
{
    use Paginates;

    public function index(Request $request): AnonymousResourceCollection
    {
        $payments = Payment::where('payer_id', $request->user()->id)
            ->with('booking')
            ->latest()
            ->paginate($this->perPage($request));

        return PaymentResource::collection($payments);
    }
}
