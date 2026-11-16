<?php

namespace App\Http\Controllers\Api;

use App\Actions\Bookings\CancelBooking;
use App\Actions\TractorJobs\CreateTractorJob;
use App\Enums\BookingKind;
use App\Http\Controllers\Controller;
use App\Models\AiAction;
use App\Models\Booking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @group Köməkçi
 *
 * The user taps Təsdiqlə on a card Köməkçi prepared. The action runs once,
 * through the same code as the screens (CreateTractorJob, CancelBooking), so
 * every rule is checked again now. A second tap returns the first result.
 */
class AiActionController extends Controller
{
    public function confirm(Request $request, string $id, CreateTractorJob $create, CancelBooking $cancel): JsonResponse
    {
        $user = $request->user();

        return DB::transaction(function () use ($id, $user, $create, $cancel) {
            $action = AiAction::whereKey($id)->where('user_id', $user->id)->lockForUpdate()->first();
            abort_unless($action, 404);

            if ($action->status === AiAction::DONE) {
                return response()->json(['data' => $this->present($action)]);
            }
            if ($action->status !== AiAction::PENDING || $action->isExpired()) {
                return response()->json([
                    'message' => __('messages.ai_action_expired'),
                    'data' => $this->present($action),
                ], 410);
            }

            try {
                $result = DB::transaction(fn () => match ($action->type) {
                    'order' => ['booking_id' => $create->handle($user, $action->payload)->id],
                    'cancel' => $this->cancelJob($action, $user, $cancel),
                });
            } catch (ValidationException $e) {
                // Something moved since the draft (a date passed, a farm gone):
                // the card says why, and the assistant can draft it again. The
                // inner transaction rolled back; this row is outside it.
                $action->update(['status' => AiAction::FAILED, 'result' => ['message' => collect($e->errors())->flatten()->first()]]);

                return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors(), 'data' => $this->present($action)], 422);
            }

            $action->update(['status' => AiAction::DONE, 'result' => $result]);

            return response()->json(['data' => $this->present($action)]);
        });
    }

    private function cancelJob(AiAction $action, $user, CancelBooking $cancel): array
    {
        $job = Booking::where('kind', BookingKind::TractorJob->value)->findOrFail($action->payload['booking_id'] ?? 0);
        $this->authorizeForUser($user, 'cancel', $job);
        $cancel->handle($job, null);

        return ['booking_id' => $job->id, 'fee' => $job->cancellation_fee !== null ? (float) $job->cancellation_fee : null];
    }

    private function present(AiAction $action): array
    {
        return ['id' => $action->id, 'type' => $action->type, 'status' => $action->displayStatus(), 'result' => $action->result];
    }
}
