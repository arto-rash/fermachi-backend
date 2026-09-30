<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDeviceTokenRequest;
use App\Http\Resources\NotificationResource;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Notifications
 */
class NotificationController extends Controller
{
    use Paginates;

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        // Paginated like every other list ({data, links, meta}); `unread_count`
        // rides along at the top level so the bell badge stays correct on any page.
        return NotificationResource::collection(
            $user->notifications()->latest()->paginate($this->perPage($request, 50))
        )->additional(['unread_count' => $user->unreadNotifications()->count()]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        return response()->json(['data' => $notification]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return response()->json(['message' => 'All notifications marked read.']);
    }

    public function storeDeviceToken(StoreDeviceTokenRequest $request): JsonResponse
    {
        // A phone belongs to whoever signed in last: drop the token from any
        // other account, or that account's pushes keep reaching this device.
        DeviceToken::where('token', $request->input('token'))
            ->where('user_id', '!=', $request->user()->id)
            ->delete();

        $token = $request->user()->deviceTokens()->updateOrCreate(
            ['token' => $request->input('token')],
            [
                'platform' => $request->input('platform'),
                'device_name' => $request->input('device_name'),
                'last_used_at' => now(),
            ],
        );

        return response()->json(['data' => $token], 201);
    }

    public function deleteDeviceToken(Request $request, int $id): JsonResponse
    {
        $request->user()->deviceTokens()->whereKey($id)->delete();

        return response()->json(null, 204);
    }
}
