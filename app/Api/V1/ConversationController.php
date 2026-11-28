<?php

namespace App\Api\V1;

use App\Conversations\Conversation;
use App\Conversations\Message;
use App\Conversations\OutboundMessages;
use App\Conversations\OutsideServiceWindow;
use App\Conversations\SendOutboundMessage;
use App\Tenancy\Business;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * GET  /api/v1/businesses/{slug}/conversations                    conversations:read
 * GET  /api/v1/businesses/{slug}/conversations/{id}/messages      conversations:read
 * POST /api/v1/businesses/{slug}/conversations/{id}/messages      messages:send (manual reply; Idempotency-Key header supported)
 */
class ConversationController extends ApiController
{
    public function index(Request $request, string $slug): JsonResponse
    {
        $business = $this->business($request, $slug);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $page = Conversation::query()->where('business_id', $business->id)
            ->with(['contact.identities', 'channelConnection', 'messages' => fn ($q) => $q->latest('sent_at')->limit(1)])
            ->orderByDesc('last_message_at')->orderByDesc('id')->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Conversation $conversation) => $this->conversationResource($conversation))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function messages(Request $request, string $slug, string $conversationId): JsonResponse
    {
        $conversation = $this->conversation($this->business($request, $slug), $conversationId);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $page = $conversation->messages()->orderByDesc('sent_at')->orderByDesc('id')->paginate(50);

        return response()->json([
            'conversation' => $this->conversationResource($conversation->load(['contact.identities', 'channelConnection'])),
            'data' => $page->getCollection()->reverse()->map(fn (Message $message) => $this->messageResource($message))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function reply(Request $request, string $slug, string $conversationId, OutboundMessages $outbound): JsonResponse
    {
        $conversation = $this->conversation($this->business($request, $slug), $conversationId);
        $input = $request->validate(['text' => ['required', 'string', 'max:'.OutboundMessages::MAX_TEXT]]);
        $key = $request->header('Idempotency-Key');
        abort_if($key !== null && (strlen($key) > 100 || ! preg_match('/\A[A-Za-z0-9._:-]+\z/', $key)), 422, 'Invalid Idempotency-Key.');

        try {
            $message = $outbound->queueText($conversation->load('channelConnection'), $input['text'], $key === null ? null : 'api:'.$this->client($request)->id.':'.$key);
        } catch (OutsideServiceWindow $exception) {
            return response()->json(['error' => 'window_closed', 'message' => $exception->getMessage()], 422);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['error' => 'invalid_text', 'message' => $exception->getMessage()], 422);
        }
        // A repeated Idempotency-Key returns the existing message without queueing it again.
        if ($message->wasRecentlyCreated && $message->status === Message::PENDING) {
            SendOutboundMessage::dispatch($message->id)->afterCommit();
        }

        return response()->json(['data' => $this->messageResource($message->refresh())], 202);
    }

    private function conversation(Business $business, string $id): Conversation
    {
        $conversation = preg_match('/\A[0-9A-Za-z]{26}\z/', $id) ? Conversation::query()->where('business_id', $business->id)->find(strtolower($id)) : null;
        abort_if($conversation === null, 404, 'Conversation not found.');

        return $conversation;
    }

    /** @return array<string, mixed> */
    private function conversationResource(Conversation $conversation): array
    {
        $identity = $conversation->contact->identities->first();
        $last = $conversation->relationLoaded('messages') ? $conversation->messages->first() : null;

        return [
            'id' => $conversation->id,
            'status' => $conversation->status,
            'contact' => ['id' => $conversation->contact->id, 'name' => $identity?->profile_name ?? $conversation->contact->display_name, 'whatsapp' => $identity?->external_id],
            'channel' => ['phone_number_id' => $conversation->channelConnection->external_id, 'display_phone' => $conversation->channelConnection->display_phone],
            'last_inbound_at' => $conversation->last_inbound_at?->toIso8601String(),
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'window_open' => app(OutboundMessages::class)->withinWindow($conversation),
            'last_message' => $last === null ? null : ['direction' => $last->direction, 'type' => $last->type, 'preview' => $last->body === null ? null : mb_strimwidth($last->body, 0, 120, '…')],
        ];
    }

    /** @return array<string, mixed> */
    private function messageResource(Message $message): array
    {
        return [
            'id' => $message->id,
            'direction' => $message->direction,
            'origin' => $message->origin,
            'type' => $message->type,
            'status' => $message->status,
            'text' => $message->body,
            'content' => $message->content,
            'sent_at' => $message->sent_at?->toIso8601String(),
            'delivered_at' => $message->delivered_at?->toIso8601String(),
            'read_at' => $message->read_at?->toIso8601String(),
            'error' => $message->error_code === null ? null : ['code' => $message->error_code, 'detail' => $message->error_detail],
        ];
    }
}
