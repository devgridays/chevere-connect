<?php

namespace App\Api\V1;

use App\Conversations\Message;
use App\Webhooks\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /api/v1/status  ops:read (platform clients only)
 * What needs attention: inbox backlog and problems, outbound problems, queue.
 */
class StatusController extends ApiController
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_if($this->client($request)->business_id !== null, 403, 'Platform clients only.');
        $events = WebhookEvent::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $outbound = Message::query()->where('direction', Message::OUTBOUND)->whereIn('status', [Message::PENDING, Message::SENDING, Message::UNCERTAIN, Message::FAILED])
            ->where('created_at', '>', now()->subDays(7))->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $oldestPending = WebhookEvent::query()->where('status', WebhookEvent::PENDING)->min('received_at');

        return response()->json(['data' => [
            'webhook_events' => ['pending' => (int) ($events['pending'] ?? 0), 'processing' => (int) ($events['processing'] ?? 0),
                'failed' => (int) ($events['failed'] ?? 0), 'quarantined' => (int) ($events['quarantined'] ?? 0),
                'oldest_pending_seconds' => $oldestPending === null ? null : (int) now()->diffInSeconds($oldestPending, true)],
            'outbound_last_7_days' => ['pending' => (int) ($outbound['pending'] ?? 0), 'sending' => (int) ($outbound['sending'] ?? 0),
                'uncertain' => (int) ($outbound['uncertain'] ?? 0), 'failed' => (int) ($outbound['failed'] ?? 0)],
            'queue' => ['jobs' => DB::table('jobs')->count(), 'failed_jobs' => DB::table('failed_jobs')->count()],
            'time' => now()->toIso8601String(),
        ]]);
    }
}
