<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\MessageEventResource;
use App\Models\UsageRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user();
        $monthRows = UsageRecord::query()->where('user_id', $user->id)->where('period', now()->format('Y-m'));
        $totals = (clone $monthRows)->selectRaw('COALESCE(SUM(inbound_count),0) i, COALESCE(SUM(outbound_count),0) o, COALESCE(SUM(failed_count),0) f, COALESCE(SUM(latency_ms_total),0) lt, COALESCE(SUM(latency_samples),0) ls')->first();
        $daily = UsageRecord::query()->where('user_id', $user->id)->where('date', '>=', now()->subDays(29)->toDateString())
            ->orderBy('date')->get(['date', 'inbound_count', 'outbound_count', 'failed_count'])
            ->map(fn ($r) => ['date' => substr((string) $r->date, 0, 10), 'inbound' => $r->inbound_count, 'outbound' => $r->outbound_count, 'failed' => $r->failed_count]);
        $monthly = UsageRecord::query()->where('user_id', $user->id)->where('date', '>=', now()->subMonths(11)->startOfMonth()->toDateString())
            ->groupBy('period')->orderBy('period')
            ->selectRaw('period, SUM(inbound_count) inbound, SUM(outbound_count) outbound, SUM(failed_count) failed')->get();

        return response()->json([
            'month' => [
                'incoming' => (int) $totals->i,
                'outgoing' => (int) $totals->o,
                'forwarded' => (int) $totals->i + (int) $totals->o,
                'failed' => (int) $totals->f,
                'avg_latency_ms' => $totals->ls > 0 ? (int) round($totals->lt / $totals->ls) : null,
            ],
            'all_time_forwarded' => (int) UsageRecord::query()->where('user_id', $user->id)->sum(\DB::raw('inbound_count + outbound_count')),
            'daily' => $daily,
            'monthly' => $monthly,
            'recent' => MessageEventResource::collection($user->messageEvents()->with('user')->latest('id')->limit(8)->get()),
        ]);
    }
}
