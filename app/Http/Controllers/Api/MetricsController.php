<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetricEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class MetricsController extends Controller
{
    /**
     * Client-reported presence. Each client sends `new_session=true` once per
     * session (a "website enter") and then repeats the call every couple of
     * minutes as a heartbeat, which is what the admin "live right now" count
     * reads. Public: guests browsing count too.
     */
    public function visit(Request $request): Response
    {
        $data = $request->validate([
            'visitor_id' => ['required', 'string', 'max:64'],
            'platform' => ['required', Rule::in(MetricEvent::PLATFORMS)],
            'new_session' => ['sometimes', 'boolean'],
        ]);

        // Silently accept-and-drop automated traffic (crawlers render JS too);
        // 204 either way so bots learn nothing. Native mobile is exempt.
        if ($data['platform'] !== 'mobile' && MetricEvent::isAutomatedUa($request->userAgent())) {
            return response()->noContent();
        }

        MetricEvent::create([
            'type' => $request->boolean('new_session') ? MetricEvent::TYPE_VISIT : MetricEvent::TYPE_HEARTBEAT,
            'visitor_id' => $data['visitor_id'],
            'platform' => $data['platform'],
            'user_agent' => substr((string) $request->userAgent(), 0, 255) ?: null,
            'user_id' => $request->user('sanctum')?->id,
            'created_at' => now(),
        ]);

        return response()->noContent();
    }
}
