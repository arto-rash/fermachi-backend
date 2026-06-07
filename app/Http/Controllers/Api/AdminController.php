<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\UserResource;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Admin
 *
 * Admin-only endpoints. All routes require the `admin` role.
 */
class AdminController extends Controller
{
    public function users(Request $request): AnonymousResourceCollection
    {
        $query = User::query();

        if ($request->filled('role')) {
            $query->role($request->string('role')->toString());
        }
        if ($request->filled('q')) {
            $q = $request->string('q');
            $query->where(fn ($w) => $w->where('name', 'ilike', "%$q%")
                ->orWhere('email', 'ilike', "%$q%")
                ->orWhere('phone', 'ilike', "%$q%"));
        }

        return UserResource::collection($query->latest()->paginate(25));
    }

    public function suspendUser(Request $request, User $user): UserResource
    {
        $user->update([
            'is_active' => false,
            'suspended_at' => now(),
        ]);

        $user->tokens()->delete();

        return UserResource::make($user);
    }

    public function reactivateUser(Request $request, User $user): UserResource
    {
        $user->update([
            'is_active' => true,
            'suspended_at' => null,
        ]);

        return UserResource::make($user);
    }

    public function bookings(Request $request): AnonymousResourceCollection
    {
        $query = Booking::query()->with(['customer', 'provider', 'listing', 'category']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind'));
        }

        return BookingResource::collection($query->latest()->paginate(25));
    }

    public function payments(Request $request): AnonymousResourceCollection
    {
        $query = Payment::query();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return PaymentResource::collection($query->latest()->paginate(25));
    }

    public function stats(): JsonResponse
    {
        return response()->json([
            'users' => [
                'total' => User::count(),
                'members' => User::role(UserRole::Member->value)->count(),
                'operators' => User::role(UserRole::Operator->value)->count(),
                'providers' => Listing::query()->distinct('provider_id')->count('provider_id'),
                'suspended' => User::whereNotNull('suspended_at')->count(),
            ],
            'listings' => [
                'total' => Listing::count(),
                'available' => Listing::available()->count(),
                'by_type' => Listing::query()
                    ->selectRaw('type, COUNT(*) as count')
                    ->groupBy('type')
                    ->pluck('count', 'type'),
            ],
            'bookings' => [
                'total' => Booking::count(),
                'pending' => Booking::where('status', BookingStatus::Pending->value)->count(),
                'in_progress' => Booking::where('status', BookingStatus::InProgress->value)->count(),
                'completed' => Booking::where('status', BookingStatus::Completed->value)->count(),
                'cancelled' => Booking::where('status', BookingStatus::Cancelled->value)->count(),
                'by_kind' => Booking::query()
                    ->selectRaw('kind, COUNT(*) as count')
                    ->groupBy('kind')
                    ->pluck('count', 'kind'),
            ],
            'payments' => [
                'completed_total' => (float) Payment::where('status', PaymentStatus::Completed->value)->sum('amount'),
                'pending_total' => (float) Payment::where('status', PaymentStatus::Pending->value)->sum('amount'),
            ],
        ]);
    }
}
