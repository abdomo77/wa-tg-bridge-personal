<?php

namespace App\Http\Controllers\Api;

use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageEventResource;
use App\Models\AuditLog;
use App\Models\BridgeConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class MessageController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'direction' => ['nullable', 'in:wa_to_tg,tg_to_wa'],
            'status' => ['nullable', 'in:queued,held,sent,delivered,read,failed,dropped'],
            'type' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $query = $request->user()->messageEvents()->with('user')->latest('id')
            ->when($f['direction'] ?? null, fn ($q, $v) => $q->where('direction', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v))
            // Content is encrypted, so search works on identifiers and error codes only.
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->where('correlation_id', 'like', "%{$v}%")
                ->orWhere('error_code', 'like', "%{$v}%")->orWhere('provider_message_id', 'like', "%{$v}%")));

        return MessageEventResource::collection($query->paginate($f['per_page'] ?? 25)->withQueryString());
    }

    public function show(Request $request, int $id): MessageEventResource
    {
        return new MessageEventResource($request->user()->messageEvents()->with(['user', 'attempts'])->findOrFail($id));
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $event = $request->user()->messageEvents()->findOrFail($id);
        $payload = Cache::get("retry:{$event->id}");
        if ($event->status !== MessageStatus::Failed || ! $payload) {
            throw ValidationException::withMessages(['message' => __('bridge.retry_unavailable')]);
        }
        $p = decrypt($payload);
        $conn = BridgeConnection::query()->where('user_id', $request->user()->id)->find($p['connection_id']);
        // Never retry into a connection that changed since the original attempt.
        if (! $conn || ! $conn->acceptsVersion((int) $p['version'])) {
            throw ValidationException::withMessages(['message' => __('bridge.retry_unavailable')]);
        }
        Cache::forget("retry:{$event->id}");
        $event->update(['status' => MessageStatus::Queued, 'error_code' => null, 'error_message' => null, 'failed_at' => null]);
        $p['class']::dispatch($event->id, $conn->id, $conn->version, $p['message']);
        AuditLog::record('message.retried', $request->user(), $event);

        return response()->json(['ok' => true]);
    }
}
