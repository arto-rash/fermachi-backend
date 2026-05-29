<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDeviceTokenRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Notifications
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $request->user()->notifications()->latest()->limit(50)->get(),
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ]);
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
